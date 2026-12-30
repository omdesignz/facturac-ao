<htmlpageheader name="documentHeader">
    <table class="masthead">
        <tr>
            <td style="width: 49%; height: 18mm;">
                @include('documents.pdf.v9._logo', ['company' => $document['company']])
            </td>
            <td class="right" style="width: 51%;">
                <span class="doc-kind">{{ $document['document_type_label'] }}</span><br>
                <span class="doc-number">{{ $document['document_no'] }}</span>
            </td>
        </tr>
    </table>
    <div class="header-rule"></div>
</htmlpageheader>

<htmlpagefooter name="documentFooter">
    <table class="footer">
        <tr>
            <td style="width: 83%;">
                <span class="strong">{{ $document['company']['legal_name'] }}</span> · NIF {{ $document['company']['tax_identification_number'] }}
                · {{ $document['document_type_label'] }} {{ $document['document_no'] }}
            </td>
            <td class="right nowrap">Página {PAGENO} de {nbpg}</td>
        </tr>
    </table>
    <div style="font-size: 7.5pt; line-height: 1.35; color: #48515f;">{{ $document['footer_text'] }}</div>
</htmlpagefooter>
