<?php

namespace App\Fiscal\Documents;

use App\Actions\PrepareRepeatInvoice;
use App\Analytics\DocumentSnapshot;
use App\Analytics\ReceivablesQuery;
use App\FiscalDocumentStatus;
use App\FiscalDocumentType;
use App\Models\AgtSubmission;
use App\Models\FiscalDocument;
use App\Models\LegalEntity;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;
use Inertia\ScrollMetadata;

final class FiscalDocumentRegister
{
    public function __construct(
        private DocumentSnapshot $snapshot,
        private CreditNoteEligibility $creditNotes,
        private ReceivablesQuery $receivables,
    ) {}

    /**
     * One document for the detail panel: the same row the list shows, its
     * snapshot and its history.
     *
     * Looked up inside the company only, so a public id from another
     * workspace finds nothing rather than someone else's invoice.
     *
     * @return array<string, mixed>|null
     */
    public function selected(LegalEntity $legalEntity, string $publicId, bool $canPrepareDocuments): ?array
    {
        $document = $this->receivables->withBalances(FiscalDocument::query())
            ->where('workspace_id', $legalEntity->workspace_id)
            ->where('legal_entity_id', $legalEntity->id)
            ->where('public_id', $publicId)
            ->with([
                'customer:id,public_id,email',
                'establishment:id,public_id,name,code',
                'submissions' => fn ($query) => $query->latest('id'),
            ])
            ->first();

        if (! $document instanceof FiscalDocument) {
            return null;
        }

        return [
            ...$this->present($document, $canPrepareDocuments),
            'snapshot' => $this->snapshot->describe($document, CarbonImmutable::now()),
            'history' => $this->withDeliveryNotes($document, $this->snapshot->history($document)),
            'credit_note' => $this->creditNote($document, $canPrepareDocuments),
        ];
    }

    /**
     * Whether the panel offers a credit note drafted from this document's
     * lines, and why not when it is the kind of document that could have one.
     * Worked out for the opened document only: the AGT evidence it needs is
     * too much to read for every row of the list.
     *
     * @return array{available: bool, reason: string|null}|null
     */
    private function creditNote(FiscalDocument $document, bool $canPrepareDocuments): ?array
    {
        if (! $canPrepareDocuments
            || $document->document_no === null
            || ! in_array($document->document_type, CreditNoteEligibility::CORRECTABLE, true)) {
            return null;
        }

        $obstacle = $this->creditNotes->obstacle($document);

        return [
            'available' => $obstacle === null,
            'reason' => $obstacle?->webMessage(),
        ];
    }

    /**
     * What happened to the sending, beside what happened to the document: that
     * it was emailed, and that the customer opened it. These are delivery
     * notes rather than fiscal evidence, so they come from the document's own
     * columns and are laid into the same newest-first list.
     *
     * @param  list<array{type: string, label: string, tone: string, actor_name: string|null, document_no: string|null, occurred_at: string}>  $history
     * @return list<array{type: string, label: string, tone: string, actor_name: string|null, document_no: string|null, occurred_at: string}>
     */
    private function withDeliveryNotes(FiscalDocument $document, array $history): array
    {
        $notes = [];

        if ($document->sent_to_customer_at !== null) {
            $notes[] = [
                'type' => 'sent_to_customer',
                'label' => $document->sent_to_email === null
                    ? 'Enviado ao cliente'
                    : "Enviado a {$document->sent_to_email}",
                'tone' => 'pending',
                'actor_name' => null,
                'document_no' => null,
                'occurred_at' => $document->sent_to_customer_at->toIso8601String(),
            ];
        }

        if ($document->first_opened_by_customer_at !== null) {
            $notes[] = [
                'type' => 'opened_by_customer',
                'label' => 'Aberta pelo cliente',
                'tone' => 'done',
                'actor_name' => null,
                'document_no' => null,
                'occurred_at' => $document->first_opened_by_customer_at->toIso8601String(),
            ];
        }

        $all = [...$history, ...$notes];

        usort($all, fn (array $a, array $b): int => strcmp($b['occurred_at'], $a['occurred_at']));

        return $all;
    }

