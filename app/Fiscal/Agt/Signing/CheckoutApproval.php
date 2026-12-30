<?php

namespace App\Fiscal\Agt\Signing;

use App\Actions\IssueFiscalDocument;
use App\Exceptions\FiscalFinalizationBlocked;
use App\Models\FiscalDocument;
use App\Models\FiscalSeries;
use App\Models\User;

/** Only constructed from an authenticated, immutable checkout held on the server. */
final readonly class CheckoutApproval
{
    /**
     * @param  array<string,mixed>  $summary
     * @param  array<string,mixed>|null  $proof
     */
    public function __construct(
        public FiscalSeries $series,
        private array $summary,
        #[\SensitiveParameter] private ?array $proof,
    ) {}

    public function finish(IssueFiscalDocument $issue, FiscalDocument $draft, User $actor): void
    {
        abort_unless($actor->can('issue', $draft), 403);
        if ($draft->workspace_id !== $this->series->workspace_id || $draft->legal_entity_id !== $this->series->legal_entity_id
            || $draft->establishment_id !== $this->series->establishment_id || $draft->document_type !== $this->series->document_type
            || $draft->gross_total_minor !== $this->summary['total'] || $draft->revision !== 1) {
            throw FiscalFinalizationBlocked::because('O documento mudou. Reveja os dados antes de aprovar.');
        }
        $summary = [...$this->summary, 'payment' => $draft->payment_method?->label(),
            'lines' => $draft->lines->map(fn ($line): array => [
                'name' => $line->product_description, 'quantity' => $line->quantity_units, 'scale' => $line->quantity_scale,
                'unit' => $line->unit_of_measure, 'gross' => $line->gross_amount_minor,
            ])->values()->all()];
        if ($this->proof === null) {
            $review = $issue->review($draft, $actor, $this->series->public_id, $draft->revision);
            throw new PreparedCheckoutReview(self::bind($review, $summary));
        }

        $issue->execute($draft, $actor, $this->series->public_id, $draft->revision,
            [...$this->proof, 'checkout_summary' => $summary]);
    }

    /**
     * The preview and the final transaction build new copies of the draft. Bind the proof
     * to their stable checkout identity and the complete fiscal digest, including tender.
     *
     * @param  array<string,mixed>  $review
     * @param  array<string,mixed>  $summary
     * @return array<string,mixed>
     */
    public static function bind(array $review, array $summary): array
    {
        return [...$review, 'draft' => $summary['id'], 'checkout' => $summary];
    }
}
