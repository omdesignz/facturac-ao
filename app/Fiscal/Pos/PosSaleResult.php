<?php

namespace App\Fiscal\Pos;

use App\Fiscal\Documents\MobileDocumentReceipt;
use App\Models\LegalEntity;
use App\Models\PosSale;
use App\Models\PosSession;

final readonly class PosSaleResult
{
    public function __construct(private PosPresenter $presenter, private PosSessionSummary $summary, private PosCatalogue $catalogue) {}

    /** @return array<string,mixed> */
    public function web(PosSession $session, PosSale $sale): array
    {
        return [
            'sale' => [
                ...$this->presenter->sale($sale),
                'tendered_minor' => $sale->tendered_minor,
                'change_minor' => $sale->change_minor,
                'replayed' => $sale->replayed,
            ],
            'summary' => $this->presenter->tillSummary($this->summary->forSession($session)),
            'stock' => $this->catalogue->afterSale($session, $sale->fiscalDocument),
        ];
    }

    /** @return array<string,mixed> */
    public function mobile(LegalEntity $company, PosSession $session, PosSale $sale): array
    {
        return [
            'receipt' => app(MobileDocumentReceipt::class)->forDocument($sale->fiscalDocument, $sale->replayed, $company),
            'tendered_minor' => $sale->tendered_minor, 'change_minor' => $sale->change_minor,
            'payment_method_label' => $this->presenter->sale($sale)['payment_method_label'],
            'session' => app(MobileTillState::class)->session($company, $session->fresh(['register', 'establishment']) ?? $session),
        ];
    }
}
