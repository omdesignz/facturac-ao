<?php

namespace App\Http\Controllers;

use App\Actions\StartWiPaySubscriptionCheckout;
use App\Billing\Exceptions\PaymentGatewayException;
use App\Billing\WiPay\WiPayClient;
use App\Exceptions\BillingActionRefused;
use App\Http\Requests\StartSubscriptionCheckoutRequest;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\Workspace;
use App\PaymentStatus;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class BillingCheckoutController extends Controller
{
    public function __invoke(
        StartSubscriptionCheckoutRequest $request,
        StartWiPaySubscriptionCheckout $startHostedCheckout,
    ): Response {
        $workspace = $request->attributes->get('currentWorkspace');
        $user = $request->user();
        abort_unless($workspace instanceof Workspace && $user instanceof User, 404);
        $customer = (string) $request->validated('customer_phone');
        try {
            $payment = match (true) {
                $request->routeIs('billing.establishments') => $startHostedCheckout->activateEstablishment(
                    $workspace, $user, $customer, (string) $request->validated('establishment_public_id'),
                    (string) $request->validated('establishment_revision'),
                ),
                $request->routeIs('billing.documents') => $startHostedCheckout->buyDocuments($workspace, $user, $customer,
                    (string) $request->validated('pack_public_id'), $request->integer('pack_revision')),
                default => $startHostedCheckout->execute(
                    $workspace, SubscriptionPlan::query()->where('public_id', $request->validated('plan_public_id'))
                        ->where('is_active', true)->firstOrFail(), $user, $customer, $request->validated('coupon_code'),
                    $request->validated('price_revision'), $request->has('reviewed_amount_minor') ? $request->integer('reviewed_amount_minor') : null,
                ),
            };

            if ($payment->status === PaymentStatus::Pending && $payment->checkout_url !== null) {
                return Inertia::location(WiPayClient::verifiedCheckoutUrl(
                    $payment->checkout_url, $payment->provider_checkout_id ?? $payment->provider_payment_id,
                ));
            }

            return redirect()->route('billing.show')->with('status', 'O estado do pagamento está a ser confirmado.');
        } catch (ValidationException|ModelNotFoundException $exception) {
            throw $exception;
        } catch (BillingActionRefused $exception) {
            return back()->withErrors(['coupon_code' => $exception->getMessage()]);
        } catch (PaymentGatewayException|DomainException $exception) {
            return back()->with('error', $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            return back()->with(
                'error',
                'Não foi possível preparar o pagamento. Verifique o histórico antes de tentar novamente e não efectue transferências manuais.',
            );
        }
    }
}
