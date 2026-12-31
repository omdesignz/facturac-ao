<?php

namespace App\Actions;

use App\Billing\WiPay\WiPayReconciliationQueue;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\SubscriptionCharge;
use App\Models\User;
use App\Models\WiPaySetting;
use App\Models\Workspace;
use App\PaymentEnvironment;
use App\PaymentStatus;
use App\SubscriptionChargeStatus;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class ReconcileWiPayPayment
{
    public function __construct(
        private WiPayReconciliationQueue $queue,
        private FulfillHostedPayment $fulfill,
    ) {}

    /** @param array{reference:string,transaction_id:string,order:string,amount_minor:int,processed_at:CarbonImmutable,confirmed:bool} $evidence */
    public function execute(User $actor, Payment $payment, #[\SensitiveParameter] array $evidence): void
    {
        abort_unless(app()->isProduction() && config('billing.wipay.manual_reconciliation_enabled')
            && $actor->can('manage-wipay') && $actor->hasEnabledTwoFactorAuthentication(), 403);

        DB::transaction(function () use ($actor, $payment, $evidence): void {
            $reviewer = User::query()->sharedLock()->findOrFail($actor->id);
            abort_unless($reviewer->can('manage-wipay') && $reviewer->hasEnabledTwoFactorAuthentication(), 403);

            // Serialise rare manual claims against each other and the shared lock taken by live callbacks.
            $merchant = WiPaySetting::query()->lockForUpdate()->findOrFail(WiPaySetting::PLATFORM)->configuration();
            abort_unless($merchant->environment === PaymentEnvironment::Production, 403);
            Workspace::query()->whereKey($payment->workspace_id)->lockForUpdate()->firstOrFail();
            $locked = $this->queue->pending($merchant)->whereKey($payment->id)
                ->where('workspace_id', $payment->workspace_id)->lockForUpdate()->first();
            if ($locked === null || ($checkout = $locked->recordedCheckoutId()) === null) {
                throw ValidationException::withMessages(['payment' => 'Este pagamento já foi tratado ou não pode ser reconciliado. Actualize a lista.']);
            }

            $charge = SubscriptionCharge::query()->whereKey($locked->payable_id)
                ->where('workspace_id', $locked->workspace_id)->lockForUpdate()->firstOrFail();
            if ($charge->active_checkout_key !== (string) $locked->workspace_id || $charge->paid_at !== null
                || $charge->failed_at !== null || $charge->amount_minor !== $locked->amount_minor
                || $charge->currency_code !== $locked->currency_code
                || ! in_array($charge->status, [SubscriptionChargeStatus::Pending, SubscriptionChargeStatus::Review], true)) {
                throw ValidationException::withMessages(['payment' => 'A cobrança mudou. Actualize a lista antes de continuar.']);
            }

            if (! $evidence['confirmed'] || $evidence['reference'] !== $locked->public_id) {
                throw ValidationException::withMessages(['reference' => 'A referência WiPay deve corresponder a este pagamento.']);
            }
            if ($evidence['amount_minor'] !== $locked->amount_minor) {
                throw ValidationException::withMessages(['amount' => 'O valor não coincide. Verifique o pagamento bruto antes da taxa.']);
            }
            $processedAt = $evidence['processed_at'];
            if ($locked->request_started_at === null || $processedAt->lt($locked->request_started_at->startOfMinute()) || $processedAt->isFuture()) {
                throw ValidationException::withMessages(['processed_at' => 'Use a hora de Luanda, entre o pedido e o momento actual.']);
            }
            $transactionId = $evidence['transaction_id'];
            if ($transactionId === $checkout || Payment::query()->where('provider', 'wipay')
                ->where('environment', PaymentEnvironment::Production)
                ->where(fn (Builder $query) => $query->where('provider_payment_id', $transactionId)->orWhere('provider_checkout_id', $transactionId))
                ->exists() || PaymentEvent::query()->where('reconciled_transaction_id', $transactionId)->exists()) {
                throw ValidationException::withMessages(['transaction_id' => 'Este ID já foi usado ou pertence a uma sessão de pagamento. Verifique o ID da transacção.']);
            }
            if (PaymentEvent::query()->where('ekwanza_order', $evidence['order'])->exists()) {
                throw ValidationException::withMessages(['order' => 'Esta ordem é-Kwanza já foi reconciliada.']);
            }

            $reviewedAt = CarbonImmutable::now();
            $context = [
                'reviewer_id' => $reviewer->id, 'amount_minor' => $locked->amount_minor,
                'currency' => $locked->currency_code, 'processed_at' => $processedAt->toIso8601String(),
                'previous_status' => $locked->status->value, 'previous_failure' => $locked->failure_code,
            ];
            try {
                $event = $locked->events()->create([
                    'event_type' => PaymentEvent::RECONCILED,
                    'event_key' => hash('sha256', PaymentEvent::RECONCILED),
                    'ekwanza_order' => $evidence['order'],
                    'reconciled_transaction_id' => $transactionId,
                    'payload_sha256' => hash('sha256', json_encode([$locked->public_id, $transactionId, $evidence['order'], $context], JSON_THROW_ON_ERROR)),
                    'safe_context' => $context,
                    'occurred_at' => $reviewedAt,
                ]);
                $locked->forceFill([
                    'status' => PaymentStatus::Paid, 'provider_checkout_id' => $checkout, 'provider_payment_id' => null,
                    'paid_at' => $processedAt->setTimezone((string) config('app.timezone')),
                    'finalized_at' => $reviewedAt, 'failure_code' => null,
                ])->save();
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['payment' => 'A ordem, a transacção ou a sessão já está associada a um pagamento. Actualize a lista.']);
            }

            activity('security')->causedBy($reviewer)->performedOn($locked)
                ->event('wipay-reconciled')->withProperties(['payment_event_id' => $event->id])
                ->log('WiPay payment verified manually in é-Kwanza');

            try {
                $this->fulfill->execute($locked);
                if ($charge->establishment_public_id !== null && $locked->refresh()->fulfilled_at === null) {
                    throw ValidationException::withMessages(['payment' => 'A activação já não corresponde ao período ou ao estabelecimento. A reconciliação não foi guardada.']);
                }
            } catch (DomainException) {
                throw ValidationException::withMessages(['payment' => 'Não foi possível aplicar esta cobrança. A reconciliação não foi guardada.']);
            }
        }, 5);
    }
}
