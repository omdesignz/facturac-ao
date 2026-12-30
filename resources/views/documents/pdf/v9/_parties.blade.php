<table class="layout parties">
    <tr>
        <td style="width: 51%; padding-right: 14pt;">
            <span class="label">Cliente</span><br>
            <span class="party-name">{{ $document['customer']['name'] }}</span><br>
            <span class="muted">NIF</span> {{ $document['customer']['tax_identification_number'] }}<br>
            @if ($document['customer']['address_line'])
                {{ $document['customer']['address_line'] }}<br>
            @endif
            @if ($document['customer']['country_code'])
                <span class="muted">{{ $document['customer']['country_code'] }}</span>
            @endif
        </td>
        <td style="width: 49%;">
            <span class="label">Emitente</span><br>
            <span class="party-name">{{ $document['company']['legal_name'] }}</span><br>
            <span class="muted">NIF</span> {{ $document['company']['tax_identification_number'] }}<br>
            @if ($document['company']['vat_notice'] ?? null)
                <strong>{{ $document['company']['vat_notice'] }}</strong><br>
            @endif
            @if ($document['company']['address_line'])
                {{ $document['company']['address_line'] }}<br>
            @endif
            @if ($document['company']['municipality']){{ $document['company']['municipality'] }} · @endif{{ $document['company']['province_code'] }}
            @if ($document['company']['establishment'])
                <br><span class="muted">{{ $document['company']['establishment'] }}</span>
            @endif
        </td>
    </tr>
</table>
