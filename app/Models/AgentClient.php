<?php

namespace App\Models;

use Database\Factories\AgentClientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use League\OAuth2\Server\Entities\ClientEntityInterface;

/** @property list<string> $redirect_uris */
#[Fillable(['name', 'redirect_uris', 'auth_method', 'secret_hash', 'metadata_url'])]
#[Hidden(['secret_hash'])]
class AgentClient extends Model implements ClientEntityInterface
{
    /** @use HasFactory<AgentClientFactory> */
    use HasFactory, HasUlids;

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function getIdentifier(): string
    {
        $identifier = $this->metadata_url ?? $this->public_id;

        return $identifier !== '' ? $identifier : throw new \LogicException('Missing public identifier.');
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @return list<string> */
    public function getRedirectUri(): array
    {
        return $this->redirect_uris;
    }

    public function isConfidential(): bool
    {
        return $this->auth_method !== 'none';
    }

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['redirect_uris' => 'array'];
    }
}
