<?php

namespace App\Http\Middleware;

use App\Fiscal\Agents\AccessToken;
use App\Fiscal\Agents\AgentAccess;
use App\Fiscal\Agents\AgentAuthorization;
use App\Fiscal\StrictCommandJson;
use App\Models\AgentConnection;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;

final class AuthorizeAgent
{
    /** @param Closure(Request):Response $next */
    public function handle(#[SensitiveParameter] Request $request, Closure $next): Response
    {
        abort_unless(AgentAuthorization::ready($request), 404);
        abort_if($request->query->count() || strlen($request->getContent()) > 65536, 400);
        $header = $request->headers->all('Authorization');
        if (count($header) !== 1 || ! preg_match('/\ABearer '.AccessToken::PREFIX.'([0-9a-f]{80})\z/D', $header[0], $parts)) {
            return $this->challenge();
        }

        $id = DB::table('agent_credentials')->useWritePdo()->where('digest', hash('sha256', $parts[1]))
            ->where('kind', 'access')->whereNull('revoked_at')->where('expires_at', '>', now())->value('agent_connection_id');
        $connection = $id ? AgentConnection::query()->useWritePdo()->whereNotNull('connected_at')->find((int) $id) : null;
        if (! $connection || ! ($access = AgentAccess::resolve($connection))) {
            return $this->challenge();
        }

        if (RateLimiter::tooManyAttempts('agent:'.$connection->public_id, 90)) {
            return response()->json(['error' => 'rate_limit_exceeded'], 429, ['Retry-After' => '60']);
        }
        RateLimiter::hit('agent:'.$connection->public_id, 60);
        if ($request->isMethod('POST')) {
            abort_unless($request->isJson(), 415);
            StrictCommandJson::object($request->getContent(), 16);
        }

        $request->attributes->set(AgentAccess::class, $access);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    private function challenge(): Response
    {
        return response()->json(['error' => 'invalid_token'], 401, [
            'Cache-Control' => 'private, no-store',
            'WWW-Authenticate' => 'Bearer resource_metadata="'.AgentAuthorization::issuer().'/.well-known/oauth-protected-resource/mcp", scope="mcp:use"',
        ]);
    }
}
