<?php

namespace App\Actions;

use App\ExpenseCategory;
use App\Fiscal\Agt\InboxDocument;
use App\Fiscal\Agt\Signing\DeviceChallenge;
use App\Fiscal\Agt\TaxpayerLookup;
use App\FiscalDocumentType;
use App\Models\Expense;
use App\Models\LegalEntity;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use JsonException;

final class ImportReceivedInvoices
{
    public function __construct(private readonly PurchaseSuggestions $suggestions, private readonly ManageExpenseItems $items) {}

    /** Only approved AGT results enter here. A lookup never creates purchase records.
     *
     * @param  array<string,mixed>  $inbox
     * @return array<string,mixed>
     */
    public function prepare(LegalEntity $company, User $actor, array $inbox): array
    {
        $rows = $inbox['lists']['RECEBIDAS']['rows'] ?? [];
        if ($rows === []) {
            return $inbox;
        }

        $keys = array_map(fn (array $row): string => $this->key($row), $rows);
        $nifs = array_map(fn (array $row): string => strtoupper($row['supplier']), $rows);
        $identities = array_map(fn (string $nif, string $key): string => $nif.'|'.$key, $nifs, $keys);
        $counts = array_count_values($identities);
        $suppliers = $this->suppliers($company)->whereIn('tax_identification_number', $nifs)
            ->with(['expenses' => fn ($query) => $query->select([
                'supplier_id', 'document_key', 'public_id', 'document_date', 'currency_code', 'gross_total_minor', 'tax_payable_minor', 'net_total_minor',
            ])->selectRaw('case when item_suggestions is null then 0 else 1 end as has_suggestions')->whereIn('document_key', $keys)])
            ->get()->keyBy('tax_identification_number');

        foreach ($rows as $i => $row) {
            $supplier = $suppliers->get($nifs[$i]);
            $row['supplier'] = $nifs[$i];
            if ($keys[$i] !== '') {
                $row['expenseKey'] = $keys[$i];
            }
            $row['expense'] = $this->preview($company, $actor, $row, $supplier, $counts[$nifs[$i].'|'.$keys[$i]] > 1);
            if (in_array($row['expense']['state'], ['ready', 'imported'], true)
                && ! ($row['expense']['linesSaved'] ?? false)
                && ($hints = $this->suggestions->issue($company, $actor, $row)) !== null) {
                $row['itemSuggestions'] = $hints;
            }
            if (! isset($row['supplierName']) && $supplier?->name !== null) {
                $row['expense']['supplierLabel'] = $supplier->name;
            }
            $inbox['lists']['RECEBIDAS']['rows'][$i] = $row;
        }

        return $inbox;
    }

    /** @return HasMany<Supplier, LegalEntity> */
    private function suppliers(LegalEntity $company): HasMany
    {
        return $company->suppliers()->where('workspace_id', $company->workspace_id)
            ->addSelect(['recent_category' => Expense::query()->select('category')
                ->whereColumn('supplier_id', 'suppliers.id')
                ->where('workspace_id', $company->workspace_id)->where('legal_entity_id', $company->id)
                ->where('category', '!=', ExpenseCategory::Uncategorised->value)
                ->orderByDesc('document_date')->orderByDesc('id')->limit(1)]);
    }

