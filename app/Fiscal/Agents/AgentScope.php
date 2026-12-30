<?php

namespace App\Fiscal\Agents;

use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\ScopeTrait;

final class AgentScope implements ScopeEntityInterface
{
    use EntityTrait, ScopeTrait;
}
