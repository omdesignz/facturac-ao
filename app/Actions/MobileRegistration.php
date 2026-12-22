<?php

namespace App\Actions;

use App\Models\User;
use App\Notifications\MobileRegistrationCode;
use Closure;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class MobileRegistration
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(private readonly CreatesNewUsers $creator) {}

    public function sendCode(string $email): string
    {
        if (app()->isProduction() && in_array(config('mail.default'), ['log', 'array'], true)) {
            abort(503);
        }

        $challenge = Str::random(64);
        $code = (string) random_int(10000000, 99999999);
        $key = $this->codeKey($email);
        $id = hash('sha256', $challenge);
        $expires = now()->addMinutes(MobileRegistrationCode::LIFETIME_MINUTES);
        $record = ['id' => $id, 'code' => Hash::make($code), 'attempts' => 0, 'expires' => $expires->getTimestamp()];

        $this->locked($key, function () use ($key, $record, $expires): void {
            abort_unless(Cache::put($key, $record, $expires), 503);
        });

        Notification::route('mail', $email)->notify(new MobileRegistrationCode($code, $key, $id));

        return $challenge;
    }

    /** Only the person who proved mailbox ownership learns whether it already has an account. */
    public function verify(string $email, string $challenge, string $code): ?string
    {
        $key = $this->codeKey($email);

        return $this->locked($key, function () use ($key, $challenge, $code, $email): ?string {
            $record = Cache::get($key);
            if (! is_array($record) || $record['expires'] <= now()->getTimestamp()
                || ! hash_equals($record['id'], hash('sha256', $challenge))) {
                throw $this->expiredCode();
            }

            if (! Hash::check($code, $record['code'])) {
                $remaining = $record['expires'] - now()->getTimestamp();
                if (++$record['attempts'] >= self::MAX_ATTEMPTS || $remaining < 1) {
                    Cache::forget($key);
                    throw $this->expiredCode();
                }

                abort_unless(Cache::put($key, $record, $remaining), 503);
                throw ValidationException::withMessages(['code' => 'O código não está certo. Confirme os oito dígitos.']);
            }

            abort_unless(Cache::forget($key), 503);
            if (User::query()->where('email', $email)->exists()) {
                return null;
            }

            $ticket = Str::random(64);
            abort_unless(Cache::put($this->ticketKey($email, $ticket), true, now()->addMinutes(15)), 503);

            return $ticket;
        });
    }

    /**
     * A ticket can only create a new account for its original address. The
     * device still uses the normal mobile sign-in endpoint for a session.
     *
     * @param  array<string, string>  $input
     */
    public function create(string $ticket, array $input): void
    {
        $key = $this->ticketKey($input['email'], $ticket);
        $user = $this->locked($key, function () use ($key, $input): User {
            if (Cache::get($key) !== true) {
                throw ValidationException::withMessages(['ticket' => 'Confirme novamente o seu e-mail para continuar.']);
            }

            return DB::transaction(function () use ($input, $key): User {
                /** @var User $user */
                $user = $this->creator->create($input);
                abort_unless($user->markEmailAsVerified(), 503);
                abort_unless(Cache::forget($key), 503);

                return $user;
            });
        });

        event(new Registered($user));
        event(new Verified($user));
    }

    private function codeKey(string $email): string
    {
        return 'mobile-registration:code:'.hash('sha256', $email);
    }

    private function ticketKey(string $email, string $ticket): string
    {
        return 'mobile-registration:ticket:'.hash('sha256', $email."\0".$ticket);
    }

    private function expiredCode(): ValidationException
    {
        return ValidationException::withMessages(['challenge' => 'Este código já não é válido. Peça outro para continuar.']);
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $action
     * @return TResult
     */
    private function locked(string $key, Closure $action): mixed
    {
        try {
            return Cache::lock($key.':lock', 30)->block(2, $action);
        } catch (LockTimeoutException) {
            abort(429);
        }
    }
}