    /**
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    private function preview(LegalEntity $company, User $actor, array $row, ?Supplier $supplier, bool $duplicate): array
    {
        $reason = $duplicate ? 'A AGT devolveu o mesmo documento mais de uma vez.' : $this->blocked($company, $row);
        $existing = $supplier?->expenses->firstWhere('document_key', $this->key($row));
        if ($reason !== null) {
            return $existing instanceof Expense
                ? ['state' => 'conflict', 'id' => $existing->public_id, 'reason' => $reason.' Reveja o registo existente.']
                : ['state' => 'unavailable', 'reason' => $reason];
        }

        if ($existing instanceof Expense) {
            return $this->matches($existing, $row)
                ? ['state' => 'imported', 'id' => $existing->public_id, ...($existing->getAttribute('has_suggestions') ? ['linesSaved' => true] : [])]
                : ['state' => 'conflict', 'id' => $existing->public_id, 'reason' => 'Este número já existe com outra data ou valores. Reveja a despesa.'];
        }

        $expires = now()->addMinutes(20)->timestamp;
        $token = Crypt::encryptString(json_encode([
            'scope' => $this->scope($company, $actor),
            'until' => $expires,
            'canCapture' => empty($row['lines']) && $row['net'] > 0,
            'row' => Arr::only($row, ['supplier', 'supplierName', 'number', 'date', 'type', 'currency', 'gross', 'tax', 'net', 'status', 'acceptance', 'summary']),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return [
            'state' => 'ready', 'token' => $token, 'expiresAt' => $expires,
            'newSupplier' => $supplier === null, 'supplierLabel' => $supplier?->name,
            'recentCategory' => $supplier?->getAttribute('recent_category'),
        ];
    }

    /** @param array<string,mixed> $row */
    private function blocked(LegalEntity $company, array $row): ?string
    {
        if (! preg_match(TaxpayerLookup::FORMAT, $row['supplier'])
            || in_array($row['supplier'], ['0000000000', '9999999999', strtoupper((string) $company->tax_identification_number)], true)) {
            return 'Falta um NIF de fornecedor válido.';
        }
        if (! in_array(FiscalDocumentType::tryFrom($row['type']), [
            FiscalDocumentType::Invoice, FiscalDocumentType::InvoiceReceipt,
            FiscalDocumentType::GenericInvoice, FiscalDocumentType::GlobalInvoice, FiscalDocumentType::SalesTicket,
        ], true)) {
            return 'Só são importados documentos FT, FR, GF, FG e TV. Notas e recibos separados não criam despesas.';
        }
        if (($row['acceptance'] ?? null) === 'R') {
            return 'Esta factura foi rejeitada.';
        }
        if (($row['summary'] ?? true) || ! isset($row['gross'], $row['net'], $row['tax']) || $this->key($row) === '') {
            return 'A AGT não devolveu todos os dados necessários.';
        }
        if (($row['status'] ?? null) !== 'N' || ! empty($row['corrects'])) {
            return 'Só pode importar documentos em estado normal.';
        }
        if (! is_int($row['gross']) || ! is_int($row['net']) || ! is_int($row['tax']) || $row['net'] < 0 || $row['tax'] < 0
            || $row['gross'] <= 0 || $row['gross'] !== $row['net'] + $row['tax']) {
            return 'Os totais da factura precisam de revisão.';
        }

        return null;
    }

    /** The AGT can return the same number with or without a leading type.
     *
     * @param  array<string,mixed>  $row
     */
    private function key(array $row): string
    {
        return InboxDocument::key($row['number'], $row['type']);
    }

    /** @return array<string,mixed> */
    private function scope(LegalEntity $company, User $actor): array
    {
        return [
            'purpose' => 'received-expense-v1', 'workspace' => $company->workspace_id,
            'company' => $company->public_id, 'nif' => $company->tax_identification_number,
            'actor' => $actor->id, 'session' => hash('sha256', session()->getId()),
        ];
    }

