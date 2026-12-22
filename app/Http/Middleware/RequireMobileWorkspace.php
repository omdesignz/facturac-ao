<?php

namespace App\Http\Middleware;

use App\Models\Workspace;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A new workspace has no legal entity yet. Bind the phone to the chosen workspace even then. */
final class RequireMobileWorkspace
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $workspace = $request->attributes->get('currentWorkspace');
        if (! $workspace instanceof Workspace || $workspace->public_id !== $request->header('X-Company')) {
            return response()->json(['error' => [
                'code' => 'COMPANY_CHANGED',
                'message' => 'A empresa mudou. Volte a abrir a empresa antes de continuar.',
            ]], Response::HTTP_CONFLICT);
        }

        return $next($request);
    }
}
