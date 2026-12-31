<?php

namespace App\Fiscal\Agt\Signing;

use App\Fiscal\Agt\EstablishmentRepresentatives;
use App\Fiscal\Agt\Support\CanonicalJson;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class DeviceChallenge
{
    public function __construct(private CanonicalJson $json, private DeviceSignature $device, private DevicePasskey $passkeys) {}

    public static function authorize(User $actor, LegalEntity $company): void
    {
        self::authorizeAccount($actor, $company);
        abort_unless(time() - (int) session('auth.password_confirmed_at', 0) < 600, 403);
    }

    public static function authorizeAccount(User $actor, LegalEntity $company): void
    {
        abort_unless($actor->current_workspace_id === $company->workspace_id && $actor->hasVerifiedEmail()
            && $actor->hasEnabledTwoFactorAuthentication() && Gate::forUser($actor)->allows('manageAgtConnection', $company)
            && ! session()->has((string) config('impersonation.session.impersonator')), 403);
    }

    /** @param array<string,mixed> $review
     * @return array<string,mixed>
     */
    public function start(array $review, LegalEntity $company, User $actor, ?string $passkeyId = null): array
    {
        $review = $this->bindApproval($review, $company, $actor, $passkeyId);
        $nonce = bin2hex(random_bytes(32));
        $message = $this->message($review, $nonce, $company, $actor);
        abort_unless(Cache::add('device-approval:'.$nonce, hash('sha256', $message), 180), 503);

        return [...$review, 'nonce' => $nonce, 'proof_input' => $message];
    }

    /** @param array<string,mixed> $review
     * @param  array<string,mixed>  $data
     */
    public function consume(array $review, LegalEntity $company, User $actor, string $public, #[\SensitiveParameter] array $data): void
    {
        $review = $this->bindApproval($review, $company, $actor, $data['passkey_id'] ?? null);
        $message = $this->message($review, $data['nonce'], $company, $actor);
        $key = 'device-approval:'.$data['nonce'];
        $stored = Cache::lock($key.':lock', 10)->get(fn () => Cache::pull($key));
        if (! is_string($stored) || ! hash_equals($stored, hash('sha256', $message))) {
            throw ValidationException::withMessages(['approval' => 'O pedido expirou ou os dados mudaram. Reveja os dados antes de aprovar novamente.']);
        }
        $this->device->verify($message, base64_decode($data['proof'], true) ?: '', $public);
        if (isset($review['passkey'])) {
            abort_unless(hash_equals($review['passkey']['fingerprint'], hash('sha256', $public)), 403);
            $this->passkeys->confirm($actor, $message, $review['passkey']['credential'], $data['assertion']);
        }
    }

    /**
     * @param  array<string,mixed>  $review
     * @return array<string,mixed>
     */
    private function bindApproval(array $review, LegalEntity $company, User $actor, ?string $passkeyId): array
    {
        if ($passkeyId === null) {
            self::authorize($actor, $company);

            return $review;
        }

        self::authorizeAccount($actor, $company);
        abort_unless(in_array($review['purpose'], ['issue', 'status', 'simulation', 'series', 'inbox', 'detail'], true), 403);
        $review['passkey'] = $this->passkeys->selected($actor, $company, $passkeyId);

        return $review;
    }

    /** @param array<string,mixed> $review */
    private function message(array $review, string $nonce, LegalEntity $company, User $actor): string
    {
        if (in_array($review['purpose'], ['series', 'issue', 'simulation'], true)) {
            $review['authority'] = EstablishmentRepresentatives::authority($actor, $company);
        }
        $scope = $this->json->encode([$review, $company->workspace_id, $company->id, $actor->id, session()->getId()]);

        return 'facturac.ao/agt/'.$review['purpose'].'/v1:'.$nonce.':'.hash('sha256', $scope);
    }
}