    /**
     * @param  array{
     *     q: string,
     *     status: string,
     *     family: string,
     *     type: string,
     *     establishment: string,
     *     from: string,
     *     to: string
     * }  $filters
     * @return array<string, mixed>
     */
    public function for(
        LegalEntity $legalEntity,
        array $filters,
        bool $canPrepareDocuments,
    ): array {
        $documents = $this->paginate($legalEntity, $filters);

        return [
            'documents' => Inertia::scroll([
                'data' => array_values($documents->getCollection()
                    ->map(fn (FiscalDocument $document): array => $this->present(
                        $document,
                        $canPrepareDocuments,
                    ))
                    ->all()),
                'total' => $documents->total(),
            ], metadata: ScrollMetadata::fromPaginator($documents)),
            'summary' => $this->summary($legalEntity),
            'filters' => $filters,
            'options' => [
                'statuses' => [
                    ['value' => 'all', 'label' => 'Todos os estados'],
                    ['value' => 'draft', 'label' => 'Rascunhos'],
                    ['value' => 'active', 'label' => 'Em curso'],
                    ['value' => 'valid', 'label' => 'Validados'],
                    ['value' => 'attention', 'label' => 'Requer atenção'],
                ],
                'families' => [
                    ['value' => 'all', 'label' => 'Todos'],
                    ['value' => 'invoice', 'label' => 'Facturas'],
                    ['value' => 'receipt', 'label' => 'Recibos'],
                    ['value' => 'adjustment', 'label' => 'Notas de correcção'],
                ],
                'types' => array_map(
                    fn (FiscalDocumentType $type): array => [
                        'value' => $type->value,
                        'label' => "{$type->value} · {$type->label()}",
                    ],
                    FiscalDocumentType::cases(),
                ),
                'establishments' => array_values($legalEntity->establishments()
                    ->orderByDesc('is_head_office')
                    ->orderBy('name')
                    ->get(['public_id', 'name', 'code', 'is_active'])
                    ->map(fn ($establishment): array => [
                        'value' => $establishment->public_id,
                        'label' => $establishment->name,
                        'hint' => $establishment->is_active
                            ? $establishment->code
                            : "{$establishment->code} · inactivo",
                    ])
                    ->all()),
            ],
            'permissions' => [
                'create' => $canPrepareDocuments,
            ],
        ];
    }

    /**
     * The phone's list has no balances, email addresses or delivery controls.
     * Load just the printed fields and the evidence needed for the AGT label.
     *
     * @return Builder<FiscalDocument>
     */
    public function mobileRows(LegalEntity $legalEntity, string $search = ''): Builder
    {
        $query = FiscalDocument::query()
            ->where('workspace_id', $legalEntity->workspace_id)
            ->where('legal_entity_id', $legalEntity->id)
            ->select([
                'id', 'public_id', 'status', 'document_no', 'document_date',
                'customer_name', 'gross_total_minor', 'currency_code', 'first_opened_by_customer_at',
            ])
            ->with('submissions:id,fiscal_document_id,status,qualified_projection,reducer_version')
            ->latest('document_date')
            ->latest('id');

        $this->applySearch($query, $search);

        return $query;
    }

    /** @return array<string, mixed> */
    public function mobileRow(FiscalDocument $document): array
    {
        $status = CurrentAgtState::status($document);

        return [
            'public_id' => $document->public_id,
            'document_no' => $document->document_no,
            'customer_name' => $document->customer_name,
            'document_date' => $document->document_date->toDateString(),
            'gross_total_minor' => $document->gross_total_minor,
            'currency_code' => $document->currency_code,
            'status_label' => $status->label(),
            'tone' => self::mobileTone($status->value),
            'opened_by_customer' => $document->first_opened_by_customer_at !== null,
        ];
    }

    public static function mobileTone(string $status): string
    {
        return match (true) {
            $status === 'valid' => 'positive',
            in_array($status, CurrentAgtState::ATTENTION, true) => 'critical',
            default => 'neutral',
        };
    }

    /** @param  Builder<FiscalDocument>  $query */
    private function applySearch(Builder $query, string $term): void
    {
        if ($term !== '') {
            $search = "%{$term}%";

            $query->where(function (Builder $matching) use ($search): void {
                $matching
                    ->whereSearchLike('document_no', $search)
                    ->orWhereSearchLike('customer_name', $search)
                    ->orWhereSearchLike('customer_tax_identification_number', $search);
            });
        }
    }

