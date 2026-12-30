<!DOCTYPE html>
<html lang="pt-AO">
<head>
    <meta charset="utf-8">
    <title>{{ $document['document_no'] }}</title>
    @include('documents.pdf.v9._styles')
    <style>
        table.section-title td { padding-bottom: 4pt; font-size: 8pt; color: #475569; }
        .route-box { padding: 9pt; background-color: #f3f6f9; line-height: 1.5; }
        table.grid th, table.grid td { padding: 5pt 4pt; border-bottom: .45pt solid #d5dbe3; font-size: 8.5pt; text-align: left; }
        table.grid th { font-family: hankengroteskmedium; font-size: 8pt; color: #46546b; }
        table.items th { text-align: left; }
        table.items th.right { text-align: right; }
        table.totals tr.grand td { font-size: 13pt; }
    </style>
</head>
<body>

<htmlpageheader name="documentHeader">
    <table class="masthead">
        <tr>
            <td style="width: 46%; height: 18mm;">
                @include('documents.pdf.v9._logo', ['company' => $document['company']])
            </td>
            <td class="right" style="width: 54%;">
                <span class="doc-kind" style="font-size: 17pt;">{{ $document['document_type_label'] }}</span><br>
                <span class="doc-number">{{ $document['document_no'] }}</span>
            </td>
        </tr>
    </table>
    <div class="header-rule"></div>
</htmlpageheader>

<htmlpagefooter name="documentFooter">
    <table class="footer">
        <tr>
            <td>{{ $document['company']['legal_name'] }} · {{ $document['document_no'] }}</td>
            <td class="right nowrap">Página {PAGENO} de {nbpg}</td>
        </tr>
    </table>
</htmlpagefooter>

<table style="width: 100%; border-collapse: collapse; margin-top: 4pt;">
    <tr>
        <td style="width: 50%; vertical-align: top; padding-right: 8pt;">
            <table class="section-title"><tr><td>Emitente</td></tr></table>
            <table class="party-box" style="border-top: 0;">
                <tr>
                    <td>
                        <span class="bold">{{ $document['company']['legal_name'] }}</span><br>
                        NIF {{ $document['company']['tax_identification_number'] }}<br>
                        {{ $document['establishment']['name'] }} · {{ $document['establishment']['code'] }}<br>
                        {{ $document['company']['address'] }}, {{ $document['company']['city'] }} · {{ $document['company']['province'] }}
                    </td>
                </tr>
            </table>
        </td>
        <td style="width: 50%; vertical-align: top; padding-left: 8pt;">
            <table class="section-title"><tr><td>{{ $document['party_label'] }}</td></tr></table>
            <table class="party-box" style="border-top: 0;">
                <tr>
                    <td>
                        <span class="bold">{{ $document['recipient']['name'] }}</span><br>
                        NIF {{ $document['recipient']['tax_identification_number'] }}<br>
                        {{ $document['recipient']['address'] }}<br>
                        {{ $document['recipient']['city'] }}@if($document['recipient']['province']), {{ $document['recipient']['province'] }}@endif · {{ $document['recipient']['country_code'] }}
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>

<table style="width: 100%; border-collapse: collapse; margin-top: 8pt;">
    <tr>
        <td class="route-box" style="width: 50%; padding-right: 8pt;"><div class="bold">Origem / carga</div><div>{{ $document['origin']['address'] }}</div><div>{{ $document['origin']['city'] }}@if($document['origin']['province']), {{ $document['origin']['province'] }}@endif · {{ $document['origin']['country_code'] }}</div></td>
        <td class="route-box" style="width: 50%; padding-left: 8pt;"><div class="bold">Destino / descarga</div><div>{{ $document['destination']['address'] }}</div><div>{{ $document['destination']['city'] }}@if($document['destination']['province']), {{ $document['destination']['province'] }}@endif · {{ $document['destination']['country_code'] }}</div></td>
    </tr>
</table>

<table class="grid" style="margin-top: 8pt;">
    <tr>
        <th>Data</th><td>{{ \Illuminate\Support\Carbon::parse($document['movement_date'])->format('Y-m-d') }}</td>
        <th>Início</th><td>{{ \Illuminate\Support\Carbon::parse($document['movement_start_at'])->format('Y-m-d H:i') }}</td>
        <th>Fim previsto</th><td>{{ $document['movement_end_at'] ? \Illuminate\Support\Carbon::parse($document['movement_end_at'])->format('Y-m-d H:i') : '—' }}</td>
    </tr>
    <tr>
        <th>Transportador</th><td>{{ $document['transporter']['name'] ?? '—' }}</td>
        <th>NIF / matrícula</th><td>{{ $document['transporter']['tax_identification_number'] ?? '—' }} / {{ $document['transporter']['vehicle_registration'] ?? '—' }}</td>
        <th>Peso / volumes</th><td>{{ $document['gross_weight_kg'] ? $number($document['gross_weight_kg']).' kg' : '—' }} / {{ $document['package_count'] ?? '—' }}</td>
    </tr>
</table>

<table class="items" style="margin-top: 17pt;">
    <thead><tr><th style="width: 6%;">#</th><th style="width: 15%;">Código</th><th>Mercadoria</th><th class="right" style="width: 17%;">Quantidade</th><th class="right" style="width: 16%;">Preço unitário</th><th class="right" style="width: 16%;">Valor</th></tr></thead>
    <tbody>
        @foreach ($document['lines'] as $index => $line)
            <tr @class(['alt' => $index % 2 === 1])><td class="center"><a name="fiscal-row-{{ $index }}"></a>{{ $line['line_number'] }}</td><td>{{ $line['product_code'] }}</td><td>{{ $line['product_description'] }}@foreach ($line['order_references'] as $reference)<div class="muted" style="font-size: 7pt;">Origem: {{ $reference['document_no'] }} · {{ $reference['document_date'] }}</div>@endforeach</td><td class="right nowrap">{{ $number($line['quantity']) }} {{ $line['unit_of_measure'] }}</td><td class="right nowrap">{{ $number($line['unit_price'], 2) }}</td><td class="right nowrap bold">{{ $money($line['net_amount_minor']) }}</td></tr>
        @endforeach
    </tbody>
</table>

<table style="width: 100%; border-collapse: collapse; margin-top: 10pt;"><tr><td style="width: 55%; vertical-align: top;" class="muted">{{ $document['notes'] }}</td><td style="width: 45%; vertical-align: top;"><table class="totals"><tr class="grand"><td class="label bold">Valor da mercadoria</td><td class="right nowrap">{{ $money($document['gross_total_minor']) }} {{ $document['currency_code'] }}</td></tr></table></td></tr></table>

@if ($document['cancellation_reason'])
    <div class="notice" style="margin-top: 12pt; color: #991b1b;">ANULADO · {{ $document['cancellation_reason'] }}</div>
@endif

<div style="margin-top: 15pt; border-top: 0.5pt solid #aaa; padding-top: 6pt; font-size: 7pt;" class="muted">
    <div>Este documento não serve de factura</div>
    @if ($document['authenticity']['software_validation_number'] && $document['authenticity']['signature_excerpt'])
        <div>{{ $document['authenticity']['signature_excerpt'] }}-Processado por programa validado n.º {{ $document['authenticity']['software_validation_number'] }} / facturac.ao</div>
    @else
        <div>{{ $document['authenticity']['signature_excerpt'] ? 'Software pendente de validação AGT' : 'Sem assinatura SAF-T validada' }} / facturac.ao</div>
    @endif
</div>

</body>
</html>
