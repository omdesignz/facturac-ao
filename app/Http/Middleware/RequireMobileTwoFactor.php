<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireMobileTwoFactor
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->hasEnabledTwoFactorAuthentication()) {
            return response()->json(['error' => [
                'code' => 'TWO_FACTOR_REQUIRED',
                'message' => 'Active a autenticação em dois passos antes de continuar.',
            ]], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
