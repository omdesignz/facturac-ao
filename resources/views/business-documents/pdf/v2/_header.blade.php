{{-- The company on the left, what this sheet is on the right, an ink rule beneath. --}}
<table class="layout">
    <tr>
        <td style="width: 55%; vertical-align: bottom; padding-bottom: 7pt;">
            @include('documents.pdf.v9._logo')
        </td>
        <td rowspan="2" style="width: 45%; vertical-align: middle; text-align: right;">
            <div class="doc-kind">{{ $title }}</div>
            <div class="doc-sub">{{ $subtitle }}</div>
        </td>
    </tr>
    <tr>
        <td class="muted" style="font-size: 8.5pt; line-height: 1.4;">
            {{ $company['legal_name'] }} · NIF {{ $company['tax_identification_number'] }}
            @if ($company['address_line'])
                <br>{{ $company['address_line'] }}@if ($company['municipality']), {{ $company['municipality'] }}@endif
            @endif
        </td>
    </tr>
</table>
<div class="header-rule"></div>

<htmlpagefooter name="sheetFooter">
    <table class="footer">
        <tr>
            <td>{{ $company['legal_name'] }} · NIF {{ $company['tax_identification_number'] }} · {{ $title }} · Documento não fiscal</td>
            <td class="right nowrap">Página {PAGENO} de {nbpg}</td>
        </tr>
    </table>
</htmlpagefooter>
