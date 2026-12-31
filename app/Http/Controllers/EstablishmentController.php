<?php

namespace App\Http\Controllers;

use App\Billing\EstablishmentBilling;
use App\Exceptions\BillingActionRefused;
use App\Fiscal\Agt\EstablishmentRepresentatives;
use App\Fiscal\Agt\ProductionSeries;
use App\Fiscal\Agt\ProductionSetup;
use App\Fiscal\Agt\SeriesOffices;
use App\Http\Requests\StoreEstablishmentRequest;
use App\Models\Customer;
use App\Models\Establishment;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\Workspace;
use App\Province;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The places a company trades from.
 *
 * Onboarding raises the head office; everything after it — a second shop, a
 * warehouse, a stand at a fair — belongs here. Each one carries its own AGT
 * series and its own stock, which is why a document has to say where it was
 * issued and not only who issued it.
 */
class EstablishmentController extends Controller
{
    public function __construct(private readonly EstablishmentBilling $billing) {}

    public function index(Request $request): Response|RedirectResponse
    {
        $legalEntity = $this->legalEntity($request);

        if (! $legalEntity instanceof LegalEntity) {
            return redirect()
                ->route('onboarding')
                ->with('error', 'Conclua primeiro a identidade fiscal da empresa.');
        }

        Gate::authorize('viewAny', Customer::class);

        $establishments = $legalEntity->establishments()
            ->withCount(['stockLevels',
                'fiscalSeries' => fn ($query) => $query->where('environment', 'production'),
                'fiscalDocuments' => fn ($query) => $query->where('environment', 'production')->whereNotNull('issued_at')])
            ->withExists(['fiscalSeries', 'fiscalDocuments', 'transportDocuments', 'quotes', 'recurringInvoices'])
            ->orderByDesc('is_head_office')
            ->orderBy('name')
            ->get();

        $pending = DB::table('agt_device_series_requests')->where('workspace_id', $legalEntity->workspace_id)
            ->where('legal_entity_id', $legalEntity->id)->whereNull('activated_at')->pluck('establishment_id');
        $canManageAgt = Gate::allows('manageAgtConnection', $legalEntity) && ! $request->session()->has((string) config('impersonation.session.impersonator'));
        $authorisedNumbers = SeriesOffices::authorisedNumbers($legalEntity);
        $blocked = $canManageAgt ? EstablishmentRepresentatives::blocked($request->user(), $legalEntity) : [];
        $today = now('Africa/Luanda');
        $series = ! $request->session()->has((string) config('impersonation.session.impersonator'))
            ? ProductionSeries::forCompany($legalEntity, ProductionSetup::connection($legalEntity))
                ->map(fn (FiscalSeries $row): array => ProductionSeries::summary($row, $today))->groupBy('establishment')
            : collect();

        $canManageWorkspace = $request->user()?->can('update', $request->attributes->get('currentWorkspace')) === true
            && ! $request->session()->has((string) config('impersonation.session.impersonator'));

        return Inertia::render('Establishments/Index', [
            'siteBilling' => $this->billing->overview($legalEntity->workspace_id),
            'canBill' => $canManageWorkspace,
            'establishments' => array_values($establishments
                ->map(fn (Establishment $establishment): array => [
                    'public_id' => $establishment->public_id,
                    'code' => $establishment->code,
                    'agt_number' => $authorisedNumbers[$establishment->public_id] ?? $establishment->agt_number,
                    'agency_authorised' => isset($authorisedNumbers[$establishment->public_id]),
                    'pending_series' => $pending->containsStrict($establishment->id)
                        || ($pending->containsStrict(null) && ($establishment->is_head_office || $establishment->code === 'SEDE')),
                    'name' => $establishment->name,
                    'address_line' => $establishment->address_line,
                    'municipality' => $establishment->municipality ?? '',
                    'province_code' => $establishment->province_code,
                    'province_label' => Province::tryFrom($establishment->province_code)?->label()
                        ?? $establishment->province_code,
                    'is_head_office' => $establishment->is_head_office,
                    'is_active' => $establishment->is_active,
                    'representatives_restricted' => $establishment->representatives_restricted,
                    'representative_required' => isset($blocked[$establishment->public_id]),
                    'series_count' => $establishment->fiscal_series_count,
                    'series' => $series->get($establishment->public_id, []),
                    'document_count' => $establishment->fiscal_documents_count,
                    'stock_count' => $establishment->stock_levels_count,
                    // Nothing points here yet, so removing it loses nothing.
                    'can_delete' => ! $establishment->is_head_office && ! $pending->containsStrict($establishment->id)
                        && ! ($pending->containsStrict(null) && $establishment->code === 'SEDE')
                        && ! $establishment->fiscal_series_exists && ! $establishment->fiscal_documents_exists && ! $establishment->stock_levels_count
                        && ! $establishment->transport_documents_exists && ! $establishment->quotes_exists && ! $establishment->recurring_invoices_exists,
                ])->all()),
            'provinces' => Province::options(),
            'canManage' => Gate::allows('create', Customer::class),
            'canManageAgt' => $canManageAgt,
            'canManageRepresentatives' => $canManageWorkspace,
            'companyId' => $legalEntity->public_id,
            'editOffice' => $canManageAgt && is_string($request->query('editar')) ? $establishments->firstWhere('public_id', $request->query('editar'))?->public_id : null,
        ]);
    }

