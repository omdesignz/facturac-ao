@include('documents.pdf.v9._styles')
<style>
    @page { header: none; footer: html_sheetFooter; }
    .positive { color: #155e50; }
    .critical { color: #982818; }
    .doc-sub { font-size: 10.5pt; color: #46546b; margin-top: 3pt; }
    .header-rule { margin-bottom: 15pt; }
    table.party-box { margin-top: 11pt; }
    table.party-box td { padding: 6pt 0 7pt; font-size: 9.5pt; line-height: 1.48; }
    table.figures { margin-top: 15pt; background-color: #f3f6f9; }
    table.figures td { width: 33.333%; padding: 10pt; }
    .figure { font-family: hankengroteskmedium; font-size: 15pt; margin-top: 2pt; color: #152034; }
    table.items { margin-top: 17pt; }
    table.items th { text-align: left; }
    table.items th.right, table.items td.figure-cell { text-align: right; white-space: nowrap; }
    table.totals { width: 46%; margin-top: 13pt; }
    table.totals tr.grand td { font-family: hankengroteskmedium; font-size: 15pt; color: #111b2c; }
    .notice { margin-top: 16pt; padding-top: 9pt; border-top: .5pt solid #c7cfd9; font-size: 8.5pt; color: #455369; }
</style>
