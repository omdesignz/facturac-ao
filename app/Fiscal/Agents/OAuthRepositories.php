<?php

namespace App\Fiscal\Agents;

use App\Models\AgentClient;
use App\Models\AgentConnection;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Entities\TokenInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use SensitiveParameter;

/** One instance per exchange. The OAuth subject is the individual consent, never a global user ID. */
final class OAuthRepositories implements AccessTokenRepositoryInterface, AuthCodeRepositoryInterface, ClientRepositoryInterface, RefreshTokenRepositoryInterface, ScopeRepositoryInterface
{
    public ?int $replayedConnection = null;

    public function getClientEntity(string $clientIdentifier): ?AgentClient
    {
        $clients = AgentClient::query()->useWritePdo();
        if (AgentClientMetadata::supported($clientIdentifier)) {
            return $clients->where('metadata_url', $clientIdentifier)->first();
        }

        return Str::isUlid($clientIdentifier)
            ? $clients->whereNull('metadata_url')->where('public_id', $clientIdentifier)->first() : null;
    }

    public function validateClient(string $clientIdentifier, #[SensitiveParameter] ?string $clientSecret, ?string $grantType): bool
    {
        $client = $this->getClientEntity($clientIdentifier);

        return $client && $client->secret_hash !== null && $clientSecret !== null
            && hash_equals($client->secret_hash, hash('sha256', $clientSecret));
    }

    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        if (! in_array($identifier, ['mcp:use', 'offline_access'], true)) {
            return null;
        }
        $scope = new AgentScope;
        $scope->setIdentifier($identifier);

        return $scope;
    }

    /**
     * @param  ScopeEntityInterface[]  $scopes
     * @return ScopeEntityInterface[]
     */
    public function finalizeScopes(array $scopes, string $grantType, ClientEntityInterface $clientEntity, ?string $userIdentifier = null, ?string $authCodeId = null): array
    {
        if (! collect($scopes)->contains(fn (ScopeEntityInterface $scope): bool => $scope->getIdentifier() === 'mcp:use')) {
            throw OAuthServerException::invalidScope('mcp:use');
        }

        return $scopes;
    }

    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new AuthorizationCode;
    }

    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $this->store('code', $authCodeEntity, $authCodeEntity->getIdentifier(), $authCodeEntity->getExpiryDateTime());
    }

    public function revokeAuthCode(#[SensitiveParameter] string $codeId): void
    {
        $this->revoke('code', $codeId);
    }

    public function isAuthCodeRevoked(#[SensitiveParameter] string $codeId): bool
    {
        return $this->invalid('code', $codeId);
    }

    /** @param ScopeEntityInterface[] $scopes */
    public function getNewToken(ClientEntityInterface $clientEntity, array $scopes, ?string $userIdentifier = null): AccessTokenEntityInterface
    {
        $token = new AccessToken;
        $token->setClient($clientEntity);
        if (! $userIdentifier) {
            throw OAuthServerException::invalidGrant();
        }
        $token->setUserIdentifier($userIdentifier);
        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }

        return $token;
    }

    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $this->store('access', $accessTokenEntity, $accessTokenEntity->getIdentifier(), $accessTokenEntity->getExpiryDateTime());
    }

    public function revokeAccessToken(#[SensitiveParameter] string $tokenId): void
    {
        $this->revoke('access', $tokenId);
    }

    public function isAccessTokenRevoked(#[SensitiveParameter] string $tokenId): bool
    {
        return $this->invalid('access', $tokenId);
    }

    public function getNewRefreshToken(): RefreshTokenEntityInterface
    {
        return new RefreshToken;
    }

    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        $this->store('refresh', $refreshTokenEntity->getAccessToken(), $refreshTokenEntity->getIdentifier(), $refreshTokenEntity->getExpiryDateTime());
    }

    public function revokeRefreshToken(#[SensitiveParameter] string $tokenId): void
    {
        $this->revoke('refresh', $tokenId);
    }

    public function isRefreshTokenRevoked(#[SensitiveParameter] string $tokenId): bool
    {
        return $this->invalid('refresh', $tokenId);
    }

    private function store(string $kind, TokenInterface $token, #[SensitiveParameter] string $identifier, DateTimeImmutable $expires): void
    {
        $connection = AgentConnection::query()->where('public_id', $token->getUserIdentifier())->lockForUpdate()->first();
        if (! $connection || $connection->client->getIdentifier() !== $token->getClient()->getIdentifier()
            || $connection->revoked_at || ! $connection->expires_at->isFuture() || $connection->resource !== AgentAuthorization::resource()) {
            throw OAuthServerException::invalidGrant();
        }
        if ($kind === 'access') {
            if (! AgentAccess::resolve($connection)) {
                throw OAuthServerException::invalidGrant();
            }
            if (! $connection->connected_at) {
                $connection->connected_at = now()->toImmutable();
                $connection->save();
            }
        }
        DB::table('agent_credentials')->insert([
            'digest' => hash('sha256', $identifier), 'agent_connection_id' => $connection->id,
            'kind' => $kind, 'expires_at' => min($expires, $connection->expires_at),
        ]);
    }

    private function invalid(string $kind, #[SensitiveParameter] string $identifier): bool
    {
        $query = DB::table('agent_credentials')->useWritePdo()->where('digest', hash('sha256', $identifier))->where('kind', $kind);
        $id = (clone $query)->value('agent_connection_id');
        if (! $id) {
            return true;
        }

        // All exchanges and revocations lock the grant before any of its credentials.
        $connection = AgentConnection::query()->lockForUpdate()->find((int) $id);
        $record = $query->lockForUpdate()->where('expires_at', '>', now())->first();
        if (! $connection || $connection->revoked_at || ! $record) {
            return true;
        }
        if ($kind === 'refresh' && $record->revoked_at !== null) {
            $this->replayedConnection = $connection->id;
        }

        return $record->revoked_at !== null;
    }

    private function revoke(string $kind, #[SensitiveParameter] string $identifier): void
    {
        DB::table('agent_credentials')->where('digest', hash('sha256', $identifier))->where('kind', $kind)
            ->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }
}
