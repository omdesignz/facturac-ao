<?php

namespace App\Actions;

use App\Models\User;
use App\Support\MobileRevision;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

final readonly class MobileAccount
{
    public function __construct(private MobileRevision $revision) {}

    /** @return array<string, mixed> */
    public function snapshot(User $user): array
    {
        $enabled = $user->hasEnabledTwoFactorAuthentication();
        $role = $user->workspaceMemberships()->where('workspace_id', $user->current_workspace_id)
            ->where('is_active', true)->first()?->role;

        return [
            'name' => $user->name,
            'email' => $user->email,
            'profile_version' => $this->profileVersion($user),
            'has_passkey' => $user->passkeys()->exists(),
            'two_factor' => [
                'enabled' => $enabled,
                'pending' => ! $enabled && filled($user->two_factor_secret),
                'required_for_role' => $role?->requiresMultiFactorAuthentication() ?? false,
                'version' => $this->factorVersion($user),
            ],
        ];
    }

    public function profileVersion(User $user): string
    {
        return $this->revision->for('account-profile', [$user->id, $user->name, $user->email]);
    }

    public function factorVersion(User $user): string
    {
        return $this->revision->for('account-factor', [$user->id, $user->two_factor_secret, $user->two_factor_confirmed_at, $user->two_factor_recovery_codes]);
    }

    /** @param callable(User, int):array<string,mixed> $action
     * @return array<string, mixed> */
    public function locked(User $caller, callable $action): array
    {
        /** @var mixed $token */
        $token = $caller->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken, 401);

        return DB::transaction(function () use ($caller, $token, $action): array {
            $user = User::query()->lockForUpdate()->findOrFail($caller->id);
            abort_unless($user->tokens()->whereKey($token->getKey())->lockForUpdate()->exists() &&
                $user->hasVerifiedEmail() && $user->password === $caller->password, 401);

            return $action($user, (int) $token->getKey());
        });
    }

    public function check(bool $valid): void
    {
        if (! $valid) {
            throw ValidationException::withMessages([
                'account' => ['A conta mudou. Actualize os dados antes de continuar.'],
            ]);
        }
    }
}
