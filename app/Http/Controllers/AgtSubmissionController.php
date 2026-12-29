<?php

namespace App\Http\Controllers;

use App\Fiscal\Agt\Support\CanonicalNumber;
use App\Fiscal\Documents\AgtStatusPresentation;
use App\Fiscal\Documents\CurrentAgtState;
use App\Http\Requests\AgtSubmissionIndexRequest;
use App\Models\AgtSubmission;
use App\Models\AgtSubmissionAttempt;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentEvent;
use App\Models\LegalEntity;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class AgtSubmissionController extends Controller
{
    public function index(AgtSubmissionIndexRequest $request): Response
    {
        $legalEntity = $this->legalEntity($request);

        abort_unless($legalEntity instanceof LegalEntity, 404);
        Gate::authorize('viewAny', FiscalDocument::class);
        Inertia::encryptHistory();

        $search = $request->string('search')->trim()->toString();
        $status = $request->validated('status') ?? 'all';
        $selectedPublicId = $request->validated('submission');
        $instant = CarbonImmutable::now('UTC')->toIso8601String();
        $query = AgtSubmission::query()
            ->where('workspace_id', $legalEntity->workspace_id)
            ->where('legal_entity_id', $legalEntity->id);
        $groups = [
            'valid' => ['valid'],
            'active' => CurrentAgtState::ACTIVE,
            'attention' => CurrentAgtState::ATTENTION,
        ];
        $summary = ['total' => $query->clone()->count()];
        foreach ($groups as $group => $states) {
            $summary[$group] = CurrentAgtState::submissionsIn($query->clone(), $states, $instant)->count();
        }
        if (isset($groups[$status])) {
            CurrentAgtState::submissionsIn($query, $groups[$status], $instant);
        }
        if ($search !== '') {
            $pattern = "%{$search}%";
            $query->whereHas('fiscalDocument', fn (Builder $document) => $document
                ->whereSearchLike('document_no', $pattern)
                ->orWhereSearchLike('customer_name', $pattern)
                ->orWhereSearchLike('customer_tax_identification_number', $pattern));
        }

        $query->with('fiscalDocument.submissions:id,fiscal_document_id,qualified_projection,reducer_version,status')
            ->withCount('attempts')->latest('created_at')->latest('id');
        $submissions = $query->clone()
            ->paginate(25, total: $search === '' ? $summary[$status === 'all' ? 'total' : $status] : null)
            ->appends(['search' => $search, 'status' => $status]);
        $selected = $selectedPublicId === null
            ? $submissions->first()
            : ($submissions->getCollection()->firstWhere('public_id', $selectedPublicId)
                ?? $query->where('public_id', $selectedPublicId)->first());

        if ($selected instanceof AgtSubmission) {
            $selected->load([
                'attempts' => fn ($attempts) => $attempts->reorder()->latest('attempt_number')->limit(25),
                'fiscalDocument.events',
                'fiscalDocument.fiscalSeries',
            ]);
        }

        return Inertia::render('Agt/Submissions/Index', [
            'deviceStatus' => $selected && $selected->status->canPoll() && filled($selected->request_id) && $selected->agtConnection->device_signing !== null
                && Gate::allows('manageAgtConnection', $legalEntity) && $request->user()->hasEnabledTwoFactorAuthentication() ?
                ['company' => $legalEntity->public_id, 'submission' => $selected->public_id] : null,
            'summary' => $summary,
            'filters' => ['search' => $search, 'status' => $status],
            'submissions' => $submissions->through(fn (AgtSubmission $submission): array => $this->submissionProps($submission)),
            'selected' => $selected instanceof AgtSubmission
                ? $this->selectedProps($selected)
                : null,
            'permissions' => [
                'refresh' => $request->user()?->can('create', FiscalDocument::class) === true,
            ],
            'guardrails' => [
                'raw_payloads_exposed' => false,
                'maximum_visible_records' => $submissions->perPage(),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function submissionProps(AgtSubmission $submission): array
    {
        $document = $submission->fiscalDocument;
        $now = CarbonImmutable::now();
        $presentation = AgtStatusPresentation::describe($document, $now);

        return [
            'public_id' => $submission->public_id,
            'status' => CurrentAgtState::status($document, $now)->value,
            'status_label' => AgtStatusPresentation::label($document, $now),
            'document_no' => $document->document_no,
            'document_type' => $document->document_type->label(),
            'customer_name' => $document->customer_name,
            'gross_total' => (string) CanonicalNumber::fromMinorUnits($document->gross_total_minor),
            'currency_code' => $document->currency_code,
            'request_id' => $submission->request_id,
            'attempt_count' => $submission->attempts_count,
            'safe_message' => $presentation['explanation']['message'],
            'agt_operational' => $presentation,
            'created_at' => $submission->created_at?->toIso8601String(),
            'updated_at' => $submission->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function selectedProps(AgtSubmission $submission): array
    {
        $document = $submission->fiscalDocument;

        return [
            ...$this->submissionProps($submission),
            'submission_uuid' => $submission->submission_uuid,
            'schema_version' => $submission->schema_version,
            'request_body_sha256' => $submission->request_body_sha256,
            'last_response_body_sha256' => $submission->last_response_body_sha256,
            'last_http_status' => $submission->last_http_status,
            'last_result_code' => null,
            'last_error_codes' => [],
            'series_code' => $document->fiscalSeries?->series_code,
            'issue_sequence' => $document->issue_sequence,
            'issued_at' => $document->issued_at?->toIso8601String(),
            'received_at' => $submission->received_at?->toIso8601String(),
            'completed_at' => $submission->completed_at?->toIso8601String(),
            'attempts' => $submission->attempts
                ->map(fn (AgtSubmissionAttempt $attempt): array => [
                    'id' => $attempt->id,
                    'operation' => $attempt->operation->value,
                    'operation_label' => $attempt->operation->label(),
                    'attempt_number' => $attempt->attempt_number,
                    'http_status' => $attempt->http_status,
                    'result_code' => null,
                    'error_codes' => [],
                    'safe_message' => 'Registo histórico de comunicação; não comprova por si só validação.',
                    'request_body_sha256' => $attempt->request_body_sha256,
                    'response_body_sha256' => $attempt->response_body_sha256,
                    'started_at' => $attempt->started_at->toIso8601String(),
                ])
                ->values()
                ->all(),
            'events' => $document->events
                ->map(fn (FiscalDocumentEvent $event): array => [
                    'id' => $event->id,
                    'type' => $event->event_type->value,
                    'label' => $event->event_type->label(),
                    'agt_document_status' => $event->agt_document_status,
                    'safe_context' => [],
                    'occurred_at' => $event->occurred_at->toIso8601String(),
                ])
                ->values()
                ->all(),
        ];
    }

    private function legalEntity(Request $request): ?LegalEntity
    {
        $workspace = $request->attributes->get('currentWorkspace');

        if (! $workspace instanceof Workspace) {
            return null;
        }

        return $workspace->legalEntities()->oldest('id')->first();
    }
}
