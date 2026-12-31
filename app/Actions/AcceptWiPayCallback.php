<?php

namespace App\Actions;

use App\Billing\Contracts\WiPayTokenStore;
use App\Billing\Data\PaymentCallbackData;
use App\Billing\WiPay\WiPaySignatureVerifier;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\WiPaySetting;
use App\PaymentEnvironment;
use App\PaymentStatus;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final readonly class AcceptWiPayCallback
{
    public function __construct(
        private WiPayTokenStore $tokens,
        private WiPaySignatureVerifier $signatures,
    ) {}

    public function execute(string $rawBody, string $signature): Payment
    {
        $data = PaymentCallbackData::fromRawBody($rawBody);
        $payment = Payment::query()->where('provider', 'wipay')->where('public_id', $data->merchantReference)->first();
        abort_if($payment === null || $payment->public_id !== $data->merchantReference, 404, 'Pagamento desconhecido.');
        $keys = array_filter(array_merge([$payment->signature_token], $this->tokens->signatureKeys($payment->client_fingerprint)));
        $verified = false;

        foreach ($keys as $key) {
            $verified = $this->signatures->verify($rawBody, $signature, $key) || $verified;
        }

        abort_unless($verified, 401, 'Assinatura inválida.');
        $occurredAt = $data->occurredAt->setTimezone((string) config('app.timezone'));

        [$updated, $mismatched] = DB::transaction(function () use ($payment, $data, $occurredAt): array {
            // Manual claims take the exclusive merchant lock before checking both ID registries.
            if ($payment->environment === PaymentEnvironment::Production) {
                WiPaySetting::query()->sharedLock()->findOrFail(WiPaySetting::PLATFORM, ['id']);
            }
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->request_started_at === null || $locked->status === PaymentStatus::Created, 422, 'Pedido de pagamento não iniciado.');

            $legacyCheckout = $this->hasLegacyCheckoutId($locked);
            $manual = $locked->environment === PaymentEnvironment::Production ? $locked->reconciliation : null;
            if ($locked->environment === PaymentEnvironment::Production && $manual === null) {
                $claim = PaymentEvent::query()->where('reconciled_transaction_id', $data->transactionId)
                    ->where('event_type', PaymentEvent::RECONCILED)->first(['payment_id']);
                if ($claim !== null) {
                    // This signed transaction refers to another checkout. Flag the manual credit for review without disclosing either company's details.
                    $credited = Payment::query()->whereKey($claim->payment_id)->where('provider', 'wipay')
                        ->where('environment', PaymentEnvironment::Production)->lockForUpdate()->firstOrFail();
                    $this->recordMismatch($credited, $data, true);

                    return [$this->recordMismatch($locked, $data), true];
                }
            }
            if ($locked->amount_minor !== $data->amountMinor || $locked->currency_code !== $data->currencyCode
                || ($manual !== null && $manual->reconciled_transaction_id !== $data->transactionId)
                || (! $legacyCheckout && $locked->provider_payment_id !== null && $locked->provider_payment_id !== $data->transactionId)) {
                return [$this->recordMismatch($locked, $data, $manual !== null), true];
            }

            if ($locked->events()->where('event_key', $data->eventKey())->exists()) {
                return [$locked, false];
            }

            $nextStatus = $data->status === 'accepted' ? PaymentStatus::Paid : PaymentStatus::Rejected;
            if ($locked->failure_code === 'establishment_review' && $locked->paid_at !== null) {
                $locked->events()->create([
                    'event_key' => $data->eventKey(), 'event_type' => $nextStatus === PaymentStatus::Paid ? 'callback-accepted' : 'callback-conflict',
                    'payload_sha256' => $data->payloadSha256, 'occurred_at' => $occurredAt,
                    'safe_context' => ['status' => $data->status, 'reason' => $data->reason, 'processor' => $data->processor],
                ]);

                return [$locked, false];
            }
            $conflict = in_array($locked->status, [PaymentStatus::Paid, PaymentStatus::Rejected], true)
                && $locked->status !== $nextStatus;
            if ($conflict) {
                $locked->forceFill(['failure_code' => 'callback_conflict',
                    'status' => $locked->status === PaymentStatus::Paid ? PaymentStatus::Paid : PaymentStatus::Review])->save();
            } elseif ($manual !== null) {
                // Only attach the signed identity. Staff already fulfilled the charge at the verified time.
                try {
                    $locked->forceFill(['provider_payment_id' => $data->transactionId])->saveOrFail();
                } catch (UniqueConstraintViolationException) {
                    return [$this->recordMismatch($locked->refresh(), $data, true), true];
                }
            } else {
                if ($legacyCheckout) {
                    $locked->provider_checkout_id = $locked->provider_payment_id;
                }

                // A savepoint lets a concurrent duplicate fail without losing the audit event.
                try {
                    $locked->forceFill([
                        'provider_payment_id' => $data->transactionId, 'status' => $nextStatus,
                        'paid_at' => $nextStatus === PaymentStatus::Paid ? $occurredAt : null,
                        'finalized_at' => now(), 'failure_code' => $nextStatus === PaymentStatus::Rejected ? 'wipay_reason_'.$data->reason : null,
                    ])->saveOrFail();
                } catch (UniqueConstraintViolationException) {
                    return [$this->recordMismatch($locked->refresh(), $data), true];
                }
            }

            $locked->events()->create([
                'event_key' => $data->eventKey(), 'event_type' => $conflict ? 'callback-conflict' : 'callback-'.$data->status,
                'payload_sha256' => $data->payloadSha256,
                'safe_context' => ['status' => $data->status, 'reason' => $data->reason, 'processor' => $data->processor],
                'occurred_at' => $occurredAt,
            ]);

            return [$locked, false];
        }, 5);

        abort_if($mismatched, 422, 'Os dados não correspondem ao pagamento.');

        return $updated;
    }

    /** Older checkouts stored the redirect UUID in the transaction column before any signed decision. */
    private function hasLegacyCheckoutId(Payment $payment): bool
    {
        if ($payment->provider_checkout_id !== null || $payment->provider_payment_id === null
            || $payment->finalized_at !== null || $payment->paid_at !== null || $payment->fulfilled_at !== null
            || ! in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Review], true)) {
            return false;
        }

        return $payment->recordedCheckoutId() !== null;
    }

    private function recordMismatch(Payment $payment, PaymentCallbackData $data, bool $manuallyReconciled = false): Payment
    {
        $payment->events()->firstOrCreate(['event_key' => hash('sha256', 'mismatch:'.$data->payloadSha256)], [
            'event_type' => 'callback-mismatch', 'payload_sha256' => $data->payloadSha256,
            'safe_context' => ['reason' => 'identity_or_amount_mismatch'], 'occurred_at' => now(),
        ]);

        if ($manuallyReconciled) {
            $payment->forceFill(['failure_code' => 'callback_conflict'])->save();
        } elseif ($payment->finalized_at === null && ! in_array($payment->status, [PaymentStatus::Paid, PaymentStatus::Rejected], true)) {
            $payment->forceFill(['status' => PaymentStatus::Review, 'failure_code' => 'callback_mismatch'])->save();
        }

        return $payment;
    }
}