    /**
     * One page of the register, newest first, matching the filters.
     *
     * @param  array{
     *     q: string,
     *     status: string,
     *     family: string,
     *     type: string,
     *     establishment: string,
     *     from: string,
     *     to: string
     * }  $filters
     * @return LengthAwarePaginator<int, FiscalDocument>
     */
    public function paginate(LegalEntity $legalEntity, array $filters): LengthAwarePaginator
    {
        $query = FiscalDocument::query()
            ->where('workspace_id', $legalEntity->workspace_id)
            ->where('legal_entity_id', $legalEntity->id)
            ->select([
                'id',
                'public_id',
                'workspace_id',
                'legal_entity_id',
                'establishment_id',
                'customer_id',
                'document_type',
                'status',
                'document_no',
                'document_date',
                'due_date',
                'currency_code',
                'customer_name',
                'customer_tax_identification_number',
                'gross_total_minor',
                'issued_at',
                'sent_to_customer_at',
                'sent_to_email',
                'send_count',
                'first_opened_by_customer_at',
                'open_count',
                'created_at',
                'updated_at',
            ])
            ->with([
                'customer:id,public_id,email',
                'establishment:id,public_id,name,code',
                'submissions:id,public_id,fiscal_document_id,status,request_id,safe_message,updated_at,qualified_projection,reducer_version',
            ]);

        $this->applyFilters($query, $legalEntity, $filters);
        $this->receivables->withBalances($query);

        return $query
            ->latest('document_date')
            ->latest('id')
            ->paginate(25)
            ->withQueryString();
    }

    /**
     * @param  Builder<FiscalDocument>  $query
     * @param  array{
     *     q: string,
     *     status: string,
     *     family: string,
     *     type: string,
     *     establishment: string,
     *     from: string,
     *     to: string
     * }  $filters
     */
    private function applyFilters(
        Builder $query,
        LegalEntity $legalEntity,
        array $filters,
    ): void {
        $this->applySearch($query, $filters['q']);

        if ($filters['type'] !== '') {
            $query->where('document_type', $filters['type']);
        } elseif ($filters['family'] !== 'all') {
            $query->whereIn('document_type', $this->familyTypes($filters['family']));
        }

        if ($filters['establishment'] !== '') {
            $establishmentId = $legalEntity->establishments()
                ->where('public_id', $filters['establishment'])
                ->value('id');

            $query->where('establishment_id', $establishmentId);
        }

        if ($filters['from'] !== '') {
            $query->whereDate('document_date', '>=', $filters['from']);
        }

        if ($filters['to'] !== '') {
            $query->whereDate('document_date', '<=', $filters['to']);
        }

        $this->applyWorkflowStatus($query, $legalEntity, $filters['status']);
    }

    /** @param Builder<FiscalDocument> $query */
    private function applyWorkflowStatus(
        Builder $query,
        LegalEntity $legalEntity,
        string $status,
    ): void {
        if ($status === 'all') {
            return;
        }

        if ($status === 'draft') {
            $query->where('status', FiscalDocumentStatus::Draft);

            return;
        }

        CurrentAgtState::matching($query, match ($status) {
            'active' => CurrentAgtState::ACTIVE,
            'valid' => ['valid'],
            'attention' => CurrentAgtState::ATTENTION,
            default => [],
        });
    }

    /** @return list<string> */
    private function familyTypes(string $family): array
    {
        return array_values(array_map(
            fn (FiscalDocumentType $type): string => $type->value,
            array_filter(
                FiscalDocumentType::cases(),
                fn (FiscalDocumentType $type): bool => match ($family) {
                    'receipt' => $type->isReceipt(),
                    'adjustment' => $type->isAdjustment(),
                    'invoice' => ! $type->isReceipt() && ! $type->isAdjustment(),
                    default => false,
                },
            ),
        ));
    }

