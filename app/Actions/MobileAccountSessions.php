<?php

namespace App\Actions;

use App\Http\ActiveSessions;
use App\Models\User;
use App\Support\MobileRevision;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

final readonly class MobileAccountSessions
{
    public function __construct(private ActiveSessions $sessions, private MobileRevision $revision) {}

    /** @return array<string, mixed> */
    public function list(User $user, int $current): array
    {
        $tokens = $user->tokens()
            ->whereJsonContains('abilities', SignInMobileDevice::TOKEN_ABILITY)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByRaw('case when id = ? then 0 else 1 end', [$current])
            ->latest('last_used_at')->limit(51)->get();
        $sessions = $this->sessions->forUser($user, '');

        return [
            'mobile' => $tokens->take(50)->map(fn (PersonalAccessToken $token): array => [
                'id' => (string) $token->getKey(),
                'device_name' => $token->name,
                'current' => $token->getKey() === $current,
                'last_used_at' => $token->last_used_at?->toIso8601String(),
                'expires_at' => $token->expires_at?->toIso8601String(),
            ])->all(),
            'mobile_has_more' => $tokens->count() > 50,
            'web' => array_map(fn (array $row): array => [
                'id' => $this->webId($user, $row['id']),
                'browser' => $row['browser'],
                'platform' => $row['platform'],
                'ip_address' => $row['ip_address'],
                'last_active_at' => $row['last_active_at'],
            ], $sessions),
            'web_supported' => $this->webSupported(),
            'web_has_more' => count($sessions) === 50 && $this->web($user)->count() > 50,
        ];
    }

    public function end(User $user, int $current, string $kind, string $id): void
    {
        if ($kind === 'mobile') {
            abort_unless(ctype_digit($id) && (int) $id !== $current, 422);
            $user->tokens()->whereJsonContains('abilities', SignInMobileDevice::TOKEN_ABILITY)->whereKey($id)->delete();
        } else {
            abort_unless($kind === 'web' && $this->webSupported(), 404);
            foreach ($this->web($user)->select('id')->cursor() as $row) {
                if (hash_equals($this->webId($user, $row->id), $id)) {
                    $this->web($user)->where('id', $row->id)->delete();
                    // A remembered browser must not immediately sign itself in again.
                    $user->setRememberToken(Str::random(60));
                    $user->saveQuietly();
                    break;
                }
            }
        }
        activity('security')->causedBy($user)->event('account-session-revoked')
            ->withProperties(['kind' => $kind])->log('device signed out');
    }

    /** Keep the requesting mobile session only when the screen explicitly promises to do so. */
    public function endAll(User $user, ?int $except = null): void
    {
        $user->tokens()->whereJsonContains('abilities', SignInMobileDevice::TOKEN_ABILITY)
            ->when($except !== null, fn ($query) => $query->where('id', '<>', $except))->delete();
        if ($this->webSupported()) {
            $this->web($user)->delete();
        }
        $user->setRememberToken(Str::random(60));
        $user->saveQuietly();
        activity('security')->causedBy($user)->event('account-sessions-revoked')
            ->withProperties(['kept_current' => $except !== null])->log('devices signed out');
    }

    private function webId(User $user, string $id): string
    {
        return $this->revision->for('account-session', [$user->id, $id]);
    }

    private function webSupported(): bool
    {
        return config('session.driver') === 'database';
    }

    private function web(User $user): Builder
    {
        return DB::table(config('session.table', 'sessions'))->where('user_id', $user->id);
    }
}
