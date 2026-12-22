<?php

namespace App\Http\Middleware;

use App\Actions\ConfirmMobileIssuer;
use App\Http\Requests\ConfirmMobileActionRequest;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class ConfirmMobileAction
{
    public function __construct(private ConfirmMobileIssuer $confirmation) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User $user */
        $user = $request->user();
        $proof = app(ConfirmMobileActionRequest::class)->validated();
        $refusal = $this->confirmation->refusal($user, $proof);
        if ($refusal !== null) {
            return response()->json(['error' => $refusal], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $next($request);
    }
}
