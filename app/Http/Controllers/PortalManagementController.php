<?php

namespace App\Http\Controllers;

use App\Http\Requests\GrantPortalRequest;
use App\Http\Requests\ReviewPortalSubmissionRequest;
use App\Models\Customer;
use App\Models\LegalEntity;
use App\Models\PortalSubmission;
use App\Support\CustomerPortalAccess;
use App\Support\FinanceAccess;
use App\Support\PrivateEvidence;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as FileResponse;

class PortalManagementController extends Controller
{
    public function __construct(private readonly CustomerPortalAccess $access) {}

    public function index(Request $request, ?string $customer = null): Response
    {
        $company = FinanceAccess::company($request);
        $client = $customer === null ? null : $this->client($company, $customer);
        $submissions = $this->entries($company);
        if ($client) {
            $submissions->where('customer_id', $client->id);
        }
        $pending = (clone $submissions)->whereNull('reviewed_at')->count();
        $all = $request->boolean('all');
        if (! $all) {
            $submissions->whereNull('reviewed_at');
        }
        $grant = $client ? $this->access->current($client)->first() : null;
        $canManage = Gate::allows('manageCustomerPortal', $company);
        Inertia::encryptHistory();

        return Inertia::render('Customers/ManagePortal', [
            'company' => $company->public_id, 'companyName' => $company->legal_name,
            'customer' => $client ? ['id' => $client->public_id, 'name' => $client->name, 'nif' => $client->tax_identification_number, 'active' => $client->is_active] : null,
            'canManage' => $canManage, 'enabled' => $this->access->enabled($company),
            'hasBank' => filled($company->bank_iban) || filled($company->bank_account_number),
            'grant' => $grant ? [
                'id' => $grant->public_id, 'valid' => $this->access->valid($grant), 'allowQuotes' => $grant->allow_quotes, 'showBank' => $grant->show_bank,
                'expires' => $grant->expires_at->setTimezone('Africa/Luanda')->format('d/m/Y H:i'),
                'opened' => $grant->opened_at?->setTimezone('Africa/Luanda')->format('d/m/Y H:i'),
            ] : null,
            'all' => $all, 'pending' => $pending,
            'submissions' => $submissions->with('customer')->latest('id')->paginate(15)->appends(['all' => (int) $all])->through(fn (PortalSubmission $row): array => [
                'id' => $row->public_id, 'client' => $row->customer->public_id, 'name' => $row->customer->name, 'type' => $row->kind,
                'title' => PortalSubmission::LABELS[$row->kind], 'reference' => $row->reference, 'target' => $row->target, 'message' => $row->message,
                'attachment' => $row->extension, 'date' => $row->created_at->setTimezone('Africa/Luanda')->format('d/m/Y H:i'),
                'reviewed' => $row->reviewed_at?->setTimezone('Africa/Luanda')->format('d/m/Y H:i'),
            ]),
        ]);
    }

    public function issue(GrantPortalRequest $request, string $customer): JsonResponse
    {
        $company = FinanceAccess::company($request);

        return response()->json($this->access->issue($company, $this->client($company, $customer), $request))
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function revoke(ReviewPortalSubmissionRequest $request, string $customer, string $grant): RedirectResponse
    {
        $company = FinanceAccess::company($request);
        $this->access->revoke($company, $this->client($company, $customer), $grant);

        return back()->with('success', 'Acesso revogado. O link e as sessões deixaram de funcionar.');
    }

    public function review(ReviewPortalSubmissionRequest $request, string $submission): RedirectResponse
    {
        $company = FinanceAccess::company($request);
        $item = $this->entries($company)->where('public_id', $submission)->firstOrFail();
        $changed = $this->entries($company)->whereKey($item->id)->whereNull('reviewed_at')
            ->update(['reviewed_at' => now(), 'reviewed_by' => $request->user()->id]);
        if ($changed) {
            activity()->performedOn($item)->causedBy($request->user())->event('portal.reviewed')
                ->withProperties(['workspace_id' => $company->workspace_id])->log('Resposta do cliente conferida');
        }

        return back()->with('success', 'Resposta conferida.');
    }

    public function download(Request $request, string $submission, PrivateEvidence $evidence): FileResponse
    {
        $company = FinanceAccess::company($request);
        $file = $this->entries($company)->where('public_id', $submission)->where('kind', 'proof')->whereNotNull('path')->firstOrFail();

        return $evidence->download($company->workspace_id, $company->id, $file->path, $file->public_id, $file->extension);
    }

    private function client(LegalEntity $company, string $customer): Customer
    {
        return $company->customers()->where('workspace_id', $company->workspace_id)->where('public_id', $customer)->firstOrFail();
    }

    /** @return Builder<PortalSubmission> */
    private function entries(LegalEntity $company): Builder
    {
        return PortalSubmission::query()->where('workspace_id', $company->workspace_id)->where('legal_entity_id', $company->id);
    }
}
