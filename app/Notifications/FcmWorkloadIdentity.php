<?php

namespace App\Notifications;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Google X.509 federation. The client key stays in memory and never goes into a request body. */
final class FcmWorkloadIdentity
{
    public static function selected(): bool
    {
        return filled(config('services.fcm.workload_provider')) || filled(config('services.fcm.workload_pem'));
    }

    public static function isConfigured(): bool
    {
        $provider = config('services.fcm.workload_provider');
        $identity = config('services.fcm.workload_pem');
        $email = config('services.fcm.client_email');

        return defined('CURLOPT_SSLCERT_BLOB') && defined('CURLOPT_SSLKEY_BLOB')
            && is_string($provider) && preg_match('~\A//iam\.googleapis\.com/projects/[1-9][0-9]+/locations/global/workloadIdentityPools/[a-z0-9-]{4,32}/providers/[a-z0-9-]{4,32}\z~', $provider) === 1
            && is_string($email) && preg_match('/\A[a-z][a-z0-9-]{4,28}[a-z0-9]@[a-z][a-z0-9-]+\.iam\.gserviceaccount\.com\z/', $email) === 1
            && is_string($identity) && str_contains($identity, '-----BEGIN CERTIFICATE-----')
            && str_contains($identity, '-----BEGIN PRIVATE KEY-----');
    }

    /** @return array{token: string, ttl: int} */
    public function issue(): array
    {
        if (! self::isConfigured()) {
            throw new RuntimeException('Firebase workload configuration is incomplete.');
        }

        $pem = trim(str_replace(["\r", '\n'], ['', "\n"], (string) config('services.fcm.workload_pem')));
        $pattern = '~\A(-----BEGIN CERTIFICATE-----\n([A-Za-z0-9+/=\n]+)-----END CERTIFICATE-----)\n(-----BEGIN PRIVATE KEY-----\n[A-Za-z0-9+/=\n]+-----END PRIVATE KEY-----)\z~';
        if (preg_match($pattern, $pem, $parts) !== 1 || ! openssl_x509_check_private_key($parts[1], $parts[3])) {
            throw new RuntimeException('Firebase workload certificate is invalid.');
        }

        // The subject token is the public certificate chain, encoded as an x5c array.
        $exchange = Http::withoutRedirecting()->connectTimeout(3)->timeout(8)
            ->withOptions(['curl' => [CURLOPT_SSLCERT_BLOB => $parts[1], CURLOPT_SSLKEY_BLOB => $parts[3]]])
            ->post('https://sts.mtls.googleapis.com/v1/token', [
                'audience' => config('services.fcm.workload_provider'),
                'grant_type' => 'urn:ietf:params:oauth:grant-type:token-exchange',
                'requested_token_type' => 'urn:ietf:params:oauth:token-type:access_token',
                'subject_token_type' => 'urn:ietf:params:oauth:token-type:mtls',
                'subject_token' => json_encode([str_replace("\n", '', $parts[2])], JSON_THROW_ON_ERROR),
                'scope' => 'https://www.googleapis.com/auth/iam',
            ]);
        $federated = $exchange->json('access_token');
        if (! $exchange->successful() || ! is_string($federated) || $federated === '') {
            throw new RuntimeException('Firebase workload exchange failed.');
        }

        $serviceAccount = config('services.fcm.client_email');
        $response = Http::withToken($federated)->withoutRedirecting()->connectTimeout(3)->timeout(8)
            ->post("https://iamcredentials.googleapis.com/v1/projects/-/serviceAccounts/{$serviceAccount}:generateAccessToken", [
                'scope' => ['https://www.googleapis.com/auth/firebase.messaging'],
                'lifetime' => '1800s',
            ]);
        $token = $response->json('accessToken');
        $expiry = $response->json('expireTime');
        $expiresAt = is_string($expiry) ? strtotime($expiry) : false;
        $ttl = $expiresAt !== false ? $expiresAt - now()->getTimestamp() : 0;
        if (! $response->successful() || ! is_string($token) || $token === '' || $ttl <= 60) {
            throw new RuntimeException('Firebase workload authorization failed.');
        }

        return ['token' => $token, 'ttl' => min(1740, $ttl - 60)];
    }
}
