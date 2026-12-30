<table class="authenticity">
    <tr>
        <td style="vertical-align: middle; padding-right: 9pt; font-size: 8pt; line-height: 1.5;" class="muted">
            @if (!empty($preview))
                <strong>Amostra sem valor fiscal</strong><br>Dados ilustrativos
            @else
                @if ($document['authenticity']['software_product_id'])
                    <span class="strong">{{ $document['authenticity']['software_product_id'] }}</span><br>
                @endif
                @if ($document['support_email'])
                    {{ $document['support_email'] }}
                @endif
            @endif
        </td>
        @if ($qrImage)
            <td style="width: 32mm; vertical-align: middle; text-align: right;">
                <img src="{{ $qrImage }}" class="qr" width="30mm" height="30mm" alt="QR de verificação AGT">
            </td>
        @endif
    </tr>
</table>
