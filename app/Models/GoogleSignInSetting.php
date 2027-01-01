<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\GoogleSignInSettingFactory;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;

/**
 * @property int $id
 * @property int $revision
 * @property int $login_version
 * @property array{client_id:string,client_secret:string}|null $active_credentials
 * @property array{client_id:string,client_secret:string}|null $pending_credentials
 * @property CarbonImmutable|null $activated_at
 * @property CarbonImmutable|null $paused_at
 */
#[Fillable(['id'])]
#[Hidden(['active_credentials', 'pending_credentials'])]
final class GoogleSignInSetting extends Model
{
    /** @use HasFactory<GoogleSignInSettingFactory> */
    use HasFactory;

    public const int PLATFORM = 1;

    public $incrementing = false;

    protected $attributes = ['revision' => 1, 'login_version' => 1];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'login_version' => 'integer',
            'active_credentials' => 'encrypted:array',
            'pending_credentials' => 'encrypted:array',
            'activated_at' => 'immutable_datetime',
            'paused_at' => 'immutable_datetime',
        ];
    }

    public static function platform(): self
    {
        return self::query()->findOrFail(self::PLATFORM);
    }

    public static function available(): bool
    {
        return self::query()->find(self::PLATFORM)?->enabled() ?? false;
    }

    public static function callbackUrl(): string
    {
        $origin = app()->isProduction() ? 'https://facturac.ao' : rtrim(config()->string('app.url'), '/');

        return $origin.route('social.google.callback', absolute: false);
    }

    public function enabled(): bool
    {
        return $this->paused_at === null && $this->activePair() !== null;
    }

    public function provider(): Provider
    {
        $pair = $this->activePair();
        abort_if($this->paused_at !== null || $pair === null, 404);

        if (! $this->isManaged()) {
            return Socialite::driver('google');
        }

        return Socialite::buildProvider(GoogleProvider::class, [
            ...$pair,
            'redirect' => self::callbackUrl(),
            'guzzle' => ['connect_timeout' => 5, 'timeout' => 12, 'allow_redirects' => false],
        ]);
    }

    public function isManaged(): bool
    {
        return $this->activated_at !== null || $this->getRawOriginal('active_credentials') !== null;
    }

    /** @return array{client_id:string,client_secret:string}|null */
    public function activePair(): ?array
    {
        if (! $this->isManaged()) {
            $id = config('services.google.client_id');
            $secret = config('services.google.client_secret');
            $callback = config('services.google.redirect');
            if (! is_string($id) || blank($id) || ! is_string($secret) || blank($secret)
                || ! is_string($callback) || blank($callback) || (app()->isProduction() && $callback !== self::callbackUrl())) {
                return null;
            }

            return ['client_id' => $id, 'client_secret' => $secret];
        }

        return $this->activated_at === null ? null : $this->storedPair('active_credentials');
    }

    /** @return array{client_id:string,client_secret:string}|null */
    public function pendingPair(): ?array
    {
        return $this->storedPair('pending_credentials');
    }

    /** @return array{client_id:string,client_secret:string}|null */
    private function storedPair(string $attribute): ?array
    {
        try {
            $pair = $this->getAttribute($attribute);
        } catch (DecryptException) {
            return null;
        }

        if (! is_array($pair) || ! is_string($pair['client_id'] ?? null) || blank($pair['client_id'])
            || ! is_string($pair['client_secret'] ?? null) || blank($pair['client_secret'])) {
            return null;
        }

        return ['client_id' => $pair['client_id'], 'client_secret' => $pair['client_secret']];
    }
}
