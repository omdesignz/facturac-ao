<?php

namespace App\Http\Controllers;

use App\Actions\ManageGoogleSignIn;
use App\Http\Requests\ManageGoogleSignInRequest;
use App\Models\GoogleSignInSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

final class GoogleSignInSettingController extends Controller
{
    public function edit(Request $request): Response
    {
        Inertia::encryptHistory();

        return Inertia::render('Support/GoogleSignIn', [
            'settings' => $this->state(GoogleSignInSetting::platform()),
            'callbackUrl' => GoogleSignInSetting::callbackUrl(),
            'canChange' => app()->isProduction() && $request->isSecure(),
        ]);
    }

    public function update(ManageGoogleSignInRequest $request, ManageGoogleSignIn $action): JsonResponse
    {
        $settings = $action->execute($request->user(), $request->change());

        return response()->json($this->state($settings))->header('Cache-Control', 'private, no-store');
    }

    /** @return array<string, bool|int|string|null> */
    private function state(GoogleSignInSetting $setting): array
    {
        $active = $setting->activePair();
        $pending = $setting->pendingPair();

        return [
            'revision' => $setting->revision,
            'enabled' => $setting->paused_at === null && $active !== null,
            'paused' => $setting->paused_at !== null,
            'activeId' => $active === null ? null : $this->mask($active['client_id']),
            'activeError' => $setting->isManaged() && $active === null,
            'server' => ! $setting->isManaged() && $active !== null,
            'activatedAt' => $setting->activated_at?->toIso8601String(),
            'pendingId' => $pending === null ? null : $this->mask($pending['client_id']),
            'pendingError' => $setting->getRawOriginal('pending_credentials') !== null && $pending === null,
        ];
    }

    private function mask(#[\SensitiveParameter] string $id): string
    {
        $prefix = Str::before($id, '.apps.googleusercontent.com');

        return '••••'.(strlen($prefix) > 8 ? substr($prefix, -6) : '');
    }
}
