<?php

namespace App\Billing;

use App\Models\DocumentPack;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use stdClass;

final readonly class DocumentPackSales extends BillingSales
{
    /**
     * @param  iterable<DocumentPack>  $packs
     * @param  array<int, array{sales_count: int, revenue_minor: int, ...}>  $current
     * @return array{from: ?string, to: ?string, total: SalesComparison, packs: array<string, SalesComparison>}|null
     */
    public function comparison(iterable $packs, array $current): ?array
    {
        $period = $this->previousPeriod();
        if ($period === null) {
            return null;
        }

        $previous = $period->totals($packs);
        $comparisons = [];
        foreach ($packs as $pack) {
            $comparisons[$pack->public_id] = SalesComparison::totals([$current[$pack->id]], [$previous[$pack->id]]);
        }

        return [
            ...$period->filters(),
            'total' => SalesComparison::totals($current, $previous),
            'packs' => $comparisons,
        ];
    }

    /**
     * @param  iterable<DocumentPack>  $packs
     * @return array<int, array{sales_count: int, companies_count: int, documents_count: int, revenue_minor: int}>
     */
    public function totals(iterable $packs): array
    {
        $totals = [];
        foreach ($packs as $pack) {
            $totals[$pack->id] = [
                'sales_count' => 0, 'companies_count' => 0, 'documents_count' => 0, 'revenue_minor' => 0,
            ];
        }

        $rows = $this->aggregates()->whereIn('document_pack_id', array_keys($totals))
            ->addSelect('document_pack_id')->selectRaw('COUNT(DISTINCT workspace_id) AS companies_count')
            ->groupBy('document_pack_id')->get();

        foreach ($rows as $row) {
            $totals[$row->document_pack_id] = [
                ...$this->figures($row),
                'companies_count' => (int) $row->companies_count,
            ];
        }

        return $totals;
    }

    /**
     * @param  list<int>  $packIds
     * @return array{granularity: string, points: list<array{from: string, to: string, sales_count: int, revenue_minor: int}>}|null
     */
    public function trend(array $packIds): ?array
    {
        $charges = $this->packCharges()->whereIn('document_pack_id', $packIds);

        return $this->buildTrend($charges);
    }

    /**
     * @return array{current_page: int, last_page: int, search: string, total: int, data: list<array{public_id: string, name: string, sales_count: int, documents_count: int, revenue_minor: int, last_paid_at: string}>}
     */
    public function companies(DocumentPack $pack, int $companyCount, string $search = ''): array
    {
        $buyersQuery = $this->aggregates()->where('document_pack_id', $pack->id)
            ->join('workspaces', 'workspaces.id', '=', 'subscription_charges.workspace_id')
            ->addSelect('workspaces.public_id', 'workspaces.name')
            ->selectRaw('MAX(subscription_charges.paid_at) AS last_paid_at')
            ->groupBy('workspaces.id', 'workspaces.public_id', 'workspaces.name')
            ->orderByDesc('last_paid_at')->orderBy('workspaces.id');
        $page = $this->matchBuyer($buyersQuery, $search)
            ->paginate(perPage: 20, total: $search === '' ? $companyCount : null);

        $companies = [];
        foreach ($page as $row) {
            $companies[] = [
                'public_id' => $row->public_id,
                'name' => $row->name,
                ...$this->figures($row),
                'last_paid_at' => CarbonImmutable::parse($row->last_paid_at, 'Africa/Luanda')->toIso8601String(),
            ];
        }

        return ['search' => $search, 'total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'data' => $companies];
    }

    /** @return array{sales_count: int, documents_count: int, revenue_minor: int} */
    private function figures(stdClass $row): array
    {
        return [
            'sales_count' => (int) $row->sales_count,
            'documents_count' => (int) $row->documents_count,
            'revenue_minor' => (int) $row->revenue_minor,
        ];
    }

    /**
     * @param  array<int, int>  $packIds
     * @return Collection<int, stdClass>
     */
    public function purchasesForExport(array $packIds, int $maximum): Collection
    {
        $purchases = $this->packCharges()->whereIn('document_pack_id', $packIds)
            ->join('workspaces', 'workspaces.id', '=', 'subscription_charges.workspace_id')
            ->select(['document_pack_id', 'subscription_charges.paid_at', 'extra_documents', 'amount_minor',
                'workspaces.public_id as company_id', 'workspaces.name as company_name'])
            ->orderByDesc('subscription_charges.paid_at')->orderBy('workspaces.id')->orderByDesc('subscription_charges.id')
            ->limit($maximum + 1)->get();

        if ($purchases->count() > $maximum) {
            $limit = number_format($maximum, 0, ',', ' ');
            throw ValidationException::withMessages([
                'export' => "A selecção excede {$limit} vendas. Escolha um período menor ou exporte um pacote de cada vez.",
            ]);
        }

        return $purchases;
    }

    private function aggregates(): Query
    {
        return $this->packCharges()
            ->selectRaw('COUNT(*) AS sales_count, SUM(extra_documents) AS documents_count, SUM(amount_minor) AS revenue_minor');
    }

    private function packCharges(): Query
    {
        return $this->confirmedCharges()->whereNotNull('extra_documents');
    }
}
