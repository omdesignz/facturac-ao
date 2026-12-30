<?php

namespace App\Fiscal\Agents;

use App\Models\AgentClient;
use DateInterval;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Http\Request;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\CryptKeyInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use LogicException;
use SensitiveParameter;

final readonly class AgentAuthorization
{
    public function __construct(public OAuthRepositories $repository) {}

    public static function issuer(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    public static function resource(): string
    {
        return self::issuer().'/mcp';
    }

    public static function ready(Request $request): bool
    {
        return config('integrations.agents_enabled')
            && (app()->environment('local', 'testing') ||
                ($request->isSecure() && $request->getSchemeAndHttpHost() === self::issuer()));
    }

    public function server(): AuthorizationServer
    {
        // League accepts opaque access tokens but still requires a key argument.
        // Fail closed if a JWT response type is ever selected. There is no signing
        // key in this system and no dependency on an AGT or taxpayer credential.
        $opaque = new class implements CryptKeyInterface
        {
            public function getKeyPath(): never
            {
                throw new LogicException('Opaque tokens only.');
            }

            public function getPassPhrase(): never
            {
                throw new LogicException('Opaque tokens only.');
            }

            public function getKeyContents(): never
            {
                throw new LogicException('Opaque tokens only.');
            }
        };
        $encryptionKey = hash_hkdf('sha256', app(Encrypter::class)->getKey(), 32, 'facturac:agents:oauth:v1');
        $server = new AuthorizationServer($this->repository, $this->repository, $this->repository, $opaque, $encryptionKey);
        $server->setDefaultScope('mcp:use');
        $code = new AuthCodeGrant($this->repository, $this->repository, new DateInterval('PT2M'));
        $refresh = new RefreshTokenGrant($this->repository);
        foreach ([$code, $refresh] as $grant) {
            $grant->setRefreshTokenTTL(new DateInterval('P30D'));
            $server->enableGrantType($grant, new DateInterval('PT15M'));
        }

        return $server;
    }

    /** @param array<string,mixed> $input */
    public function challenge(array $input): AuthorizationRequestInterface
    {
        if (! $this->parameters($input) || ($input['response_type'] ?? null) !== 'code'
            || ($input['code_challenge_method'] ?? null) !== 'S256'
            || ! preg_match('/\A[\w-]{43}\z/D', $input['code_challenge'] ?? '')
            || (isset($input['state']) && ! preg_match('/\A[\x21-\x7e]{1,2048}\z/D', $input['state']))
            || isset($input['client_secret']) || isset($input['code_verifier'])) {
            throw OAuthServerException::invalidRequest('request');
        }
        AgentClientMetadata::prepare($input['client_id'] ?? '', $input['redirect_uri'] ?? '');
        $challenge = $this->server()->validateAuthorizationRequest(
            (new ServerRequest('GET', self::issuer().'/oauth/authorize'))->withQueryParams($input)
        );
        $client = $challenge->getClient();
        if (! $client instanceof AgentClient || ! in_array($input['redirect_uri'] ?? null, $client->redirect_uris, true)) {
            throw OAuthServerException::invalidRequest('redirect_uri');
        }
        $this->repository->finalizeScopes($challenge->getScopes(), 'authorization_code', $client);

        return $challenge;
    }

    /** @param array<string,mixed> $input */
    private function parameters(array $input): bool
    {
        if (count($input) > 20 || ($input['resource'] ?? self::resource()) !== self::resource()) {
            return false;
        }
        foreach ($input as $value) {
            if (! is_string($value) || strlen($value) > 8192) {
                return false;
            }
        }

        return true;
    }

    /** Reject parameter pollution before PHP's form decoder collapses repeated keys. */
    public static function singleParameters(#[SensitiveParameter] string $body): bool
    {
        if (strlen($body) > 16384) {
            return false;
        }
        $keys = [];
        foreach (explode('&', $body) as $field) {
            $key = urldecode(explode('=', $field, 2)[0]);
            if (isset($keys[$key]) || ! preg_match('/\A[a-zA-Z0-9_-]+\z/D', $key)) {
                return false;
            }
            $keys[$key] = true;
        }

        return true;
    }

    /** @return array<string,mixed> */
    public function exchange(#[SensitiveParameter] Request $request): array
    {
        $params = $request->request->all();
        if (! $request->isMethod('POST') || $request->query->count() || ! $this->parameters($params)
            || ! in_array($params['grant_type'] ?? '', ['authorization_code', 'refresh_token'], true)
            || ! self::singleParameters($request->getContent() ?: http_build_query($params))
            || strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0])) !== 'application/x-www-form-urlencoded') {
            throw OAuthServerException::invalidRequest('request');
        }
        $authorization = (string) $request->header('Authorization');
        $method = isset($params['client_secret']) ? 'client_secret_post' : 'none';
        if ($authorization !== '') {
            if (isset($params['client_secret']) || ! preg_match('/\ABasic ([a-z0-9+\/=]+)\z/iD', $authorization, $parts)) {
                throw OAuthServerException::invalidRequest('client_secret');
            }
            [$id,$secret] = array_pad(explode(':', (string) base64_decode($parts[1], true), 2), 2, '');
            if (isset($params['client_id']) && $params['client_id'] !== $id) {
                throw OAuthServerException::invalidRequest('client_id');
            }
            $params['client_id'] = $id;
            $params['client_secret'] = $secret;
            $method = 'client_secret_basic';
        }
        $client = $this->repository->getClientEntity($params['client_id'] ?? '');
        if (! $client || $method !== $client->auth_method) {
            throw OAuthServerException::invalidRequest('client_id');
        }
        $response = $this->server()->respondToAccessTokenRequest(
            (new ServerRequest('POST', self::issuer().'/oauth/token'))->withParsedBody($params), new Response
        );

        return json_decode((string) $response->getBody(), true, 8, JSON_THROW_ON_ERROR);
    }
}
