<?php

namespace App\Http\Controllers;

use App\Fiscal\Agents\AgentAuthorization;
use App\Fiscal\StrictCommandJson;
use App\Models\AgentClient;
use App\Models\AgentConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use League\OAuth2\Server\Exception\OAuthServerException;
use SensitiveParameter;

final class AgentAuthorizationController extends Controller
{
    private const array METHODS = ['none', 'client_secret_basic', 'client_secret_post'];

    private const array GRANTS = ['authorization_code', 'refresh_token'];

    public function resource(Request $request): JsonResponse
    {
        abort_unless(AgentAuthorization::ready($request), 404);

        return $this->respond([
            'resource' => AgentAuthorization::resource(),
            'resource_name' => 'Facturac',
            'authorization_servers' => [AgentAuthorization::issuer()],
            'scopes_supported' => ['mcp:use'],
            'bearer_methods_supported' => ['header'],
        ]);
    }

    public function discovery(Request $request): JsonResponse
    {
        abort_unless(AgentAuthorization::ready($request), 404);
        $issuer = AgentAuthorization::issuer();

        return $this->respond([
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer.'/oauth/authorize',
            'token_endpoint' => $issuer.'/oauth/token',
            'registration_endpoint' => $issuer.'/oauth/register',
            'client_id_metadata_document_supported' => true,
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'scopes_supported' => ['mcp:use', 'offline_access'],
            'grant_types_supported' => self::GRANTS,
            'token_endpoint_auth_methods_supported' => self::METHODS,
            'code_challenge_methods_supported' => ['S256'],
            'authorization_response_iss_parameter_supported' => true,
        ]);
    }

    public function register(#[SensitiveParameter] Request $request): JsonResponse
    {
        if (! AgentAuthorization::ready($request) || ! $request->isJson() || $request->query->count() || strlen($request->getContent()) > 16384) {
            return $this->respond(['error' => 'invalid_client_metadata'], 400);
        }
        StrictCommandJson::object($request->getContent(), 6);
        $body = $request->json()->all();
        $method = $body['token_endpoint_auth_method'] ?? 'none';
        $grants = $body['grant_types'] ?? self::GRANTS;
        if (! in_array($method, self::METHODS, true) || ($body['response_types'] ?? ['code']) !== ['code']
            || ! is_array($grants) || ! array_is_list($grants) || ! in_array('authorization_code', $grants, true)
            || ! collect($grants)->every(fn (mixed $grant): bool => in_array($grant, self::GRANTS, true))) {
            return $this->respond(['error' => 'invalid_client_metadata'], 400);
        }
        $uris = $body['redirect_uris'] ?? [];
        if (! is_array($uris) || ! array_is_list($uris) || count($uris) < 1 || count($uris) > 5) {
            return $this->respond(['error' => 'invalid_redirect_uri'], 400);
        }
        $name = null;
        foreach ($uris as $uri) {
            $label = is_string($uri) ? $this->label($uri) : null;
            if ($label === null || ($name !== null && $name !== $label)) {
                return $this->respond(['error' => 'invalid_redirect_uri'], 400);
            }
            $name = $label;
        }

        $secret = $method === 'none' ? null : Str::random(64);
        $client = AgentClient::query()->create([
            'name' => $name, 'redirect_uris' => $uris, 'auth_method' => $method,
            'secret_hash' => $secret === null ? null : hash('sha256', $secret),
        ]);

        return $this->respond([
            'client_id' => $client->public_id, 'client_id_issued_at' => time(),
            'client_name' => $name, 'redirect_uris' => $uris, 'grant_types' => self::GRANTS,
            'response_types' => ['code'], 'token_endpoint_auth_method' => $method,
            ...($secret === null ? [] : ['client_secret' => $secret, 'client_secret_expires_at' => 0]),
        ], 201);
    }

    /** Ignore application names, logos and URLs supplied by untrusted registrants. */
    private function label(string $uri): ?string
    {
        if (strlen($uri) > 1024 || ! preg_match('#\A(?:https://[a-z0-9.-]+|http://(?:localhost|127\.0\.0\.1|\[::1\]):[1-9]\d{0,4})/[a-zA-Z0-9._~/-]*\z#D', $uri)
            || ! filter_var($uri, FILTER_VALIDATE_URL) || str_contains($uri, '/..')) {
            return null;
        }
        if ($uri === 'https://chatgpt.com/connector_platform_oauth_redirect'
            || preg_match('#\Ahttps://chatgpt\.com/connector/oauth/[a-zA-Z0-9_-]+\z#D', $uri)) {
            return 'ChatGPT';
        }
        if (in_array($uri, ['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback'], true)) {
            return 'Claude';
        }
        $host = (string) parse_url($uri, PHP_URL_HOST);
        if (str_starts_with($uri, 'http://')) {
            return 'Aplicação local';
        }
        if (! str_contains($host, '.') || strlen($host) > 253 || filter_var($host, FILTER_VALIDATE_IP)
            || in_array($host, ['chatgpt.com', 'claude.ai', 'claude.com'], true)) {
            return null;
        }

        return $host;
    }

    public function token(#[SensitiveParameter] Request $request, AgentAuthorization $oauth): JsonResponse
    {
        if (! AgentAuthorization::ready($request)) {
            return $this->respond(['error' => 'temporarily_unavailable'], 503);
        }
        try {
            $tokens = DB::transaction(fn (): array => $oauth->exchange($request));
        } catch (OAuthServerException $error) {
            if ($id = $oauth->repository->replayedConnection) {
                DB::transaction(function () use ($id): void {
                    $connection = AgentConnection::query()->lockForUpdate()->find($id);
                    if ($connection && ! $connection->revoked_at) {
                        $connection->revoke();
                        activity()->performedOn($connection)->event('agent.refresh_replay')->log('Ligação suspensa por reutilização de credenciais');
                    }
                }, attempts: 3);
            }

            return $this->respond(['error' => $error->getErrorType()], 400);
        }

        return $this->respond($tokens);
    }

    /** @param array<string,mixed> $data */
    private function respond(#[SensitiveParameter] array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'private, no-store', 'Pragma' => 'no-cache', 'X-Content-Type-Options' => 'nosniff']);
    }
}
