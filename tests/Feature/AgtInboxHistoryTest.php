<?php

use App\Fiscal\Agt\InboxHistory;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Fortify\Fortify;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Http::fake();
    $this->owner = User::factory()->withWorkspace()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('history-test'), 'two_factor_confirmed_at' => now(),
    ]);
    $this->company = LegalEntity::factory()->configured()->create(['workspace_id' => $this->owner->current_workspace_id, 'tax_identification_number' => '5000000099']);
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    $this->prepare = function (array $changes = [], string $direction = 'EMITIDAS'): array {
        $row = [
            'supplier' => $direction === 'EMITIDAS' ? '5000000099' : '5000000018', 'number' => 'FT FORA/003', 'type' => 'FT',
            'date' => '2026-09-10', 'net' => 10000, 'tax' => 1400, 'gross' => 11400, 'currency' => 'AOA', 'summary' => false,
            'status' => 'N', 'acceptance' => 'N', 'references' => [], 'payments' => [], 'lines' => [['description' => 'private-line']],
            'buyer' => 'private-buyer', 'raw' => 'private-body', ...$changes,
        ];

        return app(InboxHistory::class)->prepare($this->company, $this->owner, ['lists' => [$direction => ['rows' => [$row]]]])['lists'][$direction]['rows'][0];
    };
    $this->base = ['company' => $this->company->public_id];
    $this->search = [...$this->base, 'direction' => 'BOTH', 'page' => 1];
    $this->save = fn (string $token) => $this->postJson(route('agt.history.store'), [...$this->base, 'confirmed' => true, 'token' => $token]);
});

test('opt-in history versions external sales separately without importing or double counting', function (): void {
    $record = ($this->prepare)()['history'];
    $this->assertDatabaseCount('agt_inbox_records', 0);
    $this->postJson(route('agt.history.search'), $this->search)->assertOk()->assertJsonCount(0, 'rows');
    ($this->save)($record['token'])->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('revision', 1);
    ($this->save)($record['token'])->assertOk()->assertJsonPath('revision', 1);
    $this->assertDatabaseCount('agt_inbox_records', 1);
    expect(DB::table('agt_inbox_records')->value('snapshot'))->not->toContain('FORA', 'private-line', 'private-buyer');
    expect(($this->prepare)(['number' => 'FT FORA/3'])['history'])->not->toHaveKey('token');
    $changed = ($this->prepare)(['number' => 'FT FORA/3', 'references' => ['NC ORIG/4'], 'payments' => ['RG DEMO/9'], 'status' => 'C', 'corrects' => 'FT FORA/2'])['history'];
    expect($changed['changes'])->toBe(['Estado', 'Documento corrigido', 'Notas associadas', 'Recibos associados']);
    ($this->save)($changed['token'])->assertOk()->assertJsonPath('revision', 2);
    ($this->save)($record['token'])->assertJsonValidationErrors('token');
    $this->assertDatabaseCount('agt_inbox_records', 2);
    $this->postJson(route('agt.history.search'), [...$this->search, 'search' => 'fora/003', 'month' => '2026-09'])->assertOk()
        ->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.revision', 2)->assertJsonPath('rows.0.references.0', 'NC ORIG/4')
        ->assertJsonMissingPath('rows.0.lines')->assertDontSee('private-')->assertDontSee('token');
    $this->postJson(route('agt.history.search'), [...$this->search, 'direction' => 'EMITIDAS', 'issuer' => '5000000099', 'number' => 'FT FORA/003'])->assertOk()
        ->assertJsonCount(2, 'rows')->assertJsonPath('rows.0.revision', 2)->assertJsonPath('rows.1.revision', 1)->assertJsonPath('rows.1.references', []);
    foreach ([['direction' => 'RECEBIDAS'], ['search' => '%'], ['month' => '2026-12'], ['search' => 'another']] as $filters) {
        $this->postJson(route('agt.history.search'), [...$this->search, ...$filters])->assertOk()->assertJsonCount(0, 'rows');
    }
    foreach (['fiscal_documents', 'expenses', 'suppliers', 'agt_submissions', 'fiscal_series'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
    Http::assertNothingSent();
});

test('history rejects edits, wrong actions and tokens from other sessions and companies', function (): void {
    $token = ($this->prepare)([], 'RECEBIDAS')['history']['token'];
    $intent = [...$this->base, 'token' => $token, 'confirmed' => true];
    foreach ([['company' => 'wrong'], ['confirmed' => false], ['token' => $token.'a'], ['gross' => 2]] as $edit) {
        $this->postJson(route('agt.history.store'), [...$intent, ...$edit])->assertUnprocessable();
    }
    $this->postJson(route('agt.history.search'), [...$this->search, 'company' => 'wrong'])->assertUnprocessable();
    $this->postJson(route('expenses.store'), ['items' => [['token' => $token, 'category' => 'services']]])->assertUnprocessable();
    $this->withSession([(string) config('impersonation.session.impersonator') => 3]);
    ($this->save)($token)->assertForbidden();
    $this->flushSession();
    session()->regenerate();
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    ($this->save)($token)->assertJsonValidationErrors('token');
    $this->assertDatabaseCount('agt_inbox_records', 0);
    Http::assertNothingSent();
});

test('history protects against cross-company reads and paginates latest versions by supplier', function (): void {
    for ($i = 1; $i <= 16; $i++) {
        $token = ($this->prepare)(['supplier' => (string) (5000000000 + $i)], 'RECEBIDAS')['history']['token'];
        ($this->save)($token)->assertOk();
    }
    $this->postJson(route('agt.history.search'), $this->search)->assertOk()->assertJsonPath('more', true)->assertJsonCount(15, 'rows');
    $this->postJson(route('agt.history.search'), [...$this->search, 'page' => 2])->assertOk()->assertJsonPath('more', false)->assertJsonCount(1, 'rows');
    $this->postJson(route('agt.history.search'), [...$this->search, 'search' => '5000000007'])->assertOk()->assertJsonCount(1, 'rows');
    $other = User::factory()->withWorkspace()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('other-history-test'), 'two_factor_confirmed_at' => now(),
    ]);
    $company = LegalEntity::factory()->configured()->create(['workspace_id' => $other->current_workspace_id]);
    $this->actingAs($other)->postJson(route('agt.history.search'), [...$this->search, 'company' => $company->public_id])->assertOk()->assertJsonCount(0, 'rows');
    $this->postJson(route('agt.history.store'), ['company' => $company->public_id, 'token' => $token, 'confirmed' => true])->assertJsonValidationErrors('token');
    Http::assertNothingSent();
});

