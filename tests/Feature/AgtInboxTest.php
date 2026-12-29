<?php

use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Support\Facades\Http;

test('inbox requires login and a verified representative before a company can retrieve records', function (): void {
    Http::preventStrayRequests();
    Http::fake();
    $this->get(route('agt.inbox'))->assertRedirect(route('login'));
    $user = User::factory()->withWorkspace()->create();
    $company = LegalEntity::factory()->configured()->create(['workspace_id' => $user->current_workspace_id]);
    $this->actingAs($user)->postJson(route('agt.device.challenge', 'inbox'), [
        'company' => $company->public_id, 'direction' => 'BOTH', 'page' => 0, 'start' => '2026-01-01', 'end' => '2026-01-31',
    ])->assertRedirect(route('settings.security'));
    Http::assertNothingSent();
});
