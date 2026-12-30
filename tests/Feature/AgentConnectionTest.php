<?php

use App\Fiscal\Agents\AgentAuthorization;
use App\Models\AgentClient;
use App\Models\AgentConnection;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config(['app.url' => 'https://facturac.test', 'inertia.ssr.enabled' => false, 'integrations.agents_enabled' => true]);
    $this->callback = 'https://chatgpt.com/connector_platform_oauth_redirect';
    $this->client = AgentClient::factory()->create(['name' => 'ChatGPT', 'redirect_uris' => [$this->callback]]);
    $this->owner = User::factory()->withWorkspace()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('agent-test'), 'two_factor_confirmed_at' => now(),
    ]);
    $this->company = LegalEntity::factory()->configured()->create(['workspace_id' => $this->owner->current_workspace_id]);
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time(), config('work_session.started_at_key') => time()]);
    $this->verifier = Str::random(64);
    $this->params = [
        'client_id' => $this->client->public_id, 'redirect_uri' => $this->callback, 'response_type' => 'code', 'scope' => 'mcp:use',
        'resource' => AgentAuthorization::resource(), 'state' => 'test-state-'.Str::random(20), 'code_challenge_method' => 'S256',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '='),
    ];
    $this->begin = function (array $changes = []): string {
        $response = $this->get(route('agents.consent', [...$this->params, ...$changes]))->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Frame-Options', 'DENY')
            ->assertInertia(fn (Assert $page) => $page->component('Settings/AgentConsent', false)
                ->where('company.nif', $this->company->tax_identification_number)->has('options', 14));

        return $response->inertiaProps('challenge');
    };
    $this->allow = function (array $data = [], array $changes = []): array {
        $challenge = ($this->begin)($changes);
        $redirect = $this->post(route('agents.decide'), [
            'challenge' => $challenge, 'decision' => 'allow', 'abilities' => ['company_profile'], 'days' => 30, ...$data,
        ])->assertStatus(303)->headers->get('Location');
        expect($redirect)->toStartWith(($changes['redirect_uri'] ?? $this->callback).'?');
        parse_str(parse_url($redirect, PHP_URL_QUERY), $query);
        expect($query['iss'])->toBe(AgentAuthorization::issuer())->and($query['state'])->toBe($this->params['state']);

        return $query;
    };
    $this->exchange = fn (string $code, array $changes = [], array $headers = []) => $this->post(route('agents.oauth.token'), [
        'client_id' => $this->client->public_id, 'redirect_uri' => $this->callback, 'grant_type' => 'authorization_code',
        'code' => $code, 'code_verifier' => $this->verifier, 'resource' => AgentAuthorization::resource(), ...$changes,
    ], ['Content-Type' => 'application/x-www-form-urlencoded', ...$headers]);
    $this->refresh = fn (string $token, array $changes = []) => $this->post(route('agents.oauth.token'), [
        'client_id' => $this->client->public_id, 'grant_type' => 'refresh_token', 'refresh_token' => $token, 'resource' => AgentAuthorization::resource(), ...$changes,
    ], ['Content-Type' => 'application/x-www-form-urlencoded']);
    $this->listTools = fn (string $token) => $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => 'Bearer '.$token]);
});

test('protected transport advertises issuer discovery, ignores cookies and only offers PKCE', function (): void {
    $this->postJson('/mcp', [])->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="https://facturac.test/.well-known/oauth-protected-resource/mcp", scope="mcp:use"');
    foreach (['/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/mcp'] as $url) {
        $this->getJson($url)->assertOk()->assertJsonPath('resource', 'https://facturac.test/mcp')->assertJsonPath('authorization_servers.0', 'https://facturac.test');
    }
    $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->assertJsonPath('code_challenge_methods_supported', ['S256'])
        ->assertJsonPath('registration_endpoint', 'https://facturac.test/oauth/register')
        ->assertJsonPath('authorization_response_iss_parameter_supported', true);
    $this->postJson('/mcp?access_token=fake', [])->assertBadRequest();
    config(['integrations.agents_enabled' => false]);
    $this->getJson('/.well-known/oauth-authorization-server')->assertNotFound();
    $this->postJson('/mcp', [])->assertNotFound();
});

