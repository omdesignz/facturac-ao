<?php

namespace App\Actions;

use App\Exceptions\BillingActionRefused;
use App\Fiscal\Documents\DocumentPrintStyles;
use App\Models\PortalGrant;
use App\Models\Quote;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\QuoteWasAccepted;
use App\QuoteStatus;
use Illuminate\Support\Facades\DB;

/**
 * Moves a quote along: a draft goes out, and what went out is accepted or refused.
 * Marking it as sent records that it left; nothing is delivered from here.
 */
final readonly class TransitionQuote
{
    public function __construct(private DocumentPrintStyles $printStyles) {}

    /**
     * @throws BillingActionRefused
     */
    public function execute(Quote $quote, User $user, QuoteStatus $status, ?Workspace $workspace): void
    {
        DB::transaction(function () use ($quote, $user, $status, $workspace): void {
            $locked = Quote::query()->where('legal_entity_id', $quote->legal_entity_id)->lockForUpdate()->findOrFail($quote->id);
            if ($locked->status !== $quote->status) {
                throw BillingActionRefused::because('O estado do orçamento mudou. Actualize a página.');
            }
            $this->apply($locked, $user, $status, $workspace);
            $quote->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /** Used only inside the customer session transaction with the reviewed quote locked. */
    public function fromCustomer(Quote $quote, PortalGrant $grant, QuoteStatus $status): void
    {
        abort_unless(DB::transactionLevel() > 0 && $grant->allow_quotes && $quote->workspace_id === $grant->workspace_id
            && $quote->legal_entity_id === $grant->legal_entity_id && $quote->customer_id === $grant->customer_id
            && in_array($status, [QuoteStatus::Accepted, QuoteStatus::Rejected], true), 403);
        $this->apply($quote, $grant, $status, $grant->customer->workspace);
    }

    private function apply(Quote $quote, User|PortalGrant $actor, QuoteStatus $status, ?Workspace $workspace): void
    {
        $allowedStatuses = match ($quote->status) {
            QuoteStatus::Draft => [QuoteStatus::Sent],
            QuoteStatus::Sent => [QuoteStatus::Accepted, QuoteStatus::Rejected],
            default => [],
        };

        if ($quote->hasLapsed() || ! in_array($status, $allowedStatuses, true)) {
            throw BillingActionRefused::because('Esta mudança de estado não é permitida para o orçamento.');
        }

        if ($status === QuoteStatus::Sent && $quote->lines()->doesntExist()) {
            throw BillingActionRefused::because('Adicione pelo menos uma linha antes de enviar o orçamento.');
        }

        $quote->forceFill([
            'status' => $status,
            'sent_at' => $status === QuoteStatus::Sent ? now() : $quote->sent_at,
            'decided_at' => $status === QuoteStatus::Sent ? null : now(),
        ])->save();

        if ($status === QuoteStatus::Sent) {
            $this->printStyles->freeze($quote);
        }

        $activity = activity('quote')->performedOn($quote)->event($status->value);
        if ($actor instanceof PortalGrant) {
            $activity->causedByAnonymous()->withProperties(['reference' => $quote->reference, 'portal' => $actor->public_id]);
        } else {
            $activity->causedBy($actor)->withProperties(['reference' => $quote->reference]);
        }
        $activity->log("quote marked {$status->value}");

        if ($status === QuoteStatus::Accepted && $workspace instanceof Workspace) {
            QuoteWasAccepted::fromQuote($quote)->sendToWorkspace($workspace);
        }
    }
}
