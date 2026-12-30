<?php

namespace App\Fiscal\Agents;

use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\Traits\AccessTokenTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\TokenEntityTrait;

final class AccessToken implements AccessTokenEntityInterface
{
    use AccessTokenTrait, EntityTrait, TokenEntityTrait;

    public const string PREFIX = 'fcmcp_';

    /** A random, revocable reference issued by League. No customer data or JWT in the bearer. */
    public function toString(): string
    {
        return self::PREFIX.$this->getIdentifier();
    }
}
