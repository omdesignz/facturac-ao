<?php

namespace App\Billing;

use App\Billing\Data\SubscriptionCouponQuote;
use App\Billing\Data\SubscriptionPrice;
use App\Exceptions\BillingActionRefused;
use App\Models\SubscriptionCoupon;
use App\Models\SubscriptionPlan;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Decides whether a discount code applies to a plan for a workspace, and what
 * the plan then costs. The checkout asks again inside its own transaction,
 * with the code locked, so a preview never promises what the charge refuses.
 */
final class SubscriptionCouponPricer
{
    /** The smallest charge WiPay will create, in minor units. */
    public const MINIMUM_CHARGE_MINOR = 100;

    /** @throws BillingActionRefused */
    public function quote(Workspace $workspace, SubscriptionPlan $plan, string $code, bool $lockForUpdate = false, ?SubscriptionPrice $price = null): SubscriptionCouponQuote
    {
        $coupon = SubscriptionCoupon::query()
            ->where('code', SubscriptionCoupon::normaliseCode($code))
            ->when($lockForUpdate, fn ($query) => $query->lockForUpdate())
            ->first();

        if ($coupon === null || ! $coupon->is_active) {
            throw BillingActionRefused::because('Este código não existe ou já não está disponível.');
        }

        if ($coupon->requiresAssignment()) {
            $assignment = DB::table('subscription_coupon_assignments as a')
                ->join('legal_entities as e', 'e.id', '=', 'a.legal_entity_id')
                ->whereColumn('e.workspace_id', 'a.workspace_id')
                ->where('a.subscription_coupon_id', $coupon->id)->where('a.workspace_id', $workspace->id)
                ->when($lockForUpdate, fn ($query) => $query->lockForUpdate())
                ->first(['e.tax_identification_number', 'a.identity_hash']);
            if (! $assignment || ! hash_equals($assignment->identity_hash, hash('sha256', (string) $assignment->tax_identification_number))) {
                throw BillingActionRefused::because('Este código não está atribuído à sua empresa.');
            }
        }

        if ($coupon->hasExpired()) {
            throw BillingActionRefused::because('Este código já expirou.');
        }

        if ($coupon->heldRedemptions()->where('workspace_id', $workspace->id)->exists()) {
            throw BillingActionRefused::because('Esta empresa já usou este código.');
        }

        if ($coupon->max_redemptions !== null && $coupon->heldRedemptions()->count() >= $coupon->max_redemptions) {
            throw BillingActionRefused::because('Este código já atingiu o limite de utilizações.');
        }

        $price ??= SubscriptionPrice::forWorkspace($workspace, $plan);
        if ($coupon->givesFreeDays()) {
            if ($price->count > 1) {
                throw BillingActionRefused::because('Os dias grátis cobrem apenas um estabelecimento. Para usar o código, mantenha só a sede activa.');
            }
            if ($coupon->grantedFreeDays() <= 0) {
                throw BillingActionRefused::because('Este código não se aplica a este plano.');
            }

            return new SubscriptionCouponQuote($coupon, $plan->amount_minor, $plan->amount_minor, $coupon->grantedFreeDays());
        }

        $discount = $coupon->discountFor($price->amountMinor);

        if ($coupon->currency_code !== $plan->currency_code || $discount <= 0
            || $price->amountMinor - $discount < self::MINIMUM_CHARGE_MINOR) {
            throw BillingActionRefused::because('Este código não se aplica a este plano.');
        }

        return new SubscriptionCouponQuote($coupon, $price->amountMinor, $discount);
    }
}