test('client registration labels real destinations and never trusts a caller supplied identity', function (): void {
    foreach ([$this->callback => 'ChatGPT', 'https://claude.ai/api/mcp/auth_callback' => 'Claude', 'http://127.0.0.1:8080/callback' => 'Aplicação local', 'https://agent.example.test/callback' => 'agent.example.test'] as $uri => $name) {
        $this->postJson('/oauth/register', ['redirect_uris' => [$uri], 'client_name' => 'ChatGPT', 'token_endpoint_auth_method' => 'none'])
            ->assertCreated()->assertJsonPath('client_name', $name)->assertJsonMissingPath('client_secret');
    }
    foreach (['http://agent.example.test/callback', 'javascript:alert(1)', 'https://claude.ai@evil.example/callback', 'https://chatgpt.com/redirect', 'https://agent.example.test/callback#fragment', 'https://a.example/cb?x=1', 'https://agent.example/../x', 'http://localhost:85000/cb'] as $uri) {
        $this->postJson('/oauth/register', ['redirect_uris' => [$uri]])->assertBadRequest();
    }
    $this->postJson('/oauth/register', ['redirect_uris' => [$this->callback, 'https://agent.example.test/callback']])->assertBadRequest();
    Http::assertNothingSent();
});

test('a consent is tied to one callback, account and company and cannot be submitted twice', function (): void {
    $nonce = ($this->begin)();
    $data = ['challenge' => $nonce, 'decision' => 'allow', 'abilities' => ['sales_summary'], 'days' => 7];
    $this->post('/oauth/authorize', $data)->assertStatus(303);
    $this->post('/oauth/authorize', $data)->assertStatus(419);
    $connection = AgentConnection::sole();
    expect($connection->abilities)->toBe(['sales_summary'])->and($connection->user_id)->toBe($this->owner->id)
        ->and($connection->connected_at)->toBeNull()->and($connection->legal_entity_id)->toBe($this->company->id);
    $this->assertDatabaseCount('agent_credentials', 1);
});

test('denial hands no code to the agent and preserves response issuer and state', function (): void {
    $response = ($this->allow)(['decision' => 'deny']);
    expect($response['error'])->toBe('access_denied')->and($response)->not->toHaveKey('code');
    $this->assertDatabaseCount('agent_connections', 0);
});

test('authorization refuses unknown callbacks, resources, scopes, weak challenges and impersonation', function (): void {
    foreach ([['code_challenge_method' => 'plain'], ['code_challenge' => 'bad'], ['state' => ''], ['scope' => 'everything'], ['redirect_uri' => 'https://agent.example/callback'], ['resource' => 'https://other.example/mcp'], ['response_type' => 'token']] as $changes) {
        $this->get(route('agents.consent', [...$this->params, ...$changes]))->assertBadRequest()->assertHeaderMissing('Location');
    }
    $this->withSession([config('impersonation.session.impersonator') => 77])->get(route('agents.consent', $this->params))->assertForbidden();
    $this->assertDatabaseCount('agent_connections', 0);
});

test('codes have a unique verifier and refresh rotation detects replay and revokes the family', function (): void {
    $code = ($this->allow)()['code'];
    foreach ([['code_verifier' => Str::random(64)], ['resource' => 'https://other.example.test'], ['client_id' => AgentClient::factory()->create()->public_id], ['redirect_uri' => 'https://claude.ai/api/mcp/auth_callback']] as $changes) {
        ($this->exchange)($code, $changes)->assertBadRequest();
    }
    $tokens = ($this->exchange)($code)->assertOk()->assertJsonPath('token_type', 'Bearer')->json();
    ($this->exchange)($code)->assertBadRequest();
    expect($tokens['access_token'])->toStartWith('fcmcp_')
        ->and(json_encode(DB::table('agent_credentials')->get()))->not->toContain($tokens['access_token'], $tokens['refresh_token'], $code);
    ($this->listTools)($tokens['access_token'])->assertOk()->assertJsonPath('result.tools.0.name', 'company_profile');
    $rotated = ($this->refresh)($tokens['refresh_token'])->assertOk()->json();
    ($this->listTools)($tokens['access_token'])->assertUnauthorized();
    ($this->listTools)($rotated['access_token'])->assertOk();
    ($this->refresh)($tokens['refresh_token'])->assertBadRequest();
    ($this->listTools)($rotated['access_token'])->assertUnauthorized();
    ($this->refresh)($rotated['refresh_token'])->assertBadRequest();
    expect(AgentConnection::sole()->revoked_at)->not->toBeNull();
    Http::assertNothingSent();
});

