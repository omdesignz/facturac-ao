<?php

namespace App\Http\Controllers;

use App\Actions\ManageWiPaySettings;
use App\Actions\VerifyWiPayCredentials;
use App\Http\Requests\ManageWiPayRequest;
use App\Http\Requests\VerifyWiPayCredentialsRequest;
use App\Models\WiPaySetting;
use App\PaymentEnvironment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class WiPaySettingController extends Controller
{
    public function edit(Request $request, WiPaySetting $setting): Response
    {
        Inertia::encryptHistory();

        return Inertia::render('Support/WiPay', [
            'gateway' => $this->state($setting),
            'canChange' => app()->isProduction() && $request->isSecure(),
        ]);
    }

    public function verify(VerifyWiPayCredentialsRequest $request, VerifyWiPayCredentials $verifier): JsonResponse
    {
        $verifier->execute($request->credentials());

        return response()->json(['verified' => true])->header('Cache-Control', 'private, no-store');
    }

    public function verifySandbox(VerifyWiPayCredentialsRequest $request, WiPaySetting $setting, VerifyWiPayCredentials $verifier): JsonResponse
    {
        $verifier->sandbox($setting, $request->integer('revision'));

        return response()->json(['verified' => true, 'environment' => PaymentEnvironment::Sandbox->value])
            ->header('Cache-Control', 'private, no-store');
    }

    public function update(ManageWiPayRequest $request, ManageWiPaySettings $settings): JsonResponse
    {
        $setting = $settings->execute($request->user(), $request->change());
        app()->forgetInstance(WiPaySetting::class);

        return response()->json($this->state($setting))->header('Cache-Control', 'private, no-store');
    }

    /** @return array<string, bool|int|string|null> */
    private function state(WiPaySetting $setting): array
    {
        $configuration = $setting->configuration();
        $pending = $setting->pending_credentials;

        return [
            'revision' => $setting->revision,
            'environment' => $configuration->environment?->value,
            'sandboxConfigured' => $configuration->isConfiguredSandbox(),
            'available' => $configuration->isAvailable()
                && ($configuration->environment !== PaymentEnvironment::Sandbox || ! app()->isProduction()),
            'activeId' => $setting->active_credentials !== null ? $this->masked($configuration->clientId) : null,
            'activatedAt' => $setting->activated_at?->toIso8601String(),
            'pausedAt' => $setting->paused_at?->toIso8601String(),
            'pendingId' => $pending !== null ? $this->masked($pending['client_id']) : null,
            'checkedAt' => $setting->pending_checked_at?->toIso8601String(),
        ];
    }

    private function masked(#[\SensitiveParameter] string $clientId): string
    {
        return 'wp_••••'.(strlen($clientId) > 10 ? substr($clientId, -4) : '');
    }
}