test('unbound rows cannot be archived and partial results cannot replace complete information', function (): void {
    foreach ([['number' => 'bad'], ['supplier' => '5000000002'], ['supplier' => ''], ['supplier' => '9999999999']] as $mutation) {
        expect(($this->prepare)($mutation))->not->toHaveKey('history');
    }
    ($this->save)(($this->prepare)()['history']['token'])->assertOk();
    $partial = ($this->prepare)(['status' => 'A', 'summary' => true, 'net' => null]);
    expect($partial['history']['changes'])->toContain('Estado')->and($partial['history'])->not->toHaveKey('token');
    $this->assertDatabaseCount('agt_inbox_records', 1);
});

test('expired history saves require another approved lookup', function (): void {
    $record = ($this->prepare)()['history'];
    $this->travel(21)->minutes();
    ($this->save)($record['token'])->assertJsonValidationErrors('token');
    $this->assertDatabaseCount('agt_inbox_records', 0);
});

test('missing reference or payment lists do not imply that previously associated notes disappeared', function (): void {
    $record = ($this->prepare)(['references' => ['NC A/4', 'ND B/09'], 'payments' => ['RG A/1'], 'validation' => 'V'])['history'];
    ($this->save)($record['token'])->assertOk();
    $same = ($this->prepare)(['references' => ['ND B/09', 'NC A/4'], 'payments' => ['RG A/1']])['history'];
    expect($same['changes'])->toBe([])->and($same)->not->toHaveKey('token');
    $unknown = ($this->prepare)(['references' => null, 'payments' => null])['history'];
    expect($unknown['changes'])->toBe([])->and($unknown)->not->toHaveKey('token');
    $changed = ($this->prepare)(['validation' => 'P'])['history'];
    expect($changed['changes'])->toBe(['Validação AGT', 'Notas associadas', 'Recibos associados']);
    ($this->save)($changed['token'])->assertOk()->assertJsonPath('revision', 2);
    $this->postJson(route('agt.history.search'), $this->search)->assertJsonPath('rows.0.validation', 'P');
    Http::assertNothingSent();
});