test('registration, consent and PKCE work for public and confidential agent clients', function (string $callback, string $method): void {
    $metadata = $this->postJson('/oauth/register', [
        'client_name' => 'Demo', 'redirect_uris' => [$callback],
        'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'],
        'token_endpoint_auth_method' => $method,
    ])->assertCreated()->assertJsonPath('token_endpoint_auth_method', $method)->json();
    $fields = ['client_id' => $metadata['client_id'], 'redirect_uri' => $callback];
    $code = ($this->allow)(['trust_callback' => true, 'days' => 7, 'abilities' => ['find_customers', 'find_catalogue_items', 'prepare_quote']],
        [...$fields, 'scope' => 'mcp:use offline_access'])['code'];
    $headers = [];
    if ($method !== 'none') {
        expect(AgentClient::query()->where('public_id', $metadata['client_id'])->sole()->secret_hash)
            ->not->toBe($metadata['client_secret']);
        ($this->exchange)($code, $fields)->assertBadRequest();
        if ($method === 'client_secret_basic') {
            $headers = ['Authorization' => 'Basic '.base64_encode($metadata['client_id'].':'.$metadata['client_secret'])];
        } else {
            $fields['client_secret'] = $metadata['client_secret'];
        }
    }
    $token = ($this->exchange)($code, $fields, $headers)->assertOk()->json('access_token');
    $tools = ($this->listTools)($token)->assertOk()->json('result.tools');
    expect(array_column($tools, 'name'))->toEqualCanonicalizing(['find_customers', 'find_catalogue_items', 'prepare_quote']);
    expect(AgentConnection::sole()->expires_at->isBetween(now()->addDays(7)->subSeconds(15), now()->addDays(7)))->toBeTrue();
    Http::assertNothingSent();
})->with([
    ['https://claude.ai/api/mcp/auth_callback', 'client_secret_post'],
    ['https://chatgpt.com/connector/oauth/xyz_12', 'client_secret_basic'],
    ['http://127.0.0.1:8137/cb', 'none'],
    ['https://agent.example.test/callback', 'none'],
]);

test('direct drafts are never granted by a general approval or by a dependency alone', function (): void {
    $data = ['challenge' => ($this->begin)(), 'decision' => 'allow', 'days' => 30, 'abilities' => ['create_quote_draft']];
    $this->post('/oauth/authorize', $data)->assertSessionHasErrors('allow_drafts');
    $data['allow_drafts'] = true;
    $this->post('/oauth/authorize', $data)->assertSessionHasErrors('abilities');
    $this->post('/oauth/authorize', [...$data, 'abilities' => []])->assertSessionHasErrors('abilities');
    $this->post('/oauth/authorize', [...$data, 'abilities' => ['issue_invoice']])->assertSessionHasErrors('abilities.0');
    $this->assertDatabaseCount('agent_connections', 0);
    $this->post('/oauth/authorize', [...$data, 'abilities' => ['find_customers', 'find_catalogue_items', 'create_quote_draft']], ['X-Inertia' => 'true'])
        ->assertStatus(409)->assertHeader('X-Inertia-Location');
    expect(AgentConnection::sole()->abilities)->toContain('create_quote_draft');
});

test('unrecognised destinations need an independent confirmation and fresh proof of identity', function (): void {
    $callback = 'https://agent.example.test/return';
    $this->client->update(['name' => 'agent.example.test', 'redirect_uris' => [$callback]]);
    $data = ['decision' => 'allow', 'days' => 90, 'abilities' => ['company_profile'], 'challenge' => ($this->begin)(['redirect_uri' => $callback])];
    $this->post('/oauth/authorize', $data)->assertSessionHasErrors('trust_callback');
    $this->withSession(['auth.password_confirmed_at' => time() - 310])->get(route('agents.consent', [...$this->params, 'redirect_uri' => $callback]))->assertRedirect(route('password.confirm'));
    $this->assertDatabaseCount('agent_connections', 0);
});

test('a different fiscal identity cannot complete a previous consent', function (): void {
    $nonce = ($this->begin)();
    $this->company->update(['tax_identification_number' => '5001000002']);
    $this->post('/oauth/authorize', ['challenge' => $nonce, 'decision' => 'allow', 'days' => 30, 'abilities' => ['company_profile']])->assertForbidden();
    $this->assertDatabaseCount('agent_connections', 0);
});