    public function store(StoreEstablishmentRequest $request): RedirectResponse
    {
        $legalEntity = $this->legalEntity($request);
        abort_unless($legalEntity instanceof LegalEntity, 404);
        Gate::authorize('create', Customer::class);

        $establishment = $this->save($legalEntity, $request);

        return back()->with(
            'success',
            $establishment->is_active ? "Estabelecimento “{$establishment->name}” criado. Abra uma série da AGT para começar a emitir daqui."
                : "Estabelecimento “{$establishment->name}” guardado como inactivo. Não foi feita qualquer cobrança.",
        );
    }

    public function update(
        StoreEstablishmentRequest $request,
        Establishment $establishment,
    ): RedirectResponse {
        $legalEntity = $this->legalEntity($request);
        abort_unless($legalEntity instanceof LegalEntity, 404);
        abort_unless($establishment->legal_entity_id === $legalEntity->id, 404);
        Gate::authorize('create', Customer::class);

        try {
            $this->save($legalEntity, $request, $establishment);
        } catch (BillingActionRefused $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Estabelecimento actualizado.');
    }

    private function save(LegalEntity $entity, StoreEstablishmentRequest $request, ?Establishment $original = null): Establishment
    {
        try {
            return DB::transaction(function () use ($entity, $request, $original): Establishment {
                EstablishmentBilling::lock($entity->workspace_id);
                $entity->refreshForUpdate();
                if ($original) {
                    $office = $entity->establishments()->lockForUpdate()->findOrFail($original->id);
                    $this->guardHeadOffice($office, $request);
                } else {
                    $office = new Establishment(['is_head_office' => false]);
                }
                $this->fill($office, $entity, $request);
                if ($request->has('agt_number') && $request->validated('agt_number') !== $office->agt_number) {
                    Gate::authorize('manageAgtConnection', $entity);
                    abort_if($request->session()->has((string) config('impersonation.session.impersonator')), 403);
                    $office->agt_number = $request->validated('agt_number');
                }
                if ($request->boolean('is_head_office') && ! $office->is_active) {
                    throw ValidationException::withMessages(['is_head_office' => 'Active o estabelecimento antes de o designar como sede.']);
                }
                $this->billing->guard($office);
                $office->save();
                if ((bool) $request->validated('is_head_office') && ! $office->is_head_office) {
                    $office->makeHeadOffice();
                }

                return $office;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => 'O código interno e o número da agência devem ser únicos na empresa.']);
        }
    }

    /**
     * Removes a place, or stands it down when documents already point at it.
     *
     * A place that has issued anything is never deleted: the documents have to
     * keep resolving where they came from, and the AGT has already been told.
     */
    public function destroy(Request $request, Establishment $establishment): RedirectResponse
    {
        $legalEntity = $this->legalEntity($request);
        abort_unless($legalEntity instanceof LegalEntity, 404);
        abort_unless($establishment->legal_entity_id === $legalEntity->id, 404);
        Gate::authorize('create', Customer::class);

        return DB::transaction(function () use ($legalEntity, $establishment): RedirectResponse {
            EstablishmentBilling::lock($legalEntity->workspace_id);
            $legalEntity->refreshForUpdate();
            $office = $legalEntity->establishments()->lockForUpdate()->findOrFail($establishment->id);

            return $this->remove($office);
        }, attempts: 3);
    }

    private function remove(Establishment $establishment): RedirectResponse
    {
        if ($establishment->is_head_office) {
            return back()->with(
                'error',
                'A sede não pode ser removida. Designe outro estabelecimento como sede primeiro.',
            );
        }

        $this->billing->guard($establishment, remove: true);
        if ($establishment->isReferenced()) {
            $establishment->forceFill(['is_active' => false])->save();

            return back()->with(
                'success',
                'Estabelecimento desactivado. Deixa de aparecer ao emitir; os documentos já emitidos continuam a apontar para ele.',
            );
        }

        $establishment->delete();

        return back()->with('success', 'Estabelecimento removido.');
    }

    /**
     * Stops the head office being switched off from under the company.
     *
     * Every document names somewhere it was issued, and the AGT payload needs
     * an address for the taxpayer — there has to be one at all times.
     */
    private function guardHeadOffice(
        Establishment $establishment,
        StoreEstablishmentRequest $request,
    ): void {
        if (! $establishment->is_head_office) {
            return;
        }

        if (! (bool) $request->validated('is_active')) {
            throw BillingActionRefused::because(
                'A sede não pode ser desactivada. Designe outra sede primeiro.',
            );
        }

        if (! (bool) $request->validated('is_head_office')) {
            throw BillingActionRefused::because(
                'Uma empresa precisa de uma sede. Marque outro estabelecimento como sede em vez de desmarcar este.',
            );
        }
    }

    private function fill(
        Establishment $establishment,
        LegalEntity $legalEntity,
        StoreEstablishmentRequest $request,
    ): void {
        $municipality = $request->validated('municipality');

        $establishment->fill([
            'workspace_id' => $legalEntity->workspace_id,
            'legal_entity_id' => $legalEntity->id,
            'code' => (string) $request->validated('code'),
            'name' => (string) $request->validated('name'),
            'address_line' => (string) $request->validated('address_line'),
            'municipality' => $municipality === '' ? null : $municipality,
            'province_code' => (string) $request->validated('province_code'),
            'timezone' => $establishment->timezone ?? 'Africa/Luanda',
            'is_active' => (bool) $request->validated('is_active'),
        ]);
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
