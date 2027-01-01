<?php

namespace App\Http\Controllers;

use App\Actions\PrepareCreditNoteCorrection;
use App\Actions\PrepareRepeatInvoice;
use App\Actions\ResolveCustomerPrices;
use App\Actions\SaveFiscalDocumentDraft;
use App\Fiscal\Agt\EstablishmentRepresentatives;
use App\Fiscal\Agt\ProductionSeries;
use App\Fiscal\Agt\Support\CanonicalNumber;
use App\Fiscal\Documents\CurrentAgtState;
use App\Fiscal\IssuingVerification;
use App\Fiscal\SupportedTaxTreatment;
use App\FiscalDocumentStatus;
use App\FiscalDocumentType;
use App\FiscalOperationType;
use App\FiscalSeriesContingency;
use App\FiscalSeriesStatus;
use App\Http\Requests\StoreFiscalDocumentRequest;
use App\Http\Requests\UpdateFiscalDocumentRequest;
use App\Models\CatalogueItem;
use App\Models\Customer;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentLine;
use App\Models\FiscalDocumentLineTax;
use App\Models\FiscalSeries;
use App\Models\LegalEntity;
use App\Models\TransportDocumentLine;
use App\Models\User;
use App\Models\Workspace;
use App\PaymentMethod;
use App\WithholdingType;
use App\WorkspaceRole;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class FiscalDocumentController extends Controller
{
    public function __construct(private ResolveCustomerPrices $resolvePrices) {}

    public function create(Request $request, PrepareRepeatInvoice $repeat, PrepareCreditNoteCorrection $correction): Response|RedirectResponse
    {
        $legalEntity = $this->legalEntity($request);

        if (! $legalEntity instanceof LegalEntity) {
            return redirect()
                ->route('onboarding')
                ->with('error', 'Conclua primeiro a identidade fiscal da empresa.');
        }

        Gate::authorize('create', FiscalDocument::class);
        Inertia::encryptHistory();

        $requestedType = FiscalDocumentType::tryFrom((string) $request->query('type'));

        if ($requestedType === null || ! in_array($requestedType, FiscalDocumentType::issuable(), true)) {
            $requestedType = FiscalDocumentType::Invoice;
        }

        $request->validate([
            'estabelecimento' => ['sometimes', 'required', 'ulid', 'prohibits:repeat,corrigir,cliente'],
            'serie' => ['sometimes', 'required', 'ulid', 'prohibits:repeat,corrigir,cliente'],
            'repeat' => ['sometimes', 'nullable', 'string', 'max:26'],
            'corrigir' => ['sometimes', 'nullable', 'string', 'max:26'],
            'cliente' => ['sometimes', 'nullable', 'ulid', 'prohibits:repeat,corrigir'],
        ]);

        if ($request->filled('corrigir')) {
            return $this->correctionDraft($legalEntity, (string) $request->query('corrigir'), $correction);
        }

        if ($request->filled('repeat')) {
            try {
                $seed = $repeat->execute($legalEntity, (string) $request->query('repeat'));
            } catch (ValidationException $exception) {
                return redirect()->route('documents.index', ['documento' => $request->query('repeat')])
                    ->with('error', collect($exception->errors())->flatten()->first());
            }
            $props = $this->pageProps($legalEntity, initialCustomer: $seed['customer'], initialItems: $seed['items']);
            $customer = $seed['customer'];
            $props['repeatSource'] = ['public_id' => $seed['source']->public_id, 'document_no' => $seed['source']->document_no];
            $props['document']['customer_public_id'] = $customer->public_id;
            $props['document']['customer'] = [
                'name' => $customer->name,
                'tax_identification_number' => $customer->tax_identification_number ?? '',
                'country_code' => $customer->country_code,
                'address_line' => $customer->address_line ?? '',
            ];
            $props['document']['currency_code'] = $legalEntity->currency_code;
            $props['document']['due_date'] = $customer->payment_terms_days > 0
                ? now('Africa/Luanda')->addDays($customer->payment_terms_days)->toDateString() : null;
            $props['document']['lines'] = array_map(fn (array $line): array => [
                ...$this->emptyLine(SupportedTaxTreatment::forCompany($legalEntity)),
                ...array_intersect_key($line, $this->emptyLine(SupportedTaxTreatment::forCompany($legalEntity))),
                'operation_date' => now('Africa/Luanda')->toDateString(),
            ], $seed['lines']);

            return Inertia::render('Invoices/Create', $props);
        }

        if ($request->filled('cliente')) {
            abort_unless($requestedType === FiscalDocumentType::Invoice, 404);
            $customer = $legalEntity->customers()
                ->where('workspace_id', $legalEntity->workspace_id)
                ->where('is_active', true)
                ->where('public_id', $request->query('cliente'))->firstOrFail();
            Gate::authorize('view', $customer);
            $props = $this->pageProps($legalEntity, initialCustomer: $customer);
            $props['initialCustomerId'] = $customer->public_id;

            return Inertia::render('Invoices/Create', $props);
        }

        $props = $this->pageProps($legalEntity, null, $requestedType);
        if ($request->filled('serie')) {
            $matching = array_filter($props['eligibleSeries'], static fn (array $row): bool => $row['device'] && $row['establishment_public_id'] === $request->query('estabelecimento')
                && $row['document_type'] === $request->query('type') && $row['environment'] === 'production');
            abort_unless(count($matching) === 1 && reset($matching)['public_id'] === $request->query('serie'), 404);
        }
        if ($request->filled('estabelecimento')) {
            $site = $request->query('estabelecimento');
            abort_unless(in_array($site, array_column($props['establishments'], 'public_id'), true), 404);
            $props['document']['establishment_public_id'] = $site;
        }

        return Inertia::render('Invoices/Create', $props);
    }

    public function store(
        StoreFiscalDocumentRequest $request,
        SaveFiscalDocumentDraft $saveDraft,
    ): RedirectResponse {
        $legalEntity = $request->currentLegalEntity();
        $user = $request->user();

        abort_unless($legalEntity instanceof LegalEntity && $user instanceof User, 404);
        $document = $saveDraft->execute($legalEntity, $user, $request->documentProfile());

        return redirect()
            ->route('invoices.edit', $document)
            ->with('success', 'Rascunho guardado. Nenhum número fiscal foi consumido.');
    }

    public function edit(Request $request, FiscalDocument $fiscalDocument, PrepareCreditNoteCorrection $correction): Response
    {
        $legalEntity = $this->legalEntity($request);

        abort_unless(
            $legalEntity instanceof LegalEntity
                && $fiscalDocument->workspace_id === $legalEntity->workspace_id
                && $fiscalDocument->legal_entity_id === $legalEntity->id,
            404,
        );
        Gate::authorize('update', $fiscalDocument);
        Inertia::encryptHistory();

        $fiscalDocument->load(['customer', 'lines.taxes', 'lines.originTransportLine', 'settlements.settledDocument', 'withholdings']);

        $props = $this->pageProps($legalEntity, $fiscalDocument);
        $guided = $correction->forDraft($fiscalDocument);

        if ($guided !== null) {
            $props['creditGuide'] = $guided['guide'];
            $props['document']['lines'] = $guided['lines'];
        }

        return Inertia::render('Invoices/Create', $props);
    }

    /**
     * A credit note against an issued invoice, drafted from its own lines.
     */
    private function correctionDraft(LegalEntity $legalEntity, string $sourcePublicId, PrepareCreditNoteCorrection $correction): Response|RedirectResponse
    {
        try {
            $seed = $correction->execute($legalEntity, $sourcePublicId);
        } catch (ValidationException $exception) {
            return redirect()->route('documents.index', ['documento' => $sourcePublicId])
                ->with('error', collect($exception->errors())->flatten()->first());
        }

        $source = $seed['source'];
        $customer = $seed['customer'];
        $props = $this->pageProps($legalEntity, null, FiscalDocumentType::CreditNote);
        $props['creditGuide'] = $seed['guide'];
        $props['document'] = [
            ...$props['document'],
            'due_date' => null,
            'currency_code' => $source->currency_code,
            'establishment_public_id' => $seed['establishment']->public_id
                ?? $props['document']['establishment_public_id'],
            'customer_public_id' => $customer?->public_id,
            'customer' => $customer instanceof Customer ? [
                'name' => $customer->name,
                'tax_identification_number' => $customer->tax_identification_number ?? '',
                'country_code' => $customer->country_code,
                'address_line' => $customer->address_line ?? '',
            ] : [
                'name' => $source->customer_name,
                'tax_identification_number' => $source->customer_tax_identification_number ?? '',
                'country_code' => $source->customer_country_code,
                'address_line' => $source->customer_address ?? '',
            ],
            'references_document_public_id' => $source->public_id,
            'references_document_no' => $source->document_no,
            'lines' => $seed['lines'],
        ];

        return Inertia::render('Invoices/Create', $props);
    }

    public function update(
        UpdateFiscalDocumentRequest $request,
        FiscalDocument $fiscalDocument,
        SaveFiscalDocumentDraft $saveDraft,
    ): RedirectResponse {
        $legalEntity = $request->currentLegalEntity();
        $user = $request->user();

        abort_unless(
            $legalEntity instanceof LegalEntity
                && $user instanceof User
                && $fiscalDocument->workspace_id === $legalEntity->workspace_id
                && $fiscalDocument->legal_entity_id === $legalEntity->id,
            404,
        );
        $document = $saveDraft->execute(
            $legalEntity,
            $user,
            $request->documentProfile(),
            $fiscalDocument,
            (int) $request->validated('revision'),
        );

        return redirect()
            ->route('invoices.edit', $document)
            ->with('success', "Rascunho actualizado · revisão {$document->revision}.");
    }

    /**
     * @param  Collection<int, CatalogueItem>|null  $initialItems
     * @return array<string, mixed>
     */
    private function pageProps(
        LegalEntity $legalEntity,
        ?FiscalDocument $document = null,
        FiscalDocumentType $requestedType = FiscalDocumentType::Invoice,
        ?Customer $initialCustomer = null,
        ?Collection $initialItems = null,
    ): array {
        $establishments = $legalEntity->establishments()
            ->where('is_active', true)
            ->orderByDesc('is_head_office')
            ->orderBy('name')
            ->get();
        $customers = $legalEntity->customers()
            ->where('is_active', true)
            ->orderBy('name')
            ->limit(250)
            ->get();
        if ($initialCustomer !== null) {
            $customers = $customers->merge([$initialCustomer]);
        }
        $agreedPrices = $this->resolvePrices->forCustomers($customers);
        $catalogueItems = $legalEntity->catalogueItems()
            ->where('is_active', true)
            ->orderBy('name')
            ->limit(500)
            ->get();
        if ($initialItems !== null) {
            $catalogueItems = $catalogueItems->merge($initialItems);
        }
        $adjustable = $legalEntity->fiscalDocuments()
            ->with(['customer', 'submissions', 'lines'])
            ->withSum(['settledBy as settled_minor' => fn ($query) => $query->whereHas('receipt', fn ($receipt) => $receipt->where('status', '!=', FiscalDocumentStatus::Draft)),
            ], 'amount_minor')
            ->whereNotNull('document_no')
            ->whereIn('document_type', [
                FiscalDocumentType::Invoice,
                FiscalDocumentType::InvoiceReceipt,
                FiscalDocumentType::SalesTicket,
                FiscalDocumentType::GenericInvoice,
                FiscalDocumentType::DebitNote,
                FiscalDocumentType::CreditNote,
            ])
            ->latest('document_date')
            ->limit(200)
            ->get();
        $user = request()->user();
        $deviceReady = $user instanceof User && ProductionSeries::canApprove($user, $legalEntity);
        $blocked = $user instanceof User ? EstablishmentRepresentatives::blocked($user, $legalEntity) : [];
        $today = now('Africa/Luanda');
        $staff = request()->user()?->isSupportStaff() && config('impersonation.enabled')
            && ! session()->has((string) config('impersonation.session.impersonator'));
        $series = $legalEntity->fiscalSeries()
            ->unless($staff, fn ($query) => $query->where('environment', 'production'))
            ->where('workspace_id', $legalEntity->workspace_id)
            ->with(['establishment', 'agtConnection:id,workspace_id,legal_entity_id,environment,status,schema_version,verified_at,establishment_number,device_signing'])
            ->whereHas('establishment', fn ($query) => $query->where('is_active', true))
            ->whereIn('status', [FiscalSeriesStatus::Open, FiscalSeriesStatus::InUse])
            ->where('contingency_indicator', FiscalSeriesContingency::Normal)
            ->where('invoicing_method', 'FESF')
            ->whereColumn('next_number', '<=', 'last_authorized_number')
            ->whereHas('agtConnection', fn ($query) => $query->where('status', 'verified')->where('schema_version', '2.0'))
            ->where(function ($query) use ($deviceReady): void {
                $query->whereHas('agtConnection', fn ($connection) => $connection->whereNull('device_signing'));
                if ($deviceReady) {
                    $query->orWhere(fn ($q) => $q->where('environment', 'production')->whereIn('document_type', FiscalDocumentType::issuable())
                        ->where('series_year', now('Africa/Luanda')->year)
                        ->whereHas('agtConnection', fn ($connection) => $connection->whereNotNull('device_signing')));
                }
            })
            ->orderBy('environment')
            ->orderByDesc('series_year')
            ->orderBy('series_code')
            ->get();

        return [
            'recoveryScope' => $legalEntity->public_id,
            'representativeSeries' => $deviceReady && $blocked === [] ? [] : ProductionSeries::available($legalEntity, $today)
                ->filter(fn (FiscalSeries $row): bool => ! $deviceReady || isset($blocked[$row->establishment->public_id]))
                ->map(fn (FiscalSeries $series): array => ProductionSeries::summary($series, $today))->values()->all(),
            'creditGuide' => null,
            'transportLines' => TransportDocumentLine::query()
                ->where('workspace_id', $legalEntity->workspace_id)
                ->where('legal_entity_id', $legalEntity->id)
                ->whereHas('transportDocument', fn ($query) => $query->where('status', 'issued')->where('movement_direction', 'outgoing'))
                ->with('transportDocument')->latest('id')->limit(500)->get()
                ->map(fn ($line): array => [
                    'value' => $line->public_id,
                    'label' => $line->transportDocument->document_no.' · '.$line->product_description,
                    'tax_id' => $line->transportDocument->recipient_tax_identification_number,
                ]),
            'company' => [
                'legal_name' => $legalEntity->legal_name,
                'trade_name' => $legalEntity->trade_name,
                'tax_identification_number' => $legalEntity->tax_identification_number,
                'currency_code' => $legalEntity->currency_code,
            ],
            'establishments' => $establishments->map(fn ($establishment): array => [
                'public_id' => $establishment->public_id,
                'name' => $establishment->name,
                'code' => $establishment->code,
                'address_line' => $establishment->address_line,
                'is_head_office' => $establishment->is_head_office,
            ])->values()->all(),
            'catalogueItems' => $catalogueItems->map(fn (CatalogueItem $item): array => [
                'public_id' => $item->public_id,
                'code' => $item->code,
                'name' => $item->name,
                'description' => $item->description,
                'unit_of_measure' => $item->unit_of_measure,
                'unit_price' => number_format($item->unit_price_minor / 100, 2, '.', ''),
                'type' => $item->type->value,
                'tax_type' => $item->tax_type,
                'tax_code' => $item->tax_code,
                'tax_percentage' => $item->tax_percentage,
                'tax_exemption_code' => $item->tax_exemption_code,
            ])->values()->all(),
            'customers' => $customers->map(fn (Customer $customer): array => [
                'public_id' => $customer->public_id,
                'name' => $customer->name,
                'tax_identification_number' => $customer->tax_identification_number,
                'country_code' => $customer->country_code,
                'address_line' => $customer->address_line,
                'payment_terms_days' => $customer->payment_terms_days,
                // What this customer pays, keyed by article, so choosing one
                // fills the line at the agreed figure rather than the list
                // price. Resolved centrally: an override beats their tabela,
                // and the tabela beats the catalogue.
                'agreed_prices' => array_map(
                    fn (int $minor): string => number_format($minor / 100, 2, '.', ''),
                    $agreedPrices[$customer->public_id] ?? [],
                ),
                // Whether this buyer keeps tax back. Offered on the document
                // rather than applied to it: the person issuing still has to
                // agree, because the rate turns on what is being supplied.
                'withholding' => $customer->withholding_type === null
                    ? null
                    : [
                        'type' => $customer->withholding_type->value,
                        'rate_percentage' => number_format(
                            ($customer->withholding_rate_basis_points
                                ?? $customer->withholding_type->suggestedRateBasisPoints()) / 100,
                            2,
                            '.',
                            '',
                        ),
                    ],
            ])->values()->all(),
            'operationTypes' => collect(FiscalOperationType::cases())
                ->map(fn (FiscalOperationType $type): array => [
                    'value' => $type->value,
                    'label' => $type->label(),
                ])->all(),
            'taxTreatments' => SupportedTaxTreatment::options($legalEntity),
            'eligibleSeries' => $series
                ->reject(fn (FiscalSeries $row): bool => $row->environment === 'production' && isset($blocked[$row->establishment->public_id]))
                ->filter(fn (FiscalSeries $row): bool => $row->agtConnection->device_signing === null
                    || ProductionSeries::status($row, $today) === 'available')
                ->map(fn (FiscalSeries $fiscalSeries): array => [
                    'public_id' => $fiscalSeries->public_id,
                    'environment' => $fiscalSeries->environment,
                    'device' => $fiscalSeries->agtConnection->device_signing !== null,
                    'series_code' => $fiscalSeries->series_code,
                    'series_year' => $fiscalSeries->series_year,
                    'document_type' => $fiscalSeries->document_type->value,
                    'document_type_label' => $fiscalSeries->document_type->label(),
                    'establishment_public_id' => $fiscalSeries->establishment->public_id,
                    'next_number' => $fiscalSeries->next_number,
                    'remaining_numbers' => $fiscalSeries->remainingNumbers(),
                ])
                ->values()
                ->all(),
            'document' => $this->documentProps(
                $document,
                $establishments->first()?->public_id,
                $requestedType,
                SupportedTaxTreatment::forCompany($legalEntity),
            ),
            'documentTypes' => array_map(
                fn (FiscalDocumentType $type): array => [
                    'value' => $type->value,
                    'label' => $type->label(),
                    'is_adjustment' => $type->isAdjustment(),
                    'is_feminine' => $type->isFeminine(),
                    'is_receipt' => $type->isReceipt(),
                    'settles_other_documents' => $type->settlesOtherDocuments(),
                    'requires_lines' => $type->requiresLines(),
                    'requires_line_operation_date' => $type->requiresLineOperationDate(),
                ],
                FiscalDocumentType::issuable(),
            ),
            'adjustableDocuments' => $adjustable->map(fn (FiscalDocument $issued): array => [
                'lines' => $issued->lines->map(fn (FiscalDocumentLine $line): array => [
                    'line_number' => $line->line_number,
                    'product_description' => $line->product_description,
                ])->values()->all(),
                'public_id' => $issued->public_id,
                'document_no' => $issued->document_no,
                'document_date' => $issued->document_date->toDateString(),
                'customer_name' => $issued->customer_name,
                'customer_public_id' => $issued->customer?->public_id,
                'currency_code' => $issued->currency_code,
                'settleable' => ! $issued->document_type->isReceipt()
                    && CurrentAgtState::acceptanceEvidenceSatisfied($issued)
                    && ! $issued->document_type->reducesReceivable(),
                'gross_total_minor' => $issued->gross_total_minor,
                'outstanding_minor' => max(
                    0,
                    $issued->gross_total_minor - (int) ($issued->settled_minor ?? 0),
                ),
            ])->values()->all(),
            'paymentMethods' => PaymentMethod::options(),
            'currencies' => [FiscalDocument::ISSUANCE_CURRENCY],
            'withholdingTypes' => WithholdingType::options(),
            'permissions' => [
                // A new document can be issued by whoever may prepare one: the
                // composer saves it first, then asks to confirm.
                'issue' => $document instanceof FiscalDocument
                    ? Gate::allows('issue', $document)
                    : Gate::allows('create', FiscalDocument::class),
            ],
            'guardrails' => [
                'draft_only' => true,
                'schema_version' => (string) config('agt.schema_version', '2.0'),
                'number_assigned' => false,
                'mfa_enabled' => request()->user()?->hasEnabledTwoFactorAuthentication() === true,
                // Two-step verification, or the owner's waiver of it for issuing.
                'issuing_verified' => ($user = request()->user()) instanceof User
                    && IssuingVerification::satisfiedBy($user, $legalEntity->workspace_id),
                'can_waive_mfa' => request()->attributes->get('currentWorkspaceMembership')?->role === WorkspaceRole::Owner,
                'password_confirmed' => time() - (int) request()->session()->get('auth.password_confirmed_at', 0)
                    < (int) config('auth.password_timeout', 10800),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function documentProps(
        ?FiscalDocument $document,
        ?string $defaultEstablishmentPublicId,
        FiscalDocumentType $requestedType, SupportedTaxTreatment $defaultTax,
    ): array {
        if (! $document instanceof FiscalDocument) {
            return [
                'public_id' => null,
                'revision' => 0,
                'status' => 'draft',
                'document_no' => null,
                'document_type' => $requestedType->value,
                'document_date' => now('Africa/Luanda')->toDateString(),
                'due_date' => now('Africa/Luanda')->addDays(30)->toDateString(),
                'goods_available_at' => '',
                'goods_available_location' => '',
                'currency_code' => FiscalDocument::ISSUANCE_CURRENCY,
                'exchange_rate' => '1',
                'withholdings' => [],
                'withholding_total' => '0',
                'establishment_public_id' => $defaultEstablishmentPublicId,
                'customer_public_id' => null,
                'customer' => [
                    'name' => '',
                    'tax_identification_number' => '',
                    'country_code' => 'AO',
                    'address_line' => '',
                ],
                'notes' => '',
                'references_document_public_id' => null,
                'references_document_no' => null,
                'adjustment_reason' => '',
                'payment_method' => PaymentMethod::Cash->value,
                'payment_date' => now('Africa/Luanda')->toDateString(),
                'settlements' => [],
                'lines' => $requestedType->requiresLines() ? [$this->emptyLine($defaultTax)] : [],
                'totals' => $this->totalsProps(0, 0, 0, 0),
            ];
        }

        return [
            'public_id' => $document->public_id,
            'revision' => $document->revision,
            'status' => $document->status->value,
            'document_no' => $document->document_no,
            'document_type' => $document->document_type->value,
            'document_date' => $document->document_date->toDateString(),
            'due_date' => $document->due_date?->toDateString(),
            'goods_available_at' => $document->goods_available_at?->format('Y-m-d\\TH:i') ?? '',
            'goods_available_location' => $document->goods_available_location ?? '',
            'currency_code' => $document->currency_code,
            'exchange_rate' => number_format($document->exchange_rate_micro / 1_000_000, 6, '.', ''),
            'withholdings' => $this->withholdingProps($document),
            'withholding_total' => (string) CanonicalNumber::fromMinorUnits((int) $document->withholdings->sum('amount_minor')),
            'establishment_public_id' => $document->establishment->public_id,
            'customer_public_id' => $document->customer?->public_id,
            'references_document_public_id' => $document->referencesDocument?->public_id,
            'references_document_no' => $document->references_document_no,
            'adjustment_reason' => $document->adjustment_reason ?? '',
            'payment_method' => ($document->payment_method ?? PaymentMethod::Cash)->value,
            'payment_date' => $document->payment_date?->toDateString()
                ?? now('Africa/Luanda')->toDateString(),
            'settlements' => $document->settlements
                ->map(fn ($settlement): array => [
                    'document_public_id' => $settlement->settledDocument->public_id,
                    'document_no' => $settlement->settled_document_no,
                    'amount' => number_format($settlement->amount_minor / 100, 2, '.', ''),
                ])
                ->values()
                ->all(),
            'customer' => [
                'name' => $document->customer_name,
                'tax_identification_number' => $document->customer_tax_identification_number,
                'country_code' => $document->customer_country_code,
                'address_line' => $document->customer_address ?? '',
            ],
            'notes' => $document->notes ?? '',
            'lines' => $document->lines
                ->map(fn (FiscalDocumentLine $line): array => $this->lineProps($line))
                ->values()
                ->all(),
            'totals' => $this->totalsProps(
                $document->settlement_total_minor,
                $document->net_total_minor,
                $document->tax_payable_minor,
                $document->gross_total_minor,
            ),
        ];
    }

    /** @return array<string, mixed> */
    private function lineProps(FiscalDocumentLine $line): array
    {
        /** @var FiscalDocumentLineTax|null $tax */
        $tax = $line->taxes->first();

        return [
            'reference_line_number' => $line->reference_line_number === null ? '' : (string) $line->reference_line_number,
            'origin_transport_line_public_id' => $line->originTransportLine->public_id ?? '',
            'operation_type' => $line->operation_type->value,
            'operation_date' => $line->operation_date?->toDateString() ?? '',
            'product_code' => $line->product_code,
            'product_description' => $line->product_description,
            'quantity' => (string) CanonicalNumber::fromScaledInteger(
                $line->quantity_units,
                $line->quantity_scale,
            ),
            'unit_of_measure' => $line->unit_of_measure,
            'unit_price' => (string) CanonicalNumber::fromMinorUnits($line->unit_price_base_minor),
            'discount_percentage' => (string) CanonicalNumber::fromBasisPoints($line->discount_rate_basis_points),
            'tax_treatment' => $this->taxTreatmentValue($tax),
        ];
    }

    /** @return array<string, string> */
    private function emptyLine(SupportedTaxTreatment $defaultTax): array
    {
        return [
            'operation_type' => FiscalOperationType::GoodsTransfer->value,
            'operation_date' => now('Africa/Luanda')->toDateString(),
            'product_code' => '',
            'product_description' => '',
            'quantity' => '1',
            'unit_of_measure' => 'un',
            'unit_price' => '0',
            'discount_percentage' => '0',
            'tax_treatment' => $defaultTax->value,
        ];
    }

    private function taxTreatmentValue(?FiscalDocumentLineTax $tax): string
    {
        if ($tax === null) {
            return '';
        }

        return SupportedTaxTreatment::fromLegacyComponents(
            $tax->tax_type,
            $tax->tax_code,
            (string) CanonicalNumber::fromBasisPoints($tax->tax_rate_basis_points),
            $tax->tax_exemption_code,
        )->value ?? '';
    }

    /** @return array<string, string> */
    /**
     * What the buyer keeps back, in the shape the form edits it.
     *
     * Only the type and the rate come back: the base and the amount are worked
     * out from the document when it is saved, so there is nothing here for the
     * form to get out of step with.
     *
     * @return list<array{type: string, rate_percentage: string}>
     */
    private function withholdingProps(FiscalDocument $document): array
    {
        $rows = [];

        foreach ($document->withholdings as $withholding) {
            $rows[] = [
                'type' => $withholding->withholding_type->value,
                'rate_percentage' => number_format(
                    $withholding->rate_basis_points / 100,
                    2,
                    '.',
                    '',
                ),
            ];
        }

        return $rows;
    }

    /** @return array<string, string> */
    private function totalsProps(int $settlement, int $net, int $tax, int $gross): array
    {
        return [
            'settlement' => (string) CanonicalNumber::fromMinorUnits($settlement),
            'net' => (string) CanonicalNumber::fromMinorUnits($net),
            'tax' => (string) CanonicalNumber::fromMinorUnits($tax),
            'gross' => (string) CanonicalNumber::fromMinorUnits($gross),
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