test('provider metadata is restricted to fixed public endpoints and authorises only supported public clients', function (string $url, string $callback, string $provider): void {
    Http::fake([$url => Http::response([
        'client_id' => $url, 'client_name' => 'untrusted name', 'redirect_uris' => [$callback],
        'grant_types' => ['authorization_code', 'refresh_token', 'urn:ietf:params:oauth:grant-type:jwt-bearer'],
        ...($provider === 'ChatGPT' ? ['token_endpoint_auth_method' => 'private_key_jwt', 'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt']] : ['token_endpoint_auth_method' => 'none']),
    ], 200, ['Cache-Control' => 'public, max-age=300'])]);
    $this->get('/.well-known/oauth-authorization-server')->assertJsonPath('client_id_metadata_document_supported', true);
    $fields = ['client_id' => $url, 'redirect_uri' => $callback];
    $code = ($this->allow)([], $fields)['code'];
    $client = AgentClient::where('metadata_url', $url)->sole();
    expect($client->name)->toBe($provider);
    ($this->exchange)($code, [...$fields, 'client_id' => $client->public_id])->assertBadRequest();
    $token = ($this->exchange)($code, $fields)->assertOk()->json();
    ($this->listTools)($token['access_token'])->assertOk()->assertJsonCount(1, 'result.tools');
    ($this->refresh)($token['refresh_token'], ['client_id' => $url])->assertOk();
    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => $request->url() === $url && $request->method() === 'GET' && $request->body() === '' && ! $request->hasHeader('Cookie') && ! $request->hasHeader('Authorization'));
})->with([
    ['https://chatgpt.com/oauth/client.json', 'https://chatgpt.com/connector_platform_oauth_redirect', 'ChatGPT'],
    ['https://claude.ai/oauth/mcp-oauth-client-metadata', 'https://claude.ai/api/mcp/auth_callback', 'Claude'],
]);

test('never follows a metadata redirect or loads an arbitrary client address', function (): void {
    $url = 'https://chatgpt.com/oauth/client.json';
    foreach (['http://127.0.0.1:8080/client', 'https://chatgpt.com/oauth/client.json?query', 'https://example.test/agent.json'] as $identifier) {
        $this->get(route('agents.consent', [...$this->params, 'client_id' => $identifier]))->assertBadRequest();
    }
    $this->get(route('agents.consent', [...$this->params, 'client_id' => $url, 'redirect_uri' => 'https://other.example.test/return']))->assertBadRequest();
    Http::assertNothingSent();
    Http::fake([$url => Http::response('', 302, ['Location' => 'https://example.test/agent.json'])]);
    $this->get(route('agents.consent', [...$this->params, 'client_id' => $url]))->assertBadRequest();
    Http::assertSentCount(1);
    $this->assertDatabaseCount('agent_connections', 0);
});

test('metadata must match the identifier, redirect, supported method and grant', function (string $field, mixed $value): void {
    $url = 'https://chatgpt.com/oauth/client.json';
    Http::fake([$url => Http::response(['client_id' => $url, 'redirect_uris' => [$this->callback],
        'token_endpoint_auth_method' => 'none', 'grant_types' => ['authorization_code'], $field => $value])]);
    $this->get(route('agents.consent', [...$this->params, 'client_id' => $url]))->assertBadRequest();
    $this->assertDatabaseCount('agent_connections', 0);
})->with([
    ['client_id', 'https://other.example.test'], ['redirect_uris', []], ['token_endpoint_auth_method', 'private_key_jwt'], ['grant_types', ['refresh_token']],
]);

test('a PKCE client can omit optional state and still needs the verifier and the browser confirmation', function (): void {
    $params = $this->params;
    unset($params['state']);
    $nonce = $this->get(route('agents.consent', $params))->assertOk()->inertiaProps('challenge');
    $url = $this->post(route('agents.decide'), ['challenge' => $nonce, 'decision' => 'allow', 'days' => 7, 'abilities' => ['company_profile']])->assertStatus(303)->headers->get('Location');
    parse_str(parse_url($url, PHP_URL_QUERY), $result);
    expect($result)->toHaveKeys(['code', 'iss'])->not->toHaveKey('state');
    ($this->exchange)($result['code'], ['code_verifier' => ''])->assertBadRequest();
    ($this->exchange)($result['code'])->assertOk();
});
