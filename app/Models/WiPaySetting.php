<?php

namespace App\Models;

use App\Billing\Exceptions\PaymentGatewayException;
use App\Billing\WiPay\WiPayConfiguration;
use Carbon\CarbonImmutable;
use Database\Factories\WiPaySettingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $revision
 * @property array{client_id:string,client_secret:string}|null $active_credentials
 * @property array{client_id:string,client_secret:string}|null $pending_credentials
 * @property CarbonImmutable|null $pending_checked_at
 * @property CarbonImmutable|null $activated_at
 * @property CarbonImmutable|null $paused_at
 */
#[Fillable(['id'])]
#[Hidden(['active_credentials', 'pending_credentials'])]
final class WiPaySetting extends Model
{
    /** @use HasFactory<WiPaySettingFactory> */
    use HasFactory;

    public const int PLATFORM = 1;

    public $incrementing = false;

    protected $attributes = ['revision' => 1];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'active_credentials' => 'encrypted:array',
            'pending_credentials' => 'encrypted:array',
            'pending_checked_at' => 'immutable_datetime',
            'activated_at' => 'immutable_datetime',
            'paused_at' => 'immutable_datetime',
        ];
    }

    public function configuration(): WiPayConfiguration
    {
        $credentials = $this->active_credentials;
        if ($credentials === null) {
            return WiPayConfiguration::server();
        }

        return WiPayConfiguration::production($credentials, $this->activated_at !== null && $this->paused_at === null);
    }

    /** Hold a shared lock while creating or claiming a payment. Never send a new request under an outdated merchant. */
    public static function assertCurrent(#[\SensitiveParameter] WiPayConfiguration $expected): void
    {
        $active = self::query()->sharedLock()->findOrFail(self::PLATFORM)->configuration();
        if (! $active->isAvailable() || ! hash_equals($active->fingerprint(), $expected->fingerprint())) {
            throw new PaymentGatewayException('wipay_credentials_changed');
        }
    }
}
