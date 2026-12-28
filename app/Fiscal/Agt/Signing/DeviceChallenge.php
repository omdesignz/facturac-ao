<?php

namespace App\Fiscal\Agt\Signing;

use App\Fiscal\Agt\Support\CanonicalJson;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class DeviceChallenge
{
    public function __construct(private CanonicalJson $json, private DeviceSignature $device) {}

    public static function authorize(User $actor, LegalEntity $company): void
    {
        abort_unless($actor->current_workspace_id === $company->workspace_id && $actor->hasVerifiedEmail()
            && $actor->hasEnabledTwoFactorAuthentication() && Gate::forUser($actor)->allows('manageAgtConnection', $company)
            && ! session()->has((string) config('impersonation.session.impersonator'))
            && time() - (int) session('auth.password_confirmed_at', 0) < 600, 403);
    }

    /** @param array<string,mixed> $review
     * @return array<string,mixed>
     */
    public function start(array $review, LegalEntity $company, User $actor): array
    {
        self::authorize($actor, $company);
        $nonce = bin2hex(random_bytes(32));
        $message = $this->message($review, $nonce, $company, $actor);
        abort_unless(Cache::add('device-approval:'.$nonce, hash('sha256', $message), 180), 503);

        return [...$review, 'nonce' => $nonce, 'proof_input' => $message];
    }

    /** @param array<string,mixed> $review
     * @param  array<string,string>  $data
     */
    public function consume(array $review, LegalEntity $company, User $actor, string $public, #[\SensitiveParameter] array $data): void
    {
        self::authorize($actor, $company);
        $message = $this->message($review, $data['nonce'], $company, $actor);
        $key = 'device-approval:'.$data['nonce'];
        $stored = Cache::lock($key.':lock', 10)->get(fn () => Cache::pull($key));
        if (! is_string($stored) || ! hash_equals($stored, hash('sha256', $message))) {
            throw ValidationException::withMessages(['approval' => 'O pedido expirou ou os dados mudaram. Reveja os dados antes de aprovar novamente.']);
        }
        $this->device->verify($message, base64_decode($data['proof'], true) ?: '', $public);
    }

    /** @param array<string,mixed> $review */
    private function message(array $review, string $nonce, LegalEntity $company, User $actor): string
    {
        $scope = $this->json->encode([$review, $company->workspace_id, $company->id, $actor->id, session()->getId()]);

        return 'facturac.ao/agt/'.$review['purpose'].'/v1:'.$nonce.':'.hash('sha256',$scope);
    }
}
