<?php

namespace App\Fiscal\Agents;

use App\Models\AgentClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use League\OAuth2\Server\Exception\OAuthServerException;

/** Only fetch fixed, public provider metadata. An agent never chooses an outbound URL. */
final class AgentClientMetadata
{
    private const array PROVIDERS = [
        'https://chatgpt.com/oauth/client.json' => ['ChatGPT', 'https://chatgpt.com/connector_platform_oauth_redirect'],
        'https://claude.ai/oauth/mcp-oauth-client-metadata' => ['Claude', 'https://claude.ai/api/mcp/auth_callback'],
    ];

    public static function supported(string $identifier): bool
    {
        return isset(self::PROVIDERS[$identifier]);
    }

    /** Re-check the declared public client and redirect before a browser can grant new access. */
    public static function prepare(string $identifier, string $redirect): void
    {
        if (! self::supported($identifier)) {
            return;
        }

        [$name, $allowed] = self::PROVIDERS[$identifier];
        if ($allowed !== $redirect || ! self::verified($identifier, $allowed)) {
            throw OAuthServerException::invalidRequest('client_id');
        }
        AgentClient::query()->firstOrCreate(['metadata_url' => $identifier], [
            'name' => $name, 'auth_method' => 'none', 'redirect_uris' => [$allowed],
        ]);
    }

    private static function verified(string $identifier, string $redirect): bool
    {
        $key = 'agent-metadata:'.hash('sha256', $identifier.'|'.$redirect);
        if (Cache::get($key) === true) {
            return true;
        }

        try {
            $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5)
                ->withOptions(['cookies' => false])->get($identifier);
        } catch (ConnectionException) {
            return false;
        }
        if (! $response->ok() || strlen($response->body()) > 16384
            || strtolower(trim(explode(';', $response->header('Content-Type'))[0])) !== 'application/json') {
            return false;
        }

        $data = $response->json();
        $methods = $data['token_endpoint_auth_methods_supported'] ?? [$data['token_endpoint_auth_method'] ?? null];
        if (! is_array($data) || ($data['client_id'] ?? null) !== $identifier
            || ! is_array($methods) || ! in_array('none', $methods, true)
            || ! is_array($data['redirect_uris'] ?? null) || ! in_array($redirect, $data['redirect_uris'], true)
            || ! is_array($data['grant_types'] ?? null) || ! in_array('authorization_code', $data['grant_types'], true)) {
            return false;
        }

        $policy = $response->header('Cache-Control');
        if (! preg_match('/no-cache|no-store|private/i', $policy) && preg_match('/\bmax-age=(\d+)/i', $policy, $match) && (int) $match[1] > 0) {
            Cache::put($key, true, min((int) $match[1], 300));
        }

        return true;
    }
}
