<?php

namespace App\Http\Controllers\Api\Mobile;

use App\AgtSubmissionStatus;
use App\Fiscal\Documents\CustomerStatementPdf;
use App\Fiscal\Documents\FiscalDocumentPdf;
use App\Fiscal\Documents\FiscalDocumentPrints;
use App\Fiscal\Documents\PrintRecordMismatch;
use App\Fiscal\Documents\QuotePdf;
use App\FiscalDocumentStatus;
use App\Models\Customer;
use App\Models\FiscalDocument;
use App\Models\LegalEntity;
use App\Models\Quote;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Authenticated PDFs for the phone's print and share sheets.
 */
class MobileBusinessPdfController
{
    /** A company reprint must not follow the link that records a customer view. */
    public function document(Request $request, string $documentPublicId, FiscalDocumentPrints $prints, FiscalDocumentPdf $pdf): Response
    {
        $company = $this->legalEntity($request);
        $document = FiscalDocument::query()
            ->where('workspace_id', $company->workspace_id)
            ->where('legal_entity_id', $company->id)
            ->where('public_id', $documentPublicId)
            ->whereNotNull('document_no')
            ->whereNotIn('status', [FiscalDocumentStatus::Draft, FiscalDocumentStatus::Invalid])
            ->whereHas('printRecord')
            ->firstOrFail();

        Gate::authorize('view', $document);

        $latest = $document->submissions()->latest('id')->first(['id', 'status']);
        abort_if(in_array($latest?->status, [
            AgtSubmissionStatus::Invalid,
            AgtSubmissionStatus::Rejected,
            AgtSubmissionStatus::Cancelled,
        ], true), 404);

        try {
            return $this->file($prints->pdf($document), $pdf->filename($document));
        } catch (PrintRecordMismatch) {
            abort(409, 'Não foi possível verificar o original deste documento.');
        }
    }

    public function statement(Request $request, string $customerPublicId, CustomerStatementPdf $pdf): Response
    {
        $customer = $this->legalEntity($request)->customers()->where('public_id', $customerPublicId)->firstOrFail();

        Gate::authorize('view', $customer);

        return $this->file($pdf->render($customer), $pdf->filename($customer));
    }

    public function quote(Request $request, string $quotePublicId, QuotePdf $pdf): Response
    {
        Gate::authorize('viewAny', Customer::class);

        $quote = Quote::query()
            ->where('legal_entity_id', $this->legalEntity($request)->id)
            ->where('public_id', $quotePublicId)
            ->firstOrFail();

        return $this->file($pdf->render($quote), $pdf->filename($quote));
    }

    private function file(string $bytes, string $filename): Response
    {
        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            // Personal data, and each answer is a fresh render.
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function legalEntity(Request $request): LegalEntity
    {
        /** @var LegalEntity $legalEntity */
        $legalEntity = $request->attributes->get('currentLegalEntity');

        return $legalEntity;
    }
}
