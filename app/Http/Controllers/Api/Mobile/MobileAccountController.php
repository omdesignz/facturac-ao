<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Actions\MobileAccount;
use App\Actions\MobileAccountSessions;
use App\Http\Requests\MobileTwoFactorRequest;
use App\Http\Requests\UpdateMobilePasswordRequest;
use App\Http\Requests\UpdateMobileProfileRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Fortify;
use Throwable;

final readonly class MobileAccountController
{
    public function __construct(private MobileAccount $account, private MobileAccountSessions $sessions) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->account->snapshot($request->user())]);
    }

    public function profile(UpdateMobileProfileRequest $request): JsonResponse
    {
        $notify = null;
        $result = $this->account->locked($request->user(), function (User $user) use ($request, &$notify): array {
            $this->account->check(hash_equals($this->account->profileVersion($user), $request->validated('expected_profile_version')));
            $changed = $user->email !== $request->validated('email');
            $user->fill($request->safe()->only(['name', 'email']));
            if ($changed) {
                $user->email_verified_at = null;
            }
            $user->save();
            if ($changed) {
                $this->sessions->endAll($user);
                $notify = $user;
            }

            return [...$this->account->snapshot($user), 'requires_sign_in' => $changed];
        });
        if ($notify instanceof User) {
            try {
                $notify->sendEmailVerificationNotification();
                $result['verification_sent'] = true;
            } catch (Throwable $exception) {
                report($exception);
                $result['verification_sent'] = false;
            }
        }

        return response()->json(['data' => $result]);
    }

    public function password(UpdateMobilePasswordRequest $request): JsonResponse
    {
        $password = Hash::make($request->validated('new_password'));
        $result = $this->account->locked($request->user(), function (User $user) use ($password): array {
            $user->forceFill(['password' => $password])->save();
            $this->sessions->endAll($user);

            return ['requires_sign_in' => true];
        });

        return response()->json(['data' => $result]);
    }

    public function twoFactor(MobileTwoFactorRequest $request): JsonResponse
    {
        $result = $this->account->locked($request->user(), function (User $user, int $current) use ($request): array {
            $this->account->check(hash_equals($this->account->factorVersion($user), $request->validated('expected_version')));
            $active = $user->hasEnabledTwoFactorAuthentication();
            $pending = ! $active && filled($user->two_factor_secret);
            $extra = [];
            switch ($request->route()->getName()) {
                case 'mobile.v1.account.two-factor.setup':
                    $this->account->check(! $active && Fortify::confirmsTwoFactorAuthentication());
                    app(EnableTwoFactorAuthentication::class)($user);
                    $extra['setup'] = [
                        'secret' => Fortify::currentEncrypter()->decrypt($user->two_factor_secret),
                        'uri' => $user->twoFactorQrCodeUrl(),
                    ];
                    break;
                case 'mobile.v1.account.two-factor.confirm':
                    $this->account->check($pending);
                    app(ConfirmTwoFactorAuthentication::class)($user, $request->validated('code'));
                    $this->sessions->endAll($user, $current);
                    $extra['recovery_codes'] = array_values($user->recoveryCodes());
                    break;
                case 'mobile.v1.account.two-factor.disable':
                    $this->account->check($active || $pending);
                    app(DisableTwoFactorAuthentication::class)($user);
                    if ($active) {
                        $this->sessions->endAll($user, $current);
                    }
                    break;
                case 'mobile.v1.account.two-factor.codes':
                case 'mobile.v1.account.two-factor.regenerate':
                    $this->account->check($active);
                    if ($request->routeIs('mobile.v1.account.two-factor.regenerate')) {
                        app(GenerateNewRecoveryCodes::class)($user);
                    }
                    $extra['recovery_codes'] = array_values($user->recoveryCodes());
                    break;
                default:
                    abort(404);
            }

            return [...$this->account->snapshot($user), ...$extra];
        });

        return response()->json(['data' => $result]);
    }
}
