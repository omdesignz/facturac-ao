@if ($document['currency_code'] === 'AOA')
    <div class="words">Por extenso · {{ \App\Fiscal\Documents\KwanzaInWords::format($document['totals']['gross_minor']) }}</div>
@endif
