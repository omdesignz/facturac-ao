<?php

namespace App\Http\Controllers;

use App\Actions\ReconcileWiPayPayment;
use App\Billing\WiPay\WiPayConfiguration;
use App\Billing\WiPay\WiPayReconciliationQueue;
use App\Http\Requests\ReconcileWiPayPaymentRequest;
use App\Models\Payment;
use App\PaymentEnvironment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class WiPayReconciliationController extends Controller
{
    public function index(Request $request, WiPayReconciliationQueue $queue, WiPayConfiguration $merchant): Response
    {
        abort_unless($request->isSecure(), 403);
        $filters = $request->validate([
            'view' => ['sometimes', 'string', 'in:pending,history,conflicts'],
            'search' => ['nullable', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);
        $view = $filters['view'] ?? 'pending';
        $search = trim($filters['search'] ?? '');
        Inertia::encryptHistory();

        return Inertia::render('Support/WiPayReconciliations', [
            'view' => $view,
            'search' => $search,
            'canReconcile' => app()->isProduction() && $merchant->environment === PaymentEnvironment::Production
                && (bool) config('billing.wipay.manual_reconciliation_enabled'),
            ...$queue->overview($merchant, $view, $search),
        ]);
    }

    public function store(ReconcileWiPayPaymentRequest $request, Payment $payment, ReconcileWiPayPayment $reconcile): JsonResponse
    {
        $reconcile->execute($request->user(), $payment, $request->evidence());

        return response()->json(['reconciled' => true, 'reference' => $payment->public_id])
            ->header('Cache-Control', 'private, no-store');
    }
}
