<?php

namespace App\Http\Controllers;

use App\Actions\ImportReceivedInvoices;
use App\Actions\IssueFiscalDocument;
use App\Actions\RequestDeviceSeries;
use App\Exceptions\BillingActionRefused;
use App\Exceptions\FiscalFinalizationBlocked;
use App\Fiscal\Agt\DeviceProducer;
use App\Fiscal\Agt\EstablishmentRepresentatives;
use App\Fiscal\Agt\Exceptions\SigningKeyUnavailable;
use App\Fiscal\Agt\InboxHistory;
use App\Fiscal\Agt\InvoiceDetail;
use App\Fiscal\Agt\InvoiceInbox;
use App\Fiscal\Agt\RestAgtGateway;
use App\Fiscal\Agt\Signing\DeviceChallenge;
use App\Fiscal\Agt\Signing\DeviceCheckout;
use App\Fiscal\Agt\Signing\DeviceSignature;
use App\Fiscal\Agt\Signing\InvoiceRehearsal;
use App\Fiscal\Agt\Signing\OpenSslJwsSigner;
use App\Fiscal\Agt\TaxpayerLookup;
use App\Fiscal\Documents\AgtSubmissionExecution;
use App\FiscalDocumentType;
use App\Http\Requests\DeviceApprovalRequest;
use App\Jobs\PollAgtSubmissionStatus;
use App\Models\AgtSubmission;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\MultipleRecordsFoundException;
use Illuminate\Database\RecordsNotFoundException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeviceApprovalController extends Controller
{
    public function __invoke(DeviceApprovalRequest $request, string $purpose, IssueFiscalDocument $issue,
        DeviceChallenge $challenge, RequestDeviceSeries $activation, InvoiceRehearsal $rehearsal, DeviceProducer $producer, TaxpayerLookup $lookup, InvoiceInbox $inbox, ImportReceivedInvoices $imports, InvoiceDetail $details, InboxHistory $history): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $company = $request->company();
        DeviceChallenge::authorizeAccount($actor, $company);
        if (! $request->filled('passkey_id')) {
            DeviceChallenge::authorize($actor, $company);
        }
        $data = $request->safe()->except('password');
        $approved = $request->routeIs('agt.device.approve');
        $result = null;
        $review = null;
        try {
            if ($purpose === 'inbox' || $purpose === 'detail') {
                $connection = $inbox->connection($company);
                $review = $purpose === 'detail' ? $details->review($company, $connection, $actor, $data) : $inbox->review($company, $connection, $data);
                if ($approved) {
                    $challenge->consume($review, $company, $actor, $connection->device_signing['taxpayer_public'], $data);
                    $retrieved = $purpose === 'detail' ? $details->retrieve($connection, $review, $data['signature']) : $inbox->retrieve($company, $connection, $review, $data['signature']);
                    $prepared = $imports->prepare($company, $actor, $history->prepare($company, $actor, $retrieved));
                    $result = $purpose === 'detail'
                        ? ['detail' => ['direction' => $review['direction'], 'row' => $prepared['lists'][$review['direction']]['rows'][0]]]
                        : ['inbox' => $prepared];
                }
            } elseif ($purpose === 'issue' && isset($data['checkout'])) {
                $checkout = app(DeviceCheckout::class)->run($company, $actor, $data, $approved);
                if ($approved) {
                    $result = $checkout;
                } else {
                    $review = $checkout;
                }
            } elseif ($purpose === 'issue') {
                $document = $company->fiscalDocuments()->where('workspace_id', $company->workspace_id)->where('public_id', $data['draft'])->firstOrFail();
                abort_unless($actor->can('issue', $document), 403);
                EstablishmentRepresentatives::authorize($actor, $company, $document->establishment);
                $lookup->checkIssuer($company->workspace_id, $company->tax_identification_number, $company->tax_regime?->value, true);
                if ($approved) {
                    $issue->execute($document, $actor, $data['series'], (int) $data['revision'], $data);
                    $result = ['issued' => true, 'redirect' => route('documents.index', ['documento' => $document->public_id])];
                } else {
                    $review = $issue->review($document, $actor, $data['series'], (int) $data['revision']);
                }
            } elseif ($purpose === 'series') {
                if ($approved) {
                    $series = $activation->execute($company, $actor, (int) $data['year'], $data);
                    $result = ['document_type' => $series->document_type->value, 'series' => $series->series_code, 'year' => $series->series_year, 'live' => $series->series_year === now('Africa/Luanda')->year, 'next' => $series->next_number,
                        'establishment' => $series->establishment->public_id, 'office_name' => $series->establishment->name];
                } else {
                    $review = $activation->review($company, $actor, (int) $data['year'], isset($data['migration']), FiscalDocumentType::from($data['document_type'] ?? 'FT'), $data['establishment'] ?? null);
                }
            } elseif ($purpose === 'simulation') {
                $series = $company->fiscalSeries()->whereIn('document_type', FiscalDocumentType::issuable())->where('workspace_id', $company->workspace_id)->where('environment', 'production')->where('public_id', $data['series'])->firstOrFail();
                EstablishmentRepresentatives::authorize($actor, $company, $series->establishment);
                if (isset($data['draft'])) {
                    $draft = $company->fiscalDocuments()->where('workspace_id', $company->workspace_id)->where('public_id', $data['draft'])->firstOrFail();
                    abort_unless($actor->can('issue', $draft), 403);
                    $review = $issue->review($draft, $actor, $series->public_id, (int) $data['revision'], simulation: true);
                } else {
                    abort_unless($series->document_type === FiscalDocumentType::Invoice, 422);
                    $review = $rehearsal->review($series);
                }
                if ($approved) {
                    $challenge->consume($review, $company, $actor, $series->agtConnection->device_signing['taxpayer_public'], $data);
                    $result = ['simulation' => true, 'issued' => false, 'next' => $series->fresh()->next_number];
                }
            } else {
                $submission = AgtSubmission::where('workspace_id', $company->workspace_id)->where('legal_entity_id', $company->id)
                    ->where('public_id', $data['submission'])->where('environment', 'production')->firstOrFail();
                abort_unless($submission->status->canPoll() && filled($submission->request_id), 409);
                $connection = $submission->agtConnection;
                $producer->assertBound($connection, $company);
                $scope = ['taxRegistrationNumber' => $company->tax_identification_number, 'requestID' => $submission->request_id];
                $review = ['purpose' => 'status', 'nif' => $company->tax_identification_number, 'company' => $company->legal_name,
                    'submission' => $submission->public_id, 'request' => $submission->request_id, 'number' => $submission->fiscalDocument->document_no,
                    'signing_input' => app(OpenSslJwsSigner::class)->signingInput($scope)];
                if ($approved) {
                    $key = $connection->device_signing['taxpayer_public'];
                    $challenge->consume($review, $company, $actor, $key, $data);
                    app(DeviceSignature::class)->complete($scope, $key, $data['signature']);
                    DB::transaction(function () use ($submission): void {
                        $locked = AgtSubmissionExecution::locked($submission->id);
                        abort_unless($locked && $locked->status->canPoll() && $locked->request_id === $submission->request_id
                            && ! $locked->operation_lease_expires_at?->gt(AgtSubmissionExecution::databaseNow()), 409);
                        $locked->update(['next_attempt_at' => null]);
                    });
                    (new PollAgtSubmissionStatus($submission->id))->approved(app(RestAgtGateway::class), $data['signature']);
                    $result = ['status' => $submission->fresh()->status->value];
                }
            }
            if (! $approved) {
                abort_unless(is_array($review), 409);
                $result = $challenge->start($review, $company, $actor, $data['passkey_id'] ?? null);
            }

            return response()->json($result)->header('Cache-Control', 'private, no-store');
        } catch (ModelNotFoundException $e) {
            throw $e;
        } catch (BillingActionRefused|FiscalFinalizationBlocked $e) {
            throw ValidationException::withMessages(['approval' => $e->getMessage()]);
        } catch (SigningKeyUnavailable) {
            throw ValidationException::withMessages(['approval' => 'A assinatura não corresponde à empresa ou ao pedido. Confira a chave.']);
        } catch (DomainException|ConnectionException|RecordsNotFoundException|MultipleRecordsFoundException|\JsonException $e) {
            throw ValidationException::withMessages(['approval' => $purpose === 'series' ? 'Não foi possível confirmar a série. Consulte o estado antes de repetir ou contacte o apoio.' : 'Não foi possível confirmar os dados. Actualize a página.']);
        }
    }
}
