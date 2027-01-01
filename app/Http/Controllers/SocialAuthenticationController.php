<?php

namespace App\Http\Controllers;

use App\Actions\CompanyProfileReminders;
use App\Actions\Fortify\GoogleSignIn;
use App\Exceptions\SocialIdentityConflictException;
use App\Models\GoogleSignInSetting;
use App\Models\WorkspaceInvitation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Throwable;

class SocialAuthenticationController extends Controller
{
    public function redirect(Request $request): RedirectResponse
    {
        abort_if(WorkspaceInvitation::intended() !== null, 404);
        $setting = GoogleSignInSetting::platform();
        $provider = $setting->provider();
        $request->session()->put('google.flow', [
            'version' => $setting->login_version,
            'expires' => now()->addMinutes(10)->timestamp,
        ]);

        return $this->privateRedirect($provider->redirect());
    }

    public function callback(Request $request, GoogleSignIn $google): RedirectResponse
    {
        $flow = $request->session()->pull('google.flow');
        $setting = GoogleSignInSetting::platform();
        abort_unless($setting->enabled() && WorkspaceInvitation::intended() === null, 404);

        if (! is_array($flow) || $flow['version'] !== $setting->login_version || $flow['expires'] <= now()->timestamp || $request->has('error')) {
            $request->session()->forget('state');

            return $this->failure('O pedido de entrada com Google expirou ou foi cancelado. Tente novamente.');
        }

        try {
            $profile = $setting->provider()->user();
        } catch (Throwable $exception) {
            Log::warning('Google social authentication failed.', ['exception_type' => $exception::class]);

            return $this->failure('Não foi possível concluir a entrada com Google. Tente novamente.');
        }

        $request->session()->forget(['auth.password_confirmed_at', 'login.id', 'login.remember', 'login.google']);

        try {
            $result = $google->begin($request, $profile, $setting->login_version);
        } catch (SocialIdentityConflictException $exception) {
            return $this->failure($exception->getMessage());
        } catch (UniqueConstraintViolationException) {
            return $this->failure('A conta mudou durante a entrada. Volte a entrar.');
        }

        if ($result['challenged']) {
            return $this->privateRedirect(redirect()->route('two-factor.login'));
        }

        $user = $result['user'];
        Auth::login($user);
        $request->session()->regenerate(true);

        if ($result['created'] && config()->boolean('notifications.profile_reminder')) {
            $request->session()->put(CompanyProfileReminders::GOOGLE_REGISTRATION, $user->id);
        }

        $google->recordLogin($user);

        return $this->privateRedirect($result['created']
            ? redirect()->route('workspace.setup')
            : redirect()->intended(route('dashboard')));
    }

    private function failure(string $message): RedirectResponse
    {
        return $this->privateRedirect(redirect()->route('login')->with('error', $message));
    }

    private function privateRedirect(RedirectResponse $response): RedirectResponse
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