    /** @return array<string,mixed> */
    private function open(LegalEntity $company, User $actor, #[\SensitiveParameter] string $token): array
    {
        try {
            $data = json_decode(Crypt::decryptString($token), true, 6, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            $data = null;
        }
        if (($data['scope'] ?? null) !== $this->scope($company, $actor) || ($data['until'] ?? 0) <= now()->timestamp
            || ! is_array($data['row'] ?? null) || $this->blocked($company, $data['row']) !== null) {
            throw ValidationException::withMessages(['items' => 'A consulta expirou ou deixou de ser válida. Volte a consultar a Caixa AGT.']);
        }

        return [...$data['row'], 'canCapture' => ($data['canCapture'] ?? false) === true];
    }

    /** @param array<string,mixed> $row */
    private function matches(Expense $expense, array $row): bool
    {
        return $expense->document_date->toDateString() === $row['date'] && $expense->currency_code === $row['currency']
            && $expense->gross_total_minor === $row['gross'] && $expense->net_total_minor === $row['net'] && $expense->tax_payable_minor === $row['tax'];
    }

    /**
     * @param  list<array{token:string,category:string,lines?:string,capture?:array<string,mixed>}>  $items
     * @return list<array{id:string,created:bool,supplier:array{id:string,name:?string,created:bool,recentCategory:?string}}>
     */
    public function execute(LegalEntity $company, User $actor, #[\SensitiveParameter] array $items): array
    {
        return DB::transaction(function () use ($company, $actor, $items): array {
            $locked = LegalEntity::query()->where('workspace_id', $actor->current_workspace_id)->lockForUpdate()->findOrFail($company->id);
            DeviceChallenge::authorizeAccount($actor, $locked);
            $results = [];
            foreach ($items as $item) {
                $row = $this->open($locked, $actor, $item['token']);
                $supplier = $locked->suppliers()->firstOrCreate(
                    ['workspace_id' => $locked->workspace_id, 'tax_identification_number' => $row['supplier']],
                    ['name' => $row['supplierName'] ?? null],
                );
                if ($supplier->name === null && isset($row['supplierName'])) {
                    $supplier->update(['name' => $row['supplierName']]);
                }
                $expense = $supplier->expenses()->firstOrCreate(
                    ['document_key' => $this->key($row)],
                    [
                        'workspace_id' => $locked->workspace_id, 'legal_entity_id' => $locked->id,
                        'imported_by' => $actor->id, 'document_no' => $row['number'], 'document_type' => $row['type'],
                        'document_date' => $row['date'], 'currency_code' => $row['currency'],
                        'net_total_minor' => $row['net'], 'tax_payable_minor' => $row['tax'], 'gross_total_minor' => $row['gross'],
                        'category' => ExpenseCategory::from($item['category']),
                    ],
                );
                if (! $this->matches($expense, $row)) {
                    throw ValidationException::withMessages(['items' => 'Uma despesa com a mesma referência tem dados diferentes. Nada foi alterado. Consulte novamente a Caixa AGT.']);
                }
                if (isset($item['capture'])) {
                    if (! $row['canCapture'] || isset($item['lines'])) {
                        throw ValidationException::withMessages(['capture' => 'Este documento não admite linhas lidas de um ficheiro.']);
                    }
                    $this->items->recordReviewed($locked, $actor, $expense, $item['capture']);
                }
                if (isset($item['lines'])) {
                    $this->suggestions->attach($locked, $actor, $expense->public_id, $item['lines']);
                }
                if ($expense->wasRecentlyCreated) {
                    activity()->performedOn($expense)->causedBy($actor)->event('expense.imported')
                        ->withProperties(['workspace_id' => $locked->workspace_id])->log('Despesa importada da Caixa AGT');
                }
                $results[] = ['id' => $expense->public_id, 'created' => $expense->wasRecentlyCreated,
                    'supplier' => $supplier->id, 'registered' => $supplier->wasRecentlyCreated];
            }

            $suppliers = $this->suppliers($locked)->whereKey(array_column($results, 'supplier'))->get();
            $receipt = [];
            foreach ($results as $result) {
                $saved = $suppliers->findOrFail($result['supplier']);
                $receipt[] = [
                    'id' => $result['id'],
                    'created' => $result['created'],
                    'supplier' => [
                        'id' => $saved->public_id, 'name' => $saved->name,
                        'created' => $result['registered'], 'recentCategory' => $saved->getAttribute('recent_category'),
                    ],
                ];
            }

            return $receipt;
        }, attempts: 3);
    }
}
