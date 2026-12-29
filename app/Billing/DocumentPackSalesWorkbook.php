<?php

namespace App\Billing;

use App\Models\DocumentPack;
use Carbon\CarbonImmutable;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

final class DocumentPackSalesWorkbook extends BillingSalesWorkbook
{
    private const int MAX_SALES = 20_000;

    public function __construct()
    {
        parent::__construct(
            'Documentos extra',
            'Os totais usam as quantidades e os valores pagos em cada compra, mesmo que o pacote tenha mudado.',
            'Pacotes',
        );
    }

    /** @param  array<int, DocumentPack>  $packs */
    public function build(DocumentPackSales $sales, array $packs): Spreadsheet
    {
        $byId = [];
        foreach ($packs as $pack) {
            $byId[$pack->id] = $pack;
        }
        $selection = $sales->purchasesForExport(array_keys($byId), self::MAX_SALES);
        $previousPeriod = $sales->previousPeriod();
        $previous = $previousPeriod?->totals($packs);
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit !== -1 && $limit < 512 * 1024 * 1024) {
            ini_set('memory_limit', '512M');
        }

        $book = new Spreadsheet;
        $book->getProperties()->setCreator('facturac.ao')->setTitle('Vendas de documentos extra');
        $summary = $book->getActiveSheet()->setTitle('Resumo');
        $buyers = $book->createSheet()->setTitle('Empresas');
        $purchases = $book->createSheet()->setTitle('Vendas');
        $period = $this->period($sales->from, $sales->to);
        $summaryPeriod = $previousPeriod ? $period.' · Período anterior · '.$this->period($previousPeriod->from, $previousPeriod->to) : $period;
        $this->heading($summary, $summaryPeriod, [
            'Pacote actual' => 24, 'Estado' => 15, 'Preço actual (Kz)' => 22, 'Vendas' => 13, 'Empresas' => 15,
            'Documentos vendidos' => 25, 'Receita bruta (Kz)' => 24, 'ID do pacote' => 32,
            ...($previousPeriod ? [
                'Vendas anteriores' => 22, 'Variação das vendas' => 24,
                'Receita anterior (Kz)' => 26, 'Variação da receita' => 24,
            ] : []),
        ]);
        $this->heading($buyers, $period, [
            'Empresa' => 40, 'Pacote actual' => 24, 'Última compra' => 25, 'Compras' => 15,
            'Documentos' => 18, 'Total pago (Kz)' => 22, 'ID da empresa' => 32, 'ID do pacote' => 32,
        ]);
        $this->heading($purchases, $period, [
            'Pagamento confirmado' => 28, 'Empresa' => 40, 'Documentos' => 18, 'Valor pago (Kz)' => 22,
            'ID da empresa' => 32, 'ID do pacote' => 32,
        ]);

        /** Derive all three sheets from the same purchases, newest first. */
        $companies = [];
        $purchaseRow = 6;
        foreach ($selection as $purchase) {
            $pack = $byId[$purchase->document_pack_id];
            $paidAt = Date::dateTimeToExcel(CarbonImmutable::parse($purchase->paid_at, 'Africa/Luanda'));
            $this->row($purchases, ++$purchaseRow, [
                $paidAt, $purchase->company_name, (int) $purchase->extra_documents, $purchase->amount_minor / 100,
                $purchase->company_id, $pack->public_id,
            ]);

            $companies[$pack->id][$purchase->company_id] ??= [
                'name' => $purchase->company_name, 'last' => $paidAt,
                'sales' => 0, 'documents' => 0, 'revenue_minor' => 0,
            ];
            $companies[$pack->id][$purchase->company_id]['sales']++;
            $companies[$pack->id][$purchase->company_id]['documents'] += $purchase->extra_documents;
            $companies[$pack->id][$purchase->company_id]['revenue_minor'] += $purchase->amount_minor;
        }

        unset($selection);
        $summaryRow = $buyerRow = 6;
        foreach ($packs as $pack) {
            $label = $pack->quantity.($pack->quantity === 1 ? ' documento' : ' documentos');
            $group = $companies[$pack->id] ?? [];
            $count = array_sum(array_column($group, 'sales'));
            $revenue = array_sum(array_column($group, 'revenue_minor'));
            $values = [
                $label, $pack->is_active ? 'Activo' : 'Inactivo', $pack->amount_minor / 100,
                $count, count($group), array_sum(array_column($group, 'documents')), $revenue / 100, $pack->public_id,
            ];
            if ($previous !== null) {
                $change = new SalesComparison($count, $revenue, $previous[$pack->id]['sales_count'], $previous[$pack->id]['revenue_minor']);
                array_push($values, ...$this->comparisonValues($change));
            }
            $this->row($summary, ++$summaryRow, $values);
            foreach ($group as $companyId => $buyer) {
                $this->row($buyers, ++$buyerRow, [
                    $buyer['name'], $label, $buyer['last'], $buyer['sales'], $buyer['documents'],
                    $buyer['revenue_minor'] / 100, $companyId, $pack->public_id,
                ]);
            }
        }

        $this->finish($summary, $summaryRow, [
            'C' => self::MONEY, 'G' => self::MONEY,
            ...($previousPeriod ? ['J' => self::PERCENT, 'K' => self::MONEY, 'L' => self::PERCENT] : []),
        ]);
        $this->finish($buyers, $buyerRow, ['C' => self::DATETIME, 'F' => self::MONEY]);
        $this->finish($purchases, $purchaseRow, ['A' => self::DATETIME, 'D' => self::MONEY]);
        $book->setActiveSheetIndex(0);

        return $book;
    }
}
