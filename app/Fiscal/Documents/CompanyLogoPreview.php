<?php

namespace App\Fiscal\Documents;

use App\FiscalDocumentType;
use App\Models\LegalEntity;

/** The unsaved logo is overlaid on a blank masthead in the browser. */
final readonly class CompanyLogoPreview
{
    public function __construct(private FiscalDocumentSample $samples) {}

    public function render(LegalEntity $company, string $kind): string
    {
        return $this->samples->render($company, $kind === 'recibo'
            ? FiscalDocumentType::Receipt
            : FiscalDocumentType::Invoice, logoOverlay: true);
    }
}
