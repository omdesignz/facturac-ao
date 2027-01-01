<?php

namespace App\Actions\Fortify;

use App\Exceptions\SocialIdentityConflictException;
use App\Models\GoogleSignInSetting;
use App\Models\SocialIdentity;
use App\Models\User;
use App\Models\WorkspaceInvitation;
use Illuminate\Auth\Events\Verified;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Socialite\Contracts\User as ProviderUser;

final class GoogleSignIn
{
    private const string CONFLICT = 'Esta identidade Google não corresponde à conta. Entre com o email e a palavra-passe da Facturac.';

    /** @return array{user:User,created:bool,challenged:bool} */
    public function begin(Request $request, #[\SensitiveParameter] ProviderUser $profile, int $version): array
    {
        $subject = trim((string) $profile->getId());
        $email = Str::lower(trim((string) $profile->getEmail()));
        $raw = method_exists($profile, 'getRaw') ? $profile->getRaw() : [];
        $verified = $raw['email_verified'] ?? $raw['verified_email'] ?? false;
        if ($subject === '' || strlen($subject) > 255 || ! filter_var($email, FILTER_VALIDATE_EMAIL)
            || ! filter_var($verified, FILTER_VALIDATE_BOOL)) {
            throw new SocialIdentityConflictException('A conta Google precisa de uma identidade válida e de um email verificado.');
        }

        $hosted = str_ends_with($email, '@gmail.com') || (is_string($raw['hd'] ?? null) && filled($raw['hd']));
        $name = Str::limit(trim((string) $profile->getName()) ?: Str::before($email, '@'), 255, '');

        [$user, $created, $challenged] = DB::transaction(function () use ($subject, $email, $hosted, $name, $version): array {
            $this->ensureCurrent($version);
            $identity = SocialIdentity::query()->where('provider', 'google')->where('provider_user_id', $subject)->first();
            $user = User::query()->when($identity !== null, fn ($query) => $query->whereKey($identity->user_id),
                fn ($query) => $query->where('email', $email))->lockForUpdate()->first();

            if ($identity === null && ! $hosted) {
                throw new SocialIdentityConflictException('Este email não é gerido pela Google. Entre ou crie conta com o seu email e uma palavra-passe.');
            }
            if ($user === null) {
                if ($identity !== null) {
                    throw new SocialIdentityConflictException(self::CONFLICT);
                }
                $user = User::query()->create(['name' => $name, 'email' => $email, 'password' => Hash::make(Str::random(64))]);
                $user->forceFill(['email_verified_at' => now()])->save();
                $this->bindIdentity($user, $subject, $email);

                return [$user, true, false];
            }

            $this->checkOwner($user, $subject, $email);
            if ($user->hasEnabledTwoFactorAuthentication()) {
                return [$user, false, true];
            }
            if ($user->isSupportStaff()) {
                throw new SocialIdentityConflictException('Entre com a palavra-passe e active a autenticação multifactor antes de usar a Google.');
            }
            $this->bindIdentity($user, $subject, $email);

            return [$user, false, false];
        });

        if ($challenged) {
            $request->session()->regenerate(true);
            $request->session()->put(['login.id' => $user->id, 'login.remember' => false]);
            TwoFactorAuthenticationChallenged::dispatch($user);
            $request->session()->put('login.google', [
                'user' => $user->id, 'subject' => $subject, 'email' => $email, 'version' => $version,
                'expires' => now()->addMinutes(5)->timestamp,
            ]);
        } elseif ($created) {
            event(new Verified($user));
        }

        return compact('user', 'created', 'challenged');
    }

    /** Fortify dispatches this after a valid code and before opening the session. */
    public function completeChallenge(User $user): void
    {
        $pending = session()->pull('login.google');
        if ($pending === null) {
            return;
        }

        try {
            DB::transaction(function () use ($user, $pending): void {
                if ($pending['user'] !== $user->id || $pending['expires'] <= now()->timestamp || WorkspaceInvitation::intended() !== null) {
                    throw new SocialIdentityConflictException(self::CONFLICT);
                }
                $this->ensureCurrent($pending['version']);
                $account = User::query()->lockForUpdate()->find($user->id);
                if (! $account || ! $account->hasEnabledTwoFactorAuthentication()) {
                    throw new SocialIdentityConflictException(self::CONFLICT);
                }
                $this->checkOwner($account, $pending['subject'], $pending['email']);
                $this->bindIdentity($account, $pending['subject'], $pending['email']);
                $this->recordLogin($account);
            });
        } catch (SocialIdentityConflictException|UniqueConstraintViolationException) {
            session()->forget(['login.id', 'login.remember']);
            throw new HttpResponseException(redirect()->route('login')->with('error', 'A entrada com Google expirou ou mudou. Volte a entrar.'));
        }
    }

    public function recordLogin(User $user): void
    {
        activity('authentication')->event('social-login')->causedBy($user)
            ->withProperties(['provider' => 'google'])->log('social login');
    }

    private function ensureCurrent(int $version): void
    {
        $current = GoogleSignInSetting::query()->sharedLock()->find(GoogleSignInSetting::PLATFORM);
        if (! $current || $current->login_version !== $version || ! $current->enabled()) {
            throw new SocialIdentityConflictException('A configuração da entrada com Google mudou. Volte a entrar.');
        }
    }

    private function checkOwner(User $user, string $subject, string $email): void
    {
        if (! $user->hasVerifiedEmail() || Str::lower($user->email) !== $email) {
            throw new SocialIdentityConflictException(self::CONFLICT);
        }
        if ($user->socialIdentities()->where('provider', 'google')->where('provider_user_id', '!=', $subject)->exists()) {
            throw new SocialIdentityConflictException('Esta conta já está ligada a outra identidade Google. Entre com a ligação existente.');
        }
    }

    private function bindIdentity(User $user, string $subject, string $email): void
    {
        $user->socialIdentities()->firstOrCreate(
            ['provider' => 'google', 'provider_user_id' => $subject],
            ['provider_email' => $email],
        );
    }
}
