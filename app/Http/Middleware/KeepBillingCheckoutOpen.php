<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class KeepBillingCheckoutOpen
{
    /** @param  Closure(Request): (Response)  $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->inertia() || $request->header('X-Billing-Confirmation') !== 'inline') {
            return $next($request);
        }

        $intended = $request->session()->get('url.intended');
        $response = $next($request);

        if (! $response->isRedirect(route('password.confirm'))) {
            return $response;
        }

        // The inline challenge stays on the billing page. Undo redirectGuest's return URL.
        if ($intended === null) {
            $request->session()->forget('url.intended');
        } else {
            $request->session()->put('url.intended', $intended);
        }

        return response()->json(['code' => 'confirm_password'], Response::HTTP_LOCKED, [
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
