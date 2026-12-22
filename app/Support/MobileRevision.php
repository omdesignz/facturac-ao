<?php

namespace App\Support;

use Illuminate\Contracts\Encryption\Encrypter;

final readonly class MobileRevision
{
    public function __construct(private Encrypter $encrypter) {}

    /** @param array<mixed> $values */
    public function for(string $purpose, array $values): string
    {
        return hash_hmac('sha256', json_encode(['mobile.v1', $purpose, $values], JSON_THROW_ON_ERROR), $this->encrypter->getKey());
    }
}
