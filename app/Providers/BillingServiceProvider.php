<?php

namespace App\Providers;

use App\Billing\Contracts\HostedPaymentGateway;
use App\Billing\Contracts\WiPayTokenStore;
use App\Billing\WiPay\DatabaseWiPayTokenStore;
use App\Billing\WiPay\WiPayClient;
use App\Billing\WiPay\WiPayConfiguration;
use App\Models\User;
use App\Models\WiPaySetting;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class BillingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::define('manage-wipay', static fn (User $user): Response => $user->canManageWiPay()
            && ! session()->has((string) config('impersonation.session.impersonator'))
            ? Response::allow()
            : Response::denyAsNotFound());
    }

    /**
     * Register services.
     */
    public function register(): void
    {
        $this->app->bind(WiPayTokenStore::class, DatabaseWiPayTokenStore::class);
        $this->app->bind(HostedPaymentGateway::class, WiPayClient::class);
        $this->app->scoped(WiPaySetting::class, fn (): WiPaySetting => WiPaySetting::query()->findOrFail(WiPaySetting::PLATFORM));
        $this->app->bind(WiPayConfiguration::class, fn (): WiPayConfiguration => $this->app->make(WiPaySetting::class)->configuration());
    }
}
