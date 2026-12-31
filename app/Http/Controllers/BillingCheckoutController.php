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
        $plan = $request->routeIs('billing.documents') ? null : SubscriptionPlan::query()
            ->where('public_id', $request->validated('plan_public_id'))
            ->where('is_active', true)->firstOrFail();

        try {
            $payment = $plan === null
                ? $startHostedCheckout->buyDocuments($workspace, $user, $customer,
                    (string) $request->validated('pack_public_id'), $request->integer('pack_revision'))
                : $startHostedCheckout->execute($workspace, $plan, $user, $customer, $request->validated('coupon_code'));

            if ($payment->status === PaymentStatus::Pending && $payment->checkout_url !== null) {
                return Inertia::location(WiPayClient::verifiedCheckoutUrl(
                    $payment->checkout_url, $payment->provider_checkout_id ?? $payment->provider_payment_id,
                ));
            }

            return redirect()->route('billing.show')->with('status', 'O estado do pagamento está a ser confirmado.');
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
