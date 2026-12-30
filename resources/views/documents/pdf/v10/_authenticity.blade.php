@if (empty($document['authenticity']['signature_reference']))
    @include('documents.pdf.v9._authenticity')
@else
    <table class="authenticity">
        <tr>
            <td style="vertical-align: middle; padding-right: 10pt; font-size: 8pt; line-height: 1.4;" class="muted">
                <span class="label">Assinatura electrónica · Referência Facturac</span><br>
                <span class="strong" style="font-size: 11pt;">{{ $document['authenticity']['signature_reference'] }}</span><br>
                <span class="label">SHA-256 do documento</span><br>
                <span class="ink" style="font-family: dejavusansmono; font-size: 8.5pt;">{{ $document['authenticity']['full_digest'] }}</span><br>
                <span class="medium">{{ $document['authenticity']['software_product_id'] }}</span>
                @if ($document['support_email'])
                    · {{ $document['support_email'] }}
                @endif
            </td>
            <td style="width: 32mm; vertical-align: middle; text-align: right;">
                <img src="{{ $qrImage }}" class="qr" width="30mm" height="30mm" alt="QR de verificação AGT">
            </td>
        </tr>
    </table>
@endif
