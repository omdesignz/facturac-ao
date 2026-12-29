<?php

use App\Fiscal\Agt\InboxDecisionSimulation;
use App\Fiscal\Agt\InboxHistory;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Laravel\Fortify\Fortify;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Http::fake();
    $this->owner = User::factory()->withWorkspace()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('demo-only'), 'two_factor_confirmed_at' => now(),
    ]);
    $this->company = LegalEntity::factory()->configured()->create(['workspace_id' => $this->owner->current_workspace_id, 'tax_identification_number' => '5000000099']);
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    $this->review = fn (array $body) => $this->postJson(route('agt.simulation.review'), $body + ['company' => $this->company->public_id]);
    $this->finish = fn (string $token, array $input = []) => $this->postJson(route('agt.simulation.finish'), $input + ['company' => $this->company->public_id, 'confirmed' => true, 'token' => $token]);
    $this->example = ['source' => 'example', 'action' => 'C', 'vat' => 'ND'];
    $this->listed = function (array $changes = []): array {
        $row = $changes + [
            'number' => 'SDE/0009', 'type' => 'FT', 'supplier' => '5000000004', 'date' => '2026-09-11', 'currency' => 'AOA',
            'summary' => false, 'net' => 13000, 'tax' => 1820, 'gross' => 14820, 'validation' => 'V', 'status' => 'N', 'acceptance' => 'N',
        ];
        $result = app(InboxHistory::class)->prepare($this->company, $this->owner, ['page' => 1, 'lists' => ['RECEBIDAS' => ['rows' => [$row]]]]);

        return ['source' => 'listing', 'number' => 'FT SDE/0009', 'issuer' => $row['supplier'], 'listing_token' => $result['lists']['RECEBIDAS']['rows'][0]['listingToken']];
    };
});

