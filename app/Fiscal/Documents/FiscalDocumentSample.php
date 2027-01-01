<?php

namespace App\Fiscal\Documents;

use App\Fiscal\SupportedTaxTreatment;
use App\FiscalDocumentType;
use App\Models\LegalEntity;
use InvalidArgumentException;

/** Unnumbered print examples. No fiscal record, authorisation, signing key or remote request. */
final readonly class FiscalDocumentSample
{
    public function __construct(private PdfSheet $sheet, private AgtQrCode $qr) {}

    public function render(LegalEntity $company, FiscalDocumentType $type, bool $logoOverlay = false): string
    {
        $office = $company->establishments()->where('is_head_office', true)->first();
        $issuer = BusinessDocumentIssuer::of($company, $office);
        $treatment = $company->tax_regime ? SupportedTaxTreatment::forCompany($company) : null;
        $rate = $treatment?->percentage() ?? '0';
        $layout = config()->string('fiscal.print.issue_layout');
        $items = match ($type) {
            FiscalDocumentType::Invoice, FiscalDocumentType::Receipt => [
                ['S01', 'Configuração de software', 1, 1500000],
                ['S02', 'Apoio técnico', 2, 250000],
            ],
            FiscalDocumentType::InvoiceReceipt => [['S03', 'Manutenção de equipamento', 1, 1250000]],
            FiscalDocumentType::GenericInvoice => [['S04', 'Serviço de impressão', 5, 40000]],
            FiscalDocumentType::SalesTicket => [['A01', 'Cabo de rede', 2, 125000], ['A02', 'Adaptador USB', 1, 450000]],
            FiscalDocumentType::CreditNote => [['S02', 'Apoio técnico', 1, 250000]],
            FiscalDocumentType::DebitNote => [['S01', 'Configuração de software', 1, 150000]],
            default => throw new InvalidArgumentException('Tipo de amostra inválido.'),
        };
        $note = match ($type) {
            FiscalDocumentType::CreditNote => 'Acerto da FT de exemplo por redução de uma unidade de apoio técnico.',
            FiscalDocumentType::DebitNote => 'Acerto da FT de exemplo por diferença no preço da configuração.',
            default => null,
        };
        $date = now('Africa/Luanda')->startOfDay();
        $lines = [];
        $net = $tax = 0;
        foreach ($items as [$code, $name, $quantity, $unit]) {
            $value = $quantity * $unit;
            $vat = intdiv($value * (int) $rate, 100);
            $net += $value;
            $tax += $vat;
            $lines[] = [
                'operation_type' => $type === FiscalDocumentType::SalesTicket ? 'TB' : 'SG', 'product_description' => $name, 'product_code' => $code,
                'quantity' => (string) $quantity, 'unit_of_measure' => 'UN', 'unit_price_minor' => $unit, 'discount_rate' => '0',
                'tax_exemption_code' => $treatment?->exemptionCode(), 'tax_reason' => $treatment?->reason(),
                'operation_date' => $type->requiresLineOperationDate() ? $date->toDateString() : null, 'net_amount_minor' => $value, 'gross_amount_minor' => $value + $vat,
                'taxes_by_type' => ['IEC' => 0, 'IVA' => $vat, 'IS' => 0],
            ];
        }
        $gross = $net + $tax;
        $receipt = $type === FiscalDocumentType::Receipt;
        $label = $type->value.' · Amostra sem valor fiscal';
        $template = $receipt ? 'receipt' : 'invoice';
        $document = [
            'document_type' => $type->value,
            'document_type_label' => $type->label(),
            'document_no' => $label,
            'document_date' => $date->toDateString(),
            'issued_at' => null,
            'due_date' => $type === FiscalDocumentType::Invoice ? $date->copy()->addDays(15)->toDateString() : null,
            'references_document_no' => $type->isAdjustment() ? 'FT de exemplo' : null,
            'adjustment_reason' => $note,
            'payment_method_label' => match ($type) {
                FiscalDocumentType::InvoiceReceipt, FiscalDocumentType::Receipt => 'Transferência bancária',
                FiscalDocumentType::SalesTicket => 'Numerário',
                default => null,
            },
            'currency_code' => 'AOA',
            'is_foreign_currency' => false,
            'exchange_rate' => '1,00',
            'company' => [...$issuer, 'establishment' => $office?->name, 'vat_notice' => $treatment?->reason()],
            'customer' => ['name' => in_array($type, [FiscalDocumentType::SalesTicket, FiscalDocumentType::GenericInvoice], true) ? 'Consumidor final' : 'Cliente de exemplo', 'tax_identification_number' => '—', 'country_code' => 'AO', 'address_line' => 'Luanda'],
            'lines' => $receipt ? [] : $lines,
            'withholdings' => [],
            'withholding_total_minor' => 0,
            'discount_total_minor' => 0,
            'notes' => null,
            'tax_summary' => [['type' => 'IVA', 'rate' => $rate, 'exemption_code' => $treatment?->exemptionCode(), 'base_minor' => $net, 'tax_minor' => $tax]],
            'totals' => ['net_minor' => $net, 'tax_minor' => $tax, 'gross_minor' => $gross, 'settled_minor' => $type->isPaidOnIssue() ? $gross : 0],
            'support_email' => null,
            'footer_text' => 'Sem valor fiscal · Sem assinatura ou comunicação à AGT · facturac.ao',
        ];
        $settlements = $receipt ? [[
            'document_no' => 'FT de exemplo', 'document_type_label' => 'Factura', 'net_minor' => $net,
            'taxes_by_type' => ['IEC' => 0, 'IVA' => $tax, 'IS' => 0], 'discount_minor' => 0, 'total_minor' => $gross,
        ]] : [];
        $document['authenticity'] = $logoOverlay
            ? ['qr_data_uri' => null]
            : $this->demonstration($type, json_encode(['preview' => true, $document, $settlements], JSON_THROW_ON_ERROR));

        /** @var view-string $view */
        $view = "documents.pdf.{$layout}.{$template}";

        return $this->sheet->render($view, [
            'logo' => $logoOverlay ? null : $this->sheet->logo($company),
            'preview' => $logoOverlay,
            'document' => $document,
            'settlements' => $settlements,
        ], [
            'author' => 'facturac.ao',
            'title' => $type->label().' · Amostra sem valor fiscal',
            'subject' => 'Pré-visualização sem assinatura ou validade fiscal',
            'engine' => config()->array("fiscal.print.layouts.{$layout}"),
            'watermark' => 'SEM VALOR FISCAL',
        ]);
    }

    /** @return array{signature_reference: string, full_digest: string, software_product_id: string, qr_data_uri: string} */
    private function demonstration(FiscalDocumentType $type, string $sample): array
    {
        $hash = hash('sha256', $sample);
        $reference = 'FE-DEMO-'.implode('-', str_split(strtoupper(substr($hash, 0, 12)), 4));
        $payload = "Facturac | Amostra {$type->value} | Sem valor fiscal | Sem assinatura ou registo na AGT | Ref. {$reference}";

        return [
            'signature_reference' => $reference,
            'full_digest' => $hash,
            'software_product_id' => 'Referência e QR de demonstração',
            'qr_data_uri' => $this->qr->pngDataUri($payload, $this->qr->printVersion($payload)),
        ];
    }
}
