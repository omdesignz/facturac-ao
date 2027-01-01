<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('google-sign-in:access {email} {--revoke : Remove Google settings access}')]
#[Description('Grant or revoke Google sign-in management for an existing verified staff login')]
class ManageGoogleSignInAccess extends Command
{
    public function handle(): int
    {
        $email = $this->argument('email');
        if (! is_string($email) || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return self::INVALID;
        }

        $grant = ! $this->option('revoke');

        return DB::transaction(function () use ($email, $grant): int {
            $user = User::query()->where('email', $email)->lockForUpdate()->first();
            if (! $user || ! hash_equals($user->email, $email) || ($grant && (! $user->hasVerifiedEmail() || ! $user->isSupportStaff()))) {
                $this->components->error('Indique uma conta verificada da equipa Facturac. O acesso não foi alterado.');

                return self::FAILURE;
            }
            if ($user->can_manage_google_sign_in !== $grant) {
                $user->forceFill(['can_manage_google_sign_in' => $grant])->save();
                activity('security')
                    ->event($grant ? 'google-sign-in-access-granted' : 'google-sign-in-access-revoked')
                    ->performedOn($user)
                    ->log('Google sign-in management permission updated');
            }

            $this->components->info($grant ? 'Gestão da entrada com Google autorizada. A entrada requer autenticação multifactor.' : 'Gestão da entrada com Google revogada.');

            return self::SUCCESS;
        });
    }
}
