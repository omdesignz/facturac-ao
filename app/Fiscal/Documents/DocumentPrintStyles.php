<?php

namespace App\Fiscal\Documents;

use App\Models\FiscalDocument;
use App\Models\LegalEntity;
use App\Models\Quote;
use App\Models\TransportDocument;
use App\QuoteStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * An issued guide and a sent quote must keep their original artwork. The
 * document rows themselves are immutable. Invoices have their own, fuller
 * print records and only need this fallback if they predate those records.
 */
final class DocumentPrintStyles
{
    private const TABLE = 'document_print_styles';

    public function freeze(Quote|TransportDocument $document): void
    {
        $logo = $document->legalEntity()->where('workspace_id', $document->workspace_id)
            ->sharedLock()->firstOrFail(['logo_path'])->logo_path;

        DB::table(self::TABLE)->insert([
            'workspace_id' => $document->workspace_id,
            'legal_entity_id' => $document->legal_entity_id,
            'kind' => $this->kind($document),
            'document_id' => $document->id,
            'layout_version' => $document instanceof Quote ? QuotePdf::LAYOUT : TransportDocumentPdf::LAYOUT,
            'logo_path' => $logo,
            'created_at' => now(),
        ]);
    }

    /**
     * Called with the company locked, before a branding change. Only legacy
     * documents without a print record need a row, including when the company
     * had no logo. Each kind uses a single set-based insert.
     */
    public function preserveExisting(LegalEntity $company): void
    {
        $sources = [
            'quote' => DB::table('quotes')->where('status', '!=', QuoteStatus::Draft->value),
            'transport' => DB::table('transport_documents')->whereNotNull('document_no'),
            'fiscal' => DB::table('fiscal_documents')->whereNotNull('document_no')
                ->whereNotExists(fn (Builder $prints) => $prints->from('fiscal_document_prints')
                    ->selectRaw('1')->whereColumn('fiscal_document_id', 'fiscal_documents.id')),
        ];

        foreach ($sources as $kind => $query) {
            $table = $query->from;
            $layout = $kind === 'fiscal' ? config()->string('fiscal.print.layout') : 'v1';
            $query->where('workspace_id', $company->workspace_id)->where('legal_entity_id', $company->id)
                ->whereNotExists(fn (Builder $styles) => $styles->from(self::TABLE.' as style')
                    ->selectRaw('1')->where('style.legal_entity_id', $company->id)
                    ->where('style.kind', $kind)->whereColumn('style.document_id', $table.'.id'))
                ->select('workspace_id', 'legal_entity_id', 'id')
                ->selectRaw('?, ?, ?, ?', [$kind, $layout, $company->logo_path, now()]);

            DB::table(self::TABLE)->insertUsing([
                'workspace_id', 'legal_entity_id', 'document_id', 'kind', 'layout_version', 'logo_path', 'created_at',
            ], $query);
        }
    }

    /** @return array{layout_version:string,logo_path:?string} */
    public function forDocument(Quote|TransportDocument|FiscalDocument $document): array
    {
        $style = DB::table(self::TABLE)->where('workspace_id', $document->workspace_id)
            ->where('legal_entity_id', $document->legal_entity_id)
            ->where('kind', $this->kind($document))->where('document_id', $document->id)->first();

        if ($style !== null) {
            return ['layout_version' => $style->layout_version, 'logo_path' => $style->logo_path];
        }

        return [
            'layout_version' => match (true) {
                $document instanceof FiscalDocument => config()->string('fiscal.print.layout'),
                $document instanceof Quote && $document->status === QuoteStatus::Draft => QuotePdf::LAYOUT,
                default => 'v1',
            },
            'logo_path' => $document->legalEntity->logo_path,
        ];
    }

    public function usesLogo(LegalEntity $company, string $path): bool
    {
        return DB::table(self::TABLE)->where('workspace_id', $company->workspace_id)
            ->where('legal_entity_id', $company->id)->where('logo_path', $path)->exists();
    }

    private function kind(Quote|TransportDocument|FiscalDocument $document): string
    {
        return match (true) {
            $document instanceof Quote => 'quote',
            $document instanceof TransportDocument => 'transport',
            default => 'fiscal',
        };
    }
}
