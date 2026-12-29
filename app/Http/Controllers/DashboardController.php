<?php

namespace App\Http\Controllers;

use App\Analytics\DashboardQuery;
use App\Analytics\PayablesQuery;
use App\Analytics\SimplifiedVatReport;
use App\Fiscal\Agt\ProductionSetup;
use App\Models\CatalogueItem;
use App\Models\Customer;
use App\Models\FiscalDocument;
use App\Models\LegalEntity;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __construct(private DashboardQuery $dashboard) {}

    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request, ProductionSetup $setup, SimplifiedVatReport $vat, PayablesQuery $payables): Response
    {
        /** @var Workspace $workspace */
        $workspace = $request->attributes->get('currentWorkspace');
        $legalEntity = $workspace->legalEntities()->oldest('id')->first();
        $companyReadiness = $legalEntity === null
            ? [
                'configured' => false,
                'status' => 'draft',
                'status_label' => 'Por configurar',
            ]
            : [
                'configured' => $legalEntity->onboarding_completed_at !== null,
                'status' => $legalEntity->status->value,
                'status_label' => $legalEntity->status->label(),
            ];
        $agtConnection = ProductionSetup::connection($legalEntity);
        $office = $legalEntity?->establishments()->where('is_head_office', true)->first();
        $progress = $setup->evaluate($legalEntity, $office, $request->user(), $agtConnection);

        $now = CarbonImmutable::now();
        $kpis = $legalEntity instanceof LegalEntity
            ? $this->dashboard->kpis($legalEntity, $now)
            : null;

        return Inertia::render('Dashboard', [
            'companyReadiness' => $companyReadiness,
            'setupProgress' => $progress,
            'simplifiedVat' => fn () => $legalEntity && Gate::allows('viewAny', FiscalDocument::class) ?
                $vat->forMonth($legalEntity, $request->validate(['vat_month' => ['nullable', 'date_format:Y-m', 'after_or_equal:2000-01']])['vat_month'] ?? null) : null,
            'setupGuideUrl' => collect($progress['items'])->contains('done', false) ? config('user-guide.quick_start') : null,
            'agtReadiness' => [
                'configured' => $agtConnection !== null,
                'verified' => ProductionSetup::verified($agtConnection),
                'status' => $agtConnection?->status->value ?? 'draft',
                'status_label' => $agtConnection?->status->label() ?? 'Por configurar',
            ],
            // The server's clock, in the application's timezone, so the
            // greeting and "today" agree with the figures beside them even when
            // the browser is somewhere else.
            'now' => $now->toIso8601String(),
            'currencyCode' => $legalEntity->currency_code ?? 'AOA',
            'kpis' => $kpis,
            'documentOverview' => $legalEntity instanceof LegalEntity
                ? $this->dashboard->documentOverview($legalEntity, $now)
                : null,
            'focus' => $legalEntity instanceof LegalEntity
                ? $this->dashboard->focus($legalEntity, $now)
                : null,
            'review' => $legalEntity instanceof LegalEntity && $kpis !== null
                ? $this->dashboard->review($legalEntity, $kpis['overdue_count'])
                : null,
            // The one item to reorder, only for someone who may see stock.
            'lowStock' => $legalEntity instanceof LegalEntity && Gate::allows('viewAny', CatalogueItem::class)
                ? $this->dashboard->lowStock($legalEntity)
                : null,
            // Ageing walks every open invoice, so it arrives after first paint.
            'canRemindCustomers' => Gate::allows('create', Customer::class),
            'collections' => Inertia::defer(fn (): ?array => $legalEntity instanceof LegalEntity
                ? $this->dashboard->collections($legalEntity, 5)
                : null),
            'upcomingPayables' => $companyReadiness['configured'] && $legalEntity && Gate::allows('viewPurchases', $legalEntity)
                ? Inertia::defer(fn (): ?array => $payables->upcoming($legalEntity, $now)) : null,
            'monthlyExpenses' => $companyReadiness['configured'] && $legalEntity && Gate::allows('viewPurchases', $legalEntity)
                ? Inertia::defer(fn (): ?array => $this->dashboard->monthlyExpenses($legalEntity, $now))
                : null,
            'recentSales' => Inertia::defer(fn (): array => $legalEntity instanceof LegalEntity && Gate::allows('viewAny', FiscalDocument::class)
                ? $this->dashboard->recentSales($legalEntity, $now)
                : []),
            // Sixty days, so the last thirty can be compared with the thirty before.
            'trend' => Inertia::defer(fn (): ?array => $legalEntity instanceof LegalEntity
                ? $this->dashboard->billingTrend($legalEntity, $now, 60)
                : null),
        ]);
    }
}
