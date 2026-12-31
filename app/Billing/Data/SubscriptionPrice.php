<?php

namespace App\Billing\Data;

use App\Models\SubscriptionPlan;
use App\Models\Workspace;
use Illuminate\Validation\ValidationException;

/** List price for one shared period. Pack quantities and one-time discounts never scale with the site count. */
final readonly class SubscriptionPrice
{
    public int $amountMinor;

    public ?int $monthlyLimit;

    public string $revision;

    public function __construct(SubscriptionPlan $plan, public int $count)
    {
        $this->amountMinor = $plan->amount_minor * $count;
        $limit = $plan->monthlyDocumentLimit();
        $this->monthlyLimit = $limit === null ? null : $limit * $count;
        $this->revision = hash('sha256', json_encode([
            $plan->public_id, $plan->interval->value, $plan->currency_code, $plan->amount_minor, $limit, $count,
        ], JSON_THROW_ON_ERROR));
    }

    public static function forWorkspace(Workspace $workspace, SubscriptionPlan $plan): self
    {
        return new self($plan, max(1, $workspace->establishments()->where('is_active', true)->count()));
    }

    public function assertReviewed(?string $revision, ?int $reviewedAmount, int $payable): void
    {
        if ($revision === null && $reviewedAmount === null && $this->count === 1) {
            return;
        }

        if ($revision === null || ! hash_equals($this->revision, $revision) || $reviewedAmount !== $payable) {
            throw ValidationException::withMessages([
                'plan_public_id' => 'O número de estabelecimentos, o preço ou o desconto mudou. Actualize a página e reveja o total.',
            ]);
        }
    }
}