afterEach(function (): void {
    Http::assertNothingSent();
    foreach (['fiscal_documents', 'expenses', 'agt_inbox_records', 'agt_submissions'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
});

test('both decisions run only against a local simulated response with a single-use explicit review', function (array $action): void {
    $response = ($this->review)(['source' => 'example'] + $action)
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('simulation', true)->assertJsonPath('sent', false)
        ->assertJsonPath('review.action', $action['action'])->assertJsonPath('review.invoice.number', 'Exemplo 01')
        ->assertJsonMissingPath('proof_input')->assertJsonMissingPath('signature');
    $token = $response->json('token');
    ($this->finish)($token, ['confirmed' => 'yes'])->assertStatus(422);
    ($this->finish)($token, ['action' => 'R'])->assertStatus(422);
    ($this->finish)($token, ['live' => true])->assertStatus(422);
    ($this->finish)($token)->assertOk()->assertExactJson(['number' => 'Exemplo 01', 'action' => $action['action'], 'simulation' => true, 'completed' => true, 'sent' => false]);
    ($this->finish)($token)->assertJsonValidationErrors('token');
})->with([
    [['action' => 'R', 'reason' => 'incorrect']],
    [['action' => 'C', 'vat' => 'AD']],
    [['action' => 'C', 'vat' => 'ND']],
    [['action' => 'C', 'vat' => 'LD', 'lines' => [['line' => 1, 'choice' => 'pro-rata'], ['line' => 2, 'choice' => 'exclude']]]],
]);

test('only an approved received pending row with unchanged identity and totals is eligible', function (): void {
    $source = ($this->listed)();
    $action = ['action' => 'C', 'vat' => 'ND'];
    $response = ($this->review)($source + $action)->assertOk()
        ->assertJsonPath('review.invoice.number', 'FT SDE/0009')->assertJsonPath('review.invoice.gross', 14820)->assertJsonMissingPath('review.listing_token');
    ($this->finish)($response->json('token'))->assertJsonPath('completed', true);
    $reject = ($this->review)($source + ['action' => 'R', 'reason' => 'unknown'])->assertOk();
    ($this->finish)($reject->json('token'))->assertJsonPath('action', 'R')->assertJsonPath('sent', false);
    foreach ([['issuer' => '5000000005'], ['listing_token' => 'fake'], ['number' => 'FT SDE/9'], ['number' => 'NC SDE/0009']] as $change) {
        ($this->review)($change + $source + $action)->assertJsonValidationErrors('approval');
    }
    foreach ([['status' => 'C'], ['status' => 'A'], ['validation' => 'P'], ['validation' => null], ['acceptance' => 'V'], ['acceptance' => 'R'], ['acceptance' => null], ['gross' => 0], ['gross' => 14821], ['tax' => null]] as $change) {
        ($this->review)(($this->listed)($change) + $action)->assertJsonValidationErrors('approval');
    }
    ($this->review)($source + $action + ['gross' => 0])->assertStatus(422);
    ($this->review)($source + ['action' => 'C', 'vat' => 'LD'])->assertJsonValidationErrors('vat');
    $this->travel(21)->minutes();
    ($this->review)($source + $action)->assertJsonValidationErrors('approval');
});

test('a deduction requires an explicit choice and only the numbered example may rehearse per-line choices', function (): void {
    $line = ['line' => 1, 'choice' => 'deduct'];
    foreach ([
        ['action' => 'C'], ['action' => 'R'], ['action' => 'C', 'vat' => 'ND', 'reason' => 'other'],
        ['action' => 'R', 'reason' => 'duplicate', 'vat' => 'AD'], ['action' => 'C', 'vat' => 'LD'],
        ['action' => 'C', 'vat' => 'LD', 'lines' => [$line, $line]],
        ['action' => 'C', 'vat' => 'LD', 'lines' => [$line, ['line' => 3, 'choice' => 'deduct']]],
        ['action' => 'C', 'vat' => 'LD', 'lines' => [$line, ['line' => 2, 'choice' => 'deduct', 'amount' => 100]]],
        ['action' => 'C', 'vat' => 'LD', 'lines' => [$line, ['line' => 2, 'choice' => 'auto']]],
        ['action' => 'C', 'vat' => 'AD', 'issuer' => '5000000001'],
        ['action' => 'C', 'vat' => 'AD', 'live' => false],
    ] as $invalid) {
        ($this->review)($invalid + ['source' => 'example'])->assertStatus(422);
    }
});

test('simulation receipts expire and remain bound to their company and session', function (): void {
    $token = ($this->review)($this->example)->assertOk()->json('token');
    ($this->review)(['company' => 'other'] + $this->example)->assertJsonValidationErrors('company');
    ($this->finish)($token.'A')->assertJsonValidationErrors('token');
    $this->company->update(['tax_identification_number' => '5000000098']);
    ($this->finish)($token)->assertJsonValidationErrors('token');
    $token = ($this->review)($this->example)->assertOk()->json('token');
    $this->travel(180)->seconds();
    ($this->finish)($token)->assertJsonValidationErrors('token');
    $token = ($this->review)($this->example)->assertOk()->json('token');
    session()->regenerate();
    $this->withCookie(config('session.cookie'), session()->getId());
    ($this->finish)($token)->assertJsonValidationErrors('token');
});

test('inbox access and strict request guards apply to the simulation', function (): void {
    $this->postJson(route('agt.simulation.review').'?live=1', $this->example)->assertForbidden();
    $this->withSession([(string) config('impersonation.session.impersonator') => $this->owner->id]);
    ($this->review)($this->example)->assertForbidden();
    ($this->finish)('abc')->assertForbidden();
});

test('a mismatch, incomplete result or refusal cannot be mistaken for success in the exercise', function (): void {
    $service = app(InboxDecisionSimulation::class);
    $review = ['invoice' => ['number' => 'Example 01'], 'action' => 'R'];
    $sample = ['simulation' => true, 'documentNo' => 'Example 01', 'actionResultCode' => 'R_OK'];
    foreach ([['simulation' => false], ['documentNo' => null], ['actionResultCode' => 'C_OK'], ['actionResultCode' => 'R_NOK'], ['errorList' => [['errorCode' => 'E94']]], ['errorList' => null]] as $response) {
        expect($service->outcome($review, $response + $sample)['completed'])->toBeFalse();
    }
    expect($service->outcome($review, [])['completed'])->toBeFalse();
});