    /** @return array{total: int, draft: int, active: int, valid: int, attention: int} */
    private function summary(LegalEntity $legalEntity): array
    {
        $query = FiscalDocument::query()->where('workspace_id', $legalEntity->workspace_id)->where('legal_entity_id', $legalEntity->id);

        return [
            'total' => $query->clone()->count(),
            'draft' => CurrentAgtState::matching($query->clone(), ['draft'])->count(),
            'active' => CurrentAgtState::matching($query->clone(), CurrentAgtState::ACTIVE)->count(),
            'valid' => CurrentAgtState::matching($query->clone(), ['valid'])->count(),
            'attention' => CurrentAgtState::matching($query->clone(), CurrentAgtState::ATTENTION)->count(),
        ];
    }

    /** @return array<string, mixed> */
    public function present(FiscalDocument $document, bool $canPrepareDocuments): array
    {
        $submission = $document->submissions->first();
        $workflowStatus = CurrentAgtState::status($document)->value;
        $workflowLabel = AgtStatusPresentation::label($document, CarbonImmutable::now());
        $deliveryEmail = $document->customer?->email;

        return [
            'public_id' => $document->public_id,
            'document_no' => $document->document_no,
            'document_type' => $document->document_type->value,
            'document_type_label' => $document->document_type->label(),
            'family' => $this->family($document->document_type),
            'document_date' => $document->document_date->toDateString(),
            'due_date' => $document->due_date?->toDateString(),
            'customer_public_id' => $document->customer?->public_id,
            'customer_name' => $document->customer_name,
            'customer_tax_identification_number' => $document->customer_tax_identification_number,
            'establishment' => [
                'public_id' => $document->establishment->public_id,
                'name' => $document->establishment->name,
                'code' => $document->establishment->code,
            ],
            'gross_total_minor' => $document->gross_total_minor,
            'currency_code' => $document->currency_code,
            'balance' => $this->balance($document),
            'status' => $document->status->value,
            'status_label' => $document->status->label(),
            'workflow_status' => $workflowStatus,
            'workflow_label' => $workflowLabel,
            'workflow_message' => AgtStatusPresentation::describe($document, CarbonImmutable::now())['explanation']['message'],
            'agt_operational' => AgtStatusPresentation::describe($document, CarbonImmutable::now()),
            'submission' => $submission instanceof AgtSubmission ? [
                'public_id' => $submission->public_id,
                'status' => CurrentAgtState::status($document)->value,
                'status_label' => AgtStatusPresentation::label($document, CarbonImmutable::now()),
                'request_id' => $submission->request_id,
            ] : null,
            'issued_at' => $document->issued_at?->toIso8601String(),
            'updated_at' => $document->updated_at?->toIso8601String(),
            'sent_at' => $document->sent_to_customer_at?->toIso8601String(),
            'send_count' => $document->send_count,
            'opened_at' => $document->first_opened_by_customer_at?->toIso8601String(),
            'open_count' => $document->open_count,
            'delivery_email' => is_string($deliveryEmail) && trim($deliveryEmail) !== ''
                ? trim($deliveryEmail)
                : null,
            'can_repeat' => $canPrepareDocuments && PrepareRepeatInvoice::supports($document),
            'can_edit' => $canPrepareDocuments && $document->isMutable(),
            'can_print' => $document->document_no !== null,
            'can_send' => $canPrepareDocuments
                && $document->document_no !== null
                && is_string($deliveryEmail)
                && trim($deliveryEmail) !== '',
        ];
    }

    private function family(FiscalDocumentType $type): string
    {
        if ($type->isAdjustment()) {
            return 'adjustment';
        }

        if ($type->isReceipt()) {
            return 'receipt';
        }

        return 'invoice';
    }

    /** @return array{outstanding_minor: int, label: string, tone: string}|null */
    private function balance(FiscalDocument $document): ?array
    {
        if ($document->status === FiscalDocumentStatus::Draft
            || ! in_array($document->document_type->value, ReceivablesQuery::billableTypes(), true)) {
            return null;
        }

        $outstanding = $this->receivables->outstandingMinor($document);
        $overdue = $outstanding > 0
            && $document->due_date !== null
            && $document->due_date->startOfDay()->isBefore(CarbonImmutable::today());

        return [
            'outstanding_minor' => $outstanding,
            'label' => $outstanding <= 0 ? 'Sem saldo' : ($overdue ? 'Em atraso' : 'Por receber'),
            'tone' => $overdue ? 'danger' : 'neutral',
        ];
    }
}
