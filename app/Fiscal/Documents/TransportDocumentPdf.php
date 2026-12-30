<?php

namespace App\Fiscal\Documents;

use App\Models\TransportDocument;
use App\TransportDocumentStatus;

final readonly class TransportDocumentPdf
{
    public const string LAYOUT = 'v2';

    public function __construct(
        private TransportDocumentPresenter $presenter,
        private PdfSheet $sheet,
        private DocumentPrintStyles $styles,
    ) {}

    public function render(TransportDocument $document): string
    {
        $style = $this->styles->forDocument($document);
        $modern = $style['layout_version'] === self::LAYOUT;

        return $this->sheet->render(
            $modern ? 'transport-documents.pdf.v2.guide' : 'transport-documents.pdf.guide',
            [
                'document' => $this->presenter->forPrint($document),
                'logo' => $this->sheet->logoFromPath($style['logo_path']),
            ],
            [
                'title' => (string) $document->document_no,
                'author' => $document->legalEntity->legal_name,
                'subject' => $document->document_type->label(),
                'margin_top' => 33,
                'engine' => $modern ? BusinessDocumentIssuer::ENGINE : [],
                'watermark' => $document->status === TransportDocumentStatus::Cancelled ? 'ANULADO' : null,
            ],
        );
    }

    public function filename(TransportDocument $document): string
    {
        return str_replace(['/', ' '], '-', (string) $document->document_no).'.pdf';
    }
}
