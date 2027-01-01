<?php

namespace App\Actions;

use App\Models\GoogleSignInSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final class ManageGoogleSignIn
{
    /** @param array{revision:int,action:string,credentials:array{client_id:string,client_secret:string}|null} $change */
    public function execute(User $actor, #[SensitiveParameter] array $change): GoogleSignInSetting
    {
        return DB::transaction(function () use ($actor, $change): GoogleSignInSetting {
            $staff = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($staff->can('manage-google-sign-in') && $staff->hasEnabledTwoFactorAuthentication(), 403);

            $setting = GoogleSignInSetting::query()->lockForUpdate()->findOrFail(GoogleSignInSetting::PLATFORM);
            if ($setting->revision !== $change['revision']) {
                throw ValidationException::withMessages(['revision' => 'As definições mudaram. Actualize a página antes de continuar.']);
            }

            $action = $change['action'];
            $pending = $setting->getRawOriginal('pending_credentials') !== null;
            $values = match (true) {
                $action === 'stage' && ! $pending && $change['credentials'] !== null => ['pending_credentials' => $change['credentials']],
                $action === 'discard' && $pending => ['pending_credentials' => null],
                $action === 'activate' && ($pair = $setting->pendingPair()) !== null => [
                    'active_credentials' => $pair,
                    'pending_credentials' => null,
                    'activated_at' => now(),
                    'paused_at' => null,
                ],
                $action === 'pause' && $setting->enabled() => ['paused_at' => now()],
                $action === 'resume' && $setting->paused_at !== null && $setting->activePair() !== null => ['paused_at' => null],
                default => throw ValidationException::withMessages(['action' => 'A operação já não está disponível. Reveja o estado da entrada com Google.']),
            };

            if (in_array($action, ['activate', 'pause', 'resume'], true)) {
                $values['login_version'] = $setting->login_version + 1;
            }

            $setting->forceFill([...$values, 'revision' => $setting->revision + 1])->save();
            activity('security')->causedBy($staff)->performedOn($setting)
                ->event('google-sign-in-'.$action)
                ->withProperties(['revision' => $setting->revision])
                ->log('Google sign-in settings updated');

            return $setting;
        }, 3);
    }
}
