<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('wipay:access {email} {--revoke : Remove payment administration access}')]
#[Description('Grant or revoke WiPay management for an existing verified staff login')]
class ManageWiPayAccess extends Command
{
    public function handle(): int
    {
        $argument = $this->argument('email');
        if (! is_string($argument) || trim($argument) === '') {
            return self::INVALID;
        }
        $email = trim($argument);
        $grant = ! $this->option('revoke');

        return DB::transaction(function () use ($email, $grant): int {
            $user = User::query()->where('email', $email)->lockForUpdate()->first();
            if (! $user || ! hash_equals($user->email, $email) || ($grant && (! $user->hasVerifiedEmail() || ! $user->isSupportStaff()))) {
                $this->components->error('Indique uma conta verificada da equipa Facturac. Não foi concedido nenhum acesso.');

                return self::FAILURE;
            }
            if ($user->can_manage_wipay !== $grant) {
                $user->forceFill(['can_manage_wipay' => $grant])->save();
                activity('security')
                    ->event($grant ? 'wipay-access-granted' : 'wipay-access-revoked')
                    ->performedOn($user)
                    ->log('WiPay management permission updated');
            }
            $this->components->info($grant ? 'Gestão WiPay autorizada. A entrada requer autenticação multifactor.' : 'Gestão WiPay revogada.');

            return self::SUCCESS;
        });
    }
}
