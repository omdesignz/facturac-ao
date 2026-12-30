<?php

namespace App\Fiscal\Agents;

use App\AgentAbility;
use App\AgtEnvironment;
use App\Analytics\ReceivablesQuery;
use App\Analytics\SupplyHistory;
use App\FiscalDocumentType;
use App\Models\FiscalDocument;
use App\Models\LegalEntity;
use App\Models\Quote;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class AgentReader
{
    public function __construct(private ReceivablesQuery $receivables, private SupplyHistory $history) {}

    /**
     * Select only fields that may leave Facturac. No loaded models, individual
     * contacts, signing data, private files, free-form notes or AGT envelopes.
     *
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public function read(AgentAccess $access, AgentAbility $ability, array $input): array
    {
        abort_unless($access->allows($ability), 403);
        $company = $access->company;
        $workspace = $company->workspace_id;
        $month = $input['month'] ?? now('Africa/Luanda')->format('Y-m');
        $start = CarbonImmutable::parse($month.'-01', 'Africa/Luanda');
        $dates = [$start->toDateString(), $start->endOfMonth()->toDateString()];
        $page = $input['page'] ?? 1;
        $name = trim($input['search'] ?? '');
        if (isset($input['search']) && (mb_strlen($name) < 2 || ! preg_match('/[\p{L}\p{N}]/u', $name) || strpbrk($name, '_%\\') !== false)) {
            throw ValidationException::withMessages(['search' => 'Use uma parte do nome.']);
        }
        $pattern = '%'.$name.'%';
        $documents = ReceivablesQuery::issued(FiscalDocument::query()->where('workspace_id', $workspace)
            ->where('legal_entity_id', $company->id)->where('environment', AgtEnvironment::Production->value))
            ->whereBetween('document_date', $dates);

        return match ($ability) {
            AgentAbility::Company => [
                'name' => $company->legal_name, 'nif' => $company->tax_identification_number, 'currency' => $company->currency_code,
                'establishments' => $company->establishments()->where('workspace_id', $workspace)->where('is_active', true)
                    ->orderByDesc('is_head_office')->orderBy('id')->limit(50)->toBase()->get(['code', 'name'])->all(),
            ],
            AgentAbility::Sales => $this->sales($documents->toBase(), $month),
            AgentAbility::Customers => $this->page($company->customers()->where('workspace_id', $workspace)->where('is_active', true)
                ->toBase()->whereSearchLike('name', $pattern)->orderBy('name')->orderBy('id')->select(['public_id as id', 'name']), $page),
            AgentAbility::Catalogue => $this->page($company->catalogueItems()->where('workspace_id', $workspace)->where('is_active', true)
                ->toBase()->where(fn (Builder $items) => $items->whereSearchLike('name', $pattern)->orWhereSearchLike('code', $pattern))
                ->orderBy('name')->orderBy('id')->select(['public_id as id', 'code', 'name', 'type', 'unit_of_measure as unit',
                    'unit_price_minor', 'currency_code as currency']), $page),
            AgentAbility::Suppliers => $this->page($company->suppliers()->where('workspace_id', $workspace)->toBase()->whereSearchLike('name', $pattern)
                ->orderBy('name')->orderBy('id')->select(['public_id as id', 'name']), $page),
            AgentAbility::Expenses => ['month' => $month, ...$this->page($company->expenses()->where('expenses.workspace_id', $workspace)
                ->join('suppliers as s', 's.id', '=', 'expenses.supplier_id')->where('s.workspace_id', $workspace)->where('s.legal_entity_id', $company->id)
                ->whereBetween('expenses.document_date', $dates)->orderByDesc('expenses.document_date')->orderByDesc('expenses.id')
                ->select(['s.name as supplier', 'document_no', 'document_date', 'category', 'currency_code as currency', 'gross_total_minor', 'paid_minor', 'due_on'])
                ->selectRaw('case when due_on is null and paid_minor = 0 then null else gross_total_minor - paid_minor end as outstanding_minor')->toBase(), $page)],
            AgentAbility::Documents => ['month' => $month, ...$this->page($documents->orderByDesc('document_date')->orderByDesc('id')
                ->select(['document_no', 'document_type', 'document_date', 'status', 'currency_code as currency', 'gross_total_minor'])->toBase(), $page)],
            AgentAbility::Quotes => ['month' => $month, ...$this->page(Quote::query()->where('workspace_id', $workspace)->where('legal_entity_id', $company->id)
                ->whereBetween('issue_date', $dates)->orderByDesc('issue_date')->orderByDesc('id')
                ->select(['reference', 'status', 'issue_date', 'valid_until', 'currency_code as currency', 'gross_total_minor'])->toBase(), $page)],
            AgentAbility::Stock => $this->page($this->history->levels($company)->whereColumn('b.quantity_units', '<=', 'c.reorder_level_units')
                ->select(['c.name', 'c.unit_of_measure as unit', 'p.name as establishment', 'b.quantity_units', 'b.quantity_scale', 'c.reorder_level_units'])
                ->orderBy('c.name')->orderBy('b.id'), $page),
            AgentAbility::Prices => $this->prices($company, $pattern, $page),
            AgentAbility::Receivables => $this->page(DB::query()->fromSub($this->receivables->agingBalances($company), 'a')
                ->join('fiscal_documents as f', 'f.id', '=', 'a.id')->where('f.workspace_id', $workspace)->where('f.legal_entity_id', $company->id)
                ->where('f.environment', AgtEnvironment::Production->value)->where('a.outstanding_minor', '>', 0)
                ->select(['f.document_no', 'f.document_date', 'a.customer_name', 'a.due_date', 'a.outstanding_minor', 'f.currency_code as currency'])
                ->orderBy('a.due_date')->orderBy('f.id'), $page),
            default => throw new LogicException('A read tool is required.'),
        };
    }

    /** @return array<string,mixed> */
    private function sales(Builder $documents, string $month): array
    {
        $totals = $documents->whereIn('document_type', [...ReceivablesQuery::billableTypes(), FiscalDocumentType::CreditNote->value])
            ->select(['currency_code as currency', 'document_type'])->selectRaw('count(*) as documents, sum(gross_total_minor) as gross_minor')
            ->groupBy('currency_code', 'document_type')->orderBy('currency_code')->orderBy('document_type')->get();
        $result = [];
        foreach ($totals->groupBy('currency') as $currency => $parts) {
            $billed = BigInteger::zero();
            $credits = BigInteger::zero();
            foreach ($parts as $part) {
                $part->gross_minor = (string) $part->gross_minor;
                if ($part->document_type === FiscalDocumentType::CreditNote->value) {
                    $credits = $credits->plus($part->gross_minor);
                } else {
                    $billed = $billed->plus($part->gross_minor);
                }
            }
            $result[] = ['currency' => $currency, 'billed_minor' => (string) $billed, 'credits_minor' => (string) $credits,
                'after_credits_minor' => (string) $billed->minus($credits), 'by_type' => $parts->values()->all()];
        }

        return ['month' => $month, 'environment' => 'production', 'totals' => $result];
    }

    /** @return array<string,mixed> */
    private function prices(LegalEntity $company, string $pattern, int $page): array
    {
        $query = $this->history->purchases($company)->join('supply_items as i', 'i.id', '=', 'l.supply_item_id')
            ->where('i.workspace_id', $company->workspace_id)->where('i.legal_entity_id', $company->id)
            ->whereSearchLike('i.name', $pattern)->orderBy('i.name')->orderBy('i.id')
            ->orderByDesc('e.document_date')->orderByDesc('e.id')->orderBy('l.position')
            ->select(['i.name', 'i.type', 'i.unit', 's.name as supplier', 'e.document_date', 'e.currency_code as currency',
                'l.net_minor', 'l.base_milli', 'l.pack_milli']);
        $result = $this->page($query, $page);
        foreach ($result['items'] as $item) {
            $item->unit_net_minor = (string) BigInteger::of($item->net_minor)->multipliedBy(1000)
                ->dividedBy($item->base_milli, RoundingMode::HalfUp);
        }

        return $result;
    }

    /** @return array{page:int,more:bool,items:list<\stdClass>} */
    private function page(Builder $query, int $page): array
    {
        $rows = $query->offset(($page - 1) * 20)->limit(21)->get();

        $items = array_values($rows->take(20)->all());
        // SQL aggregates can exceed the exact integer range of JSON consumers.
        foreach ($items as $item) {
            foreach (get_object_vars($item) as $column => $value) {
                if ($value !== null && str_ends_with($column, '_minor')) {
                    $item->{$column} = (string) $value;
                }
            }
        }

        return ['page' => $page, 'more' => $rows->count() > 20, 'items' => $items];
    }
}
