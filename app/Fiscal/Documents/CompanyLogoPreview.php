<?php

namespace App\Fiscal\Documents;

use App\Fiscal\SupportedTaxTreatment;
use App\Models\LegalEntity;

/**
 * An unnumbered stationery sample. No series, customer, signing service,
 * stored logo, print record or verification link is used. The white logo
 * area is filled locally by the browser.
 */
final readonly class CompanyLogoPreview
{
    public function __construct(private PdfSheet $sheet) {}

    public function render(LegalEntity $company, string $kind): string
    {
        $receipt = $kind === 'recibo';
        $issuer = BusinessDocumentIssuer::of($company);
        $treatment = $company->tax_regime ? SupportedTaxTreatment::forCompany($company) : null;
        $rate = $treatment?->percentage() ?? '0';
        $items = [
            ['code' => 'A01', 'name' => 'Serviço de demonstração', 'net' => 1500000],
            ['code' => 'A02', 'name' => 'Apoio técnico', 'net' => 500000],
        ];
        $net = array_sum(array_column($items, 'net'));
        $tax = intdiv($net * (int) $rate, 100);
        $gross = $net + $tax;
        $title = $receipt ? 'Recibo' : 'Factura';
        $label = 'Amostra · Sem valor fiscal';
        $layout = config()->string('fiscal.print.issue_layout');
        $template = $receipt ? 'receipt' : 'invoice';

        return $this->sheet->render("documents.pdf.{$layout}.{$template}", [
            'logo' => null,
            'preview' => true,
            'document' => [
                'document_type' => $receipt ? 'RG' : 'FT',
                'document_type_label' => $title,
                'document_no' => $label,
                'document_date' => now('Africa/Luanda')->toDateString(),
                'issued_at' => null,
                'due_date' => null,
                'references_document_no' => null,
                'adjustment_reason' => null,
                'payment_method_label' => null,
                'currency_code' => 'AOA',
                'is_foreign_currency' => false,
                'exchange_rate' => '1,00',
                'company' => [...$issuer, 'establishment' => null, 'vat_notice' => $treatment?->reason()],
                'customer' => ['name' => 'Cliente de exemplo', 'tax_identification_number' => '—', 'country_code' => 'AO', 'address_line' => 'Luanda'],
                'lines' => array_map(function (array $item) use ($rate, $treatment): array {
                    $vat = intdiv($item['net'] * (int) $rate, 100);

                    return [
                        'operation_type' => 'SG', 'product_description' => $item['name'], 'product_code' => $item['code'],
                        'quantity' => '1', 'unit_of_measure' => 'UN', 'unit_price_minor' => $item['net'], 'discount_rate' => '0',
                        'tax_exemption_code' => $treatment?->exemptionCode(), 'tax_reason' => $treatment?->reason(),
                        'operation_date' => null, 'net_amount_minor' => $item['net'], 'gross_amount_minor' => $item['net'] + $vat,
                        'taxes_by_type' => ['IEC' => 0, 'IVA' => $vat, 'IS' => 0],
                    ];
                }, $items),
                'withholdings' => [],
                'withholding_total_minor' => 0,
                'discount_total_minor' => 0,
                'notes' => null,
                'tax_summary' => [['type' => 'IVA', 'rate' => $rate, 'exemption_code' => $treatment?->exemptionCode(), 'base_minor' => $net, 'tax_minor' => $tax]],
                'totals' => ['net_minor' => $net, 'tax_minor' => $tax, 'gross_minor' => $gross, 'settled_minor' => 0],
                'authenticity' => ['qr_data_uri' => null],
                'footer_text' => 'Amostra de impressão · Não é um documento fiscal · facturac.ao',
            ],
            'settlements' => [[
                'document_no' => 'Exemplo', 'document_type_label' => 'Factura', 'net_minor' => $net,
                'taxes_by_type' => ['IEC' => 0, 'IVA' => $tax, 'IS' => 0], 'discount_minor' => 0, 'total_minor' => $gross,
            ]],
        ], [
            'author' => 'facturac.ao',
            'title' => $label,
            'subject' => $title,
            'engine' => config()->array("fiscal.print.layouts.{$layout}"),
            'watermark' => 'SEM VALOR FISCAL',
        ]);
    }
}
