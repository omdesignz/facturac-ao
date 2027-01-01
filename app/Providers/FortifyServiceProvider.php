<?php

namespace App\Providers;

use App\Actions\CompanyProfileReminders;
use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\GenerateWebPasskeyOptions;
use App\Actions\Fortify\GoogleSignIn;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\ResolveAndroidPasskeyAssociation;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Models\GoogleSignInSetting;
use App\Models\User;
use App\Models\WorkspaceInvitation;
use App\Notifications\WelcomeToFacturac;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(GenerateRegistrationOptions::class, GenerateWebPasskeyOptions::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(ResolveAndroidPasskeyAssociation $androidAssociation): void
    {
        config(['passkeys.allowed_origins' => array_values(array_unique([
            ...config('fortify.passkeys.allowed_origins', [config('app.url')]),
            ...$androidAssociation->origins(),
        ]))]);

        VerifyEmail::toMailUsing(fn (User $notifiable, string $url): MailMessage => (new MailMessage)
            ->subject('Confirme o seu email — facturac.ao')
            ->greeting('Confirme o seu email')
            ->line('Confirme este endereço para continuar a configurar a sua conta.')
            ->action('Confirmar o meu email', $url)
            ->line('Esta ligação é válida durante '.config('auth.verification.expire', 60).' minutos.')
            ->line('Se não criou esta conta, pode ignorar este email.'));

        ResetPassword::toMailUsing(fn (User $notifiable, string $token): MailMessage => (new MailMessage)
            ->subject('Repor a palavra-passe — facturac.ao')
            ->greeting('Vamos recuperar o acesso à sua conta')
            ->line('Recebemos um pedido para repor a palavra-passe da sua conta no facturac.ao.')
            ->action('Repor a palavra-passe', route('password.reset', [
                'token' => $token,
                'email' => $notifiable->getEmailForPasswordReset(),
            ]))
            ->line('Esta ligação é válida durante '.config('auth.passwords.'.config('auth.defaults.passwords').'.expire').' minutos.')
            ->line('Se não fez este pedido, ignore este email. A sua palavra-passe continuará igual.'));

        Event::listen(Verified::class, function (Verified $event): void {
            if ($event->user instanceof User) {
                CompanyProfileReminders::verified($event->user);
                $event->user->notify(new WelcomeToFacturac);
            }
        });

        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::redirectUserForTwoFactorAuthenticationUsing(RedirectIfTwoFactorAuthenticatable::class);

        Event::listen(TwoFactorAuthenticationChallenged::class, static function (): void {
            session()->forget('login.google');
        });
        Event::listen(ValidTwoFactorAuthenticationCodeProvided::class, static function (ValidTwoFactorAuthenticationCodeProvided $event): void {
            app(GoogleSignIn::class)->completeChallenge($event->user);
        });
        Event::listen(Login::class, static function (Login $event): void {
            if ($event->guard === 'web') {
                session()->forget(['login.google', 'google.flow']);
            }
        });

        Gate::define('manage-google-sign-in', static fn (User $user): Response => $user->canManageGoogleSignIn()
            && ! session()->has((string) config('impersonation.session.impersonator'))
            && ! session()->has((string) config('impersonation.session.record'))
            ? Response::allow()
            : Response::denyAsNotFound());

        Fortify::loginView(fn () => Inertia::render('Auth/Login', [
            'canResetPassword' => true,
            'invitation' => WorkspaceInvitation::intended(),
            'googleEnabled' => WorkspaceInvitation::intended() === null && GoogleSignInSetting::available(),
        ]));
        Fortify::registerView(fn () => Inertia::render('Auth/Register', [
            'canRequestReminder' => WorkspaceInvitation::intended() === null && config()->boolean('notifications.profile_reminder'),
            'invitation' => WorkspaceInvitation::intended(),
            'googleEnabled' => WorkspaceInvitation::intended() === null && GoogleSignInSetting::available(),
        ]));
        Fortify::requestPasswordResetLinkView(fn () => Inertia::render('Auth/ForgotPassword'));
        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('Auth/ResetPassword', [
            'email' => $request->string('email')->toString(),
            'token' => $request->route('token'),
        ]));
        Fortify::verifyEmailView(fn () => Inertia::render('Auth/VerifyEmail'));
        Fortify::confirmPasswordView(fn (Request $request) => Inertia::render('Auth/ConfirmPassword', [
            'googleLinked' => $request->user()->socialIdentities()->where('provider', 'google')->exists(),
        ]));
        Fortify::twoFactorChallengeView(fn () => Inertia::render('Auth/TwoFactorChallenge'));

        RateLimiter::for('mobile-registration-mail', function (Request $request): array {
            $input = $request->input('email');
            $email = is_string($input) ? Str::lower(trim($input)) : '';
            $mailbox = hash('sha256', $email);

            return [
                Limit::perMinute(15)->by('ip:'.$request->ip()),
                Limit::perHour(120)->by('hour:'.$request->ip()),
                Limit::perMinute(1)->by('address:'.$mailbox),
                Limit::perHour(5)->by('address-hour:'.$mailbox),
            ];
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });
    }
}
