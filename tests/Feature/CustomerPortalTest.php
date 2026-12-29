<?php

use App\Actions\TransitionQuote;
use App\Exceptions\BillingActionRefused;
use App\FiscalDocumentStatus;
use App\FiscalDocumentType;
use App\Models\Customer;
use App\Models\Establishment;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentLine;
use App\Models\FiscalDocumentLineTax;
use App\Models\LegalEntity;
use App\Models\PortalGrant;
use App\Models\PortalSubmission;
use App\Models\Quote;
use App\Models\User;
use App\QuoteStatus;
use App\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;

beforeEach(function (): void {
    Notification::fake();
    Mail::fake();
    Http::preventStrayRequests();
    Storage::fake('local');
    config(['filesystems.private_disk' => 'local', 'inertia.ssr.enabled' => false, 'fiscal.print.cache_seconds' => 0]);
    $this->travelTo(CarbonImmutable::parse('2026-10-07 17:00', 'Africa/Luanda'));
    $this->owner = User::factory()->withWorkspace()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('portal-test'), 'two_factor_confirmed_at' => now(),
    ]);
    $this->company = LegalEntity::factory()->configured()->create(['workspace_id' => $this->owner->current_workspace_id, 'bank_iban' => 'AO06000010000000000000000']);
    $this->customer = Customer::factory()->for($this->company)->create();
    $this->office = Establishment::factory()->headOffice()->for($this->company)->create(['workspace_id' => $this->company->workspace_id]);
    $this->scope = ['company' => $this->company->public_id, 'confirmed' => true];
    $this->details = ['workspace_id' => $this->company->workspace_id, 'legal_entity_id' => $this->company->id, 'establishment_id' => $this->office->id,
        'customer_id' => $this->customer->id, 'customer_name' => $this->customer->name, 'customer_tax_identification_number' => $this->customer->tax_identification_number,
        'customer_country_code' => $this->customer->country_code];
    $this->grantUrl = route('portal-management.issue', $this->customer->public_id);
    $this->grantOptions = $this->scope + ['days' => 7, 'replace' => null, 'allow_quotes' => false, 'show_bank' => false];
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    $this->issue = function (array $options = []): array {
        return $this->postJson($this->grantUrl, $options + $this->grantOptions)->assertOk()
            ->assertHeader('cache-control', 'no-store, private')->json();
    };
    $this->unlock = function (array $grant): string {
        Auth::logout();
        $this->postJson(route('customer-portal.enter'), ['portal_token' => $grant['token'], 'portal_code' => $grant['code']])
            ->assertOk()->assertJsonPath('id', $grant['id'])->assertHeader('cache-control', 'no-store, private');
        $this->withCookie(config('session.cookie'), session()->getId());

        return $grant['id'];
    };
    $this->doc = function (string $number = 'FT APP/1', array $attrs = []): FiscalDocument {
        $type = FiscalDocumentType::from(substr($number, 0, 2));
        $doc = FiscalDocument::factory()->create($attrs + $this->details + ['environment' => 'production', 'document_type' => $type,
            'document_date' => '2026-09-10', 'due_date' => '2026-09-28', 'customer_address' => 'Rua dos Testes, Luanda']);
        if ($type->requiresLines()) {
            $line = FiscalDocumentLine::factory()->create(['fiscal_document_id' => $doc->id]);
            FiscalDocumentLineTax::factory()->create(['fiscal_document_line_id' => $line->id]);
        }
        $stamp = CarbonImmutable::parse('2026-09-10 10:00:00');
        $doc->forceFill(['document_no' => $number, 'status' => FiscalDocumentStatus::Valid, 'agt_document_status' => 'V',
            'system_entry_at' => $stamp, 'issued_at' => $stamp, 'frozen_at' => $stamp, 'document_payload_sha256' => hash('sha256', $number),
            'gross_total_minor' => 11400, 'net_total_minor' => 10000, 'tax_payable_minor' => 1400])->saveQuietly();

        return $doc->fresh();
    };
    $this->quote = function (array $attrs = []): Quote {
        $quote = Quote::factory()->create($attrs + $this->details + ['created_by_user_id' => $this->owner->id, 'gross_total_minor' => 11400, 'net_total_minor' => 10000, 'tax_total_minor' => 1400]);
        $quote->lines()->create(['line_number' => 1, 'product_description' => 'Instalação', 'quantity_units' => 1000, 'unit_price_minor' => 10000, 'gross_amount_minor' => 11400, 'net_amount_minor' => 10000,
            'tax_amount_minor' => 1400, 'tax_code' => 'NOR', 'tax_percentage' => '14.00']);
        $quote->forceFill(['status' => QuoteStatus::Sent, 'sent_at' => now()])->save();

        return $quote->fresh();
    };
});

test('portal access is opt-in and its entry shell hides even a signed in operator', function (): void {
    $this->get(route('customer-portal.index'))->assertOk()
        ->assertHeader('referrer-policy', 'no-referrer')->assertHeader('cache-control', 'no-store, private')
        ->assertInertia(fn (Assert $page) => $page->component('Customers/Portal')->missing('auth')->missing('currentWorkspace')->missing('customer'));
    $this->postJson($this->grantUrl, ['confirmed' => false] + $this->grantOptions)->assertJsonValidationErrors('confirmed');
    $this->postJson($this->grantUrl, ['days' => 300] + $this->grantOptions)->assertJsonValidationErrors('days');
    $this->postJson($this->grantUrl, ['company' => (string) Str::ulid()] + $this->grantOptions)->assertForbidden();
    $this->postJson(route('portal-management.issue', Customer::factory()->create()->public_id), $this->grantOptions)->assertNotFound();
    expect(PortalGrant::count())->toBe(0);
    $grant = ($this->issue)();
    $stored = PortalGrant::sole();
    expect($stored->allow_quotes)->toBeFalse()->and($stored->show_bank)->toBeFalse()
        ->and(strlen($grant['token']))->toBe(64)->and(strlen($grant['code']))->toBe(6)
        ->and($stored->token_hash)->not->toBe($grant['token'])->and($stored->code_hash)->not->toBe($grant['code'])
        ->and($stored->toArray())->not->toHaveKeys(['code_hash', 'token_hash', 'identity_hash'])
        ->and(DB::table('activity_log')->where('event', 'portal.granted')->value('properties'))->not->toContain($grant['token']);
    $this->get(route('portal-management.show', $this->customer))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Customers/ManagePortal')->where('grant.valid', true)->missing('grant.token')->missing('grant.code'));
    $this->getJson(route('customer-portal.account', $grant['id']))->assertForbidden();
    Mail::assertNothingSent();
    Notification::assertNothingSent();
    Http::assertNothingSent();
});

test('one code unlocks only the appointed client, production documents and valid statements grouped by currency', function (): void {
    $invoice = ($this->doc)();
    $euro = ($this->doc)('FT EX/1', ['currency_code' => 'EUR']);
    $test = ($this->doc)('FT TESTE/1', ['environment' => 'homologation']);
    $other = Customer::factory()->for($this->company)->create();
    $wrong = ($this->doc)('FT EX/3', ['customer_id' => $other->id]);
    $mismatch = ($this->doc)('FT EX/4', ['customer_tax_identification_number' => '5123456701']);
    $draft = FiscalDocument::factory()->create($this->details + ['environment' => 'production']);
    $foreign = FiscalDocument::factory()->issued()->create(['environment' => 'production']);
    $receipt = ($this->doc)('RG APP/1', ['payment_amount_minor' => 4000]);
    $receipt->settlements()->create(['workspace_id' => $invoice->workspace_id, 'legal_entity_id' => $invoice->legal_entity_id,
        'settled_document_id' => $invoice->id, 'settled_document_no' => $invoice->document_no, 'amount_minor' => 4000]);
    $id = ($this->unlock)(($this->issue)());
    $this->assertGuest();
    $this->getJson(route('customer-portal.account', $id))->assertOk()->assertHeader('cache-control', 'no-store, private')
        ->assertJsonPath('count', 1)->assertJsonPath('rows.0.open', 7400)->assertJsonPath('summary.outstanding_minor', 7400)
        ->assertJsonPath('summary.overdue_minor', 7400)->assertJsonPath('summary.paid_minor', 4000)
        ->assertJsonPath('customer.name', $this->customer->name)->assertJsonPath('bank', null)
        ->assertJsonMissingPath('customer.phone')->assertJsonMissingPath('issuer.key')->assertJsonMissingPath('auth');
    $this->getJson(route('customer-portal.account', [$id, 'currency' => 'EUR']))->assertJsonPath('count', 1)->assertJsonPath('rows.0.id', $euro->public_id);
    $this->getJson(route('customer-portal.account', [$id, 'currency' => 'USD']))->assertNotFound();
    $this->getJson(route('customer-portal.account', [$id, 'tab' => 'receipts']))->assertOk()->assertJsonPath('rows.0.id', $receipt->public_id);
    foreach ([$test, $wrong, $mismatch, $foreign, $draft] as $document) {
        $this->get(route('customer-portal.document', [$id, $document->public_id]))->assertNotFound();
    }
    foreach ([$invoice, $receipt] as $document) {
        $bytes = $this->get(route('customer-portal.document', [$id, $document->public_id]))->assertOk()->assertHeader('content-type', 'application/pdf')
            ->assertHeader('cache-control', 'no-store, private')->getContent();
        expect($bytes)->toStartWith('%PDF');
    }
    $bytes = $this->get(route('customer-portal.statement', [$id, 'AOA']))->assertOk()->assertHeader('content-type', 'application/pdf')->getContent();
    expect($bytes)->toStartWith('%PDF');
    $this->get(route('customer-portal.statement', [$id, 'USD']))->assertNotFound();
    $this->getJson(route('customer-portal.account', (string) Str::ulid()))->assertForbidden();
    $this->deleteJson(route('customer-portal.logout', $id))->assertOk();
    $this->getJson(route('customer-portal.account', $id))->assertForbidden();
    $this->get(route('customer-portal.document', [$id, $invoice->public_id]))->assertForbidden();
    Http::assertNothingSent();
});

test('portal requests in the shared queue stay within the company and selected customer', function (): void {
    $mine = PortalGrant::factory()->for($this->customer)->create();
    $second = PortalGrant::factory()->for(Customer::factory()->for($this->company)->create())->create();
    $item = PortalSubmission::factory()->create(['portal_grant_id' => $mine->id]);
    PortalSubmission::factory()->create(['portal_grant_id' => $second->id]);
    $foreign = PortalSubmission::factory()->create();

    $this->get(route('portal-management.index'))->assertInertia(fn (Assert $page) => $page
        ->where('pending', 2)->has('submissions.data', 2));
    $this->get(route('portal-management.show', $this->customer))->assertInertia(fn (Assert $page) => $page
        ->where('pending', 1)->has('submissions.data', 1)->where('submissions.data.0.id', $item->public_id));
    $this->putJson(route('portal-management.review', $foreign->public_id), $this->scope)->assertNotFound();
    expect($foreign->refresh()->reviewed_at)->toBeNull();
});

test('only active managers can issue or revoke and a later grant invalidates the first session', function (): void {
    $old = ($this->issue)();
    $id = ($this->unlock)($old);
    $this->getJson(route('customer-portal.account', $id))->assertOk();
    $this->actingAs($this->owner);
    $this->postJson($this->grantUrl, $this->grantOptions)->assertJsonValidationErrors('replace');
    $new = ($this->issue)(['replace' => $id, 'show_bank' => true]);
    $this->getJson(route('customer-portal.account', $id))->assertForbidden();
    $next = ($this->unlock)($new);
    $this->getJson(route('customer-portal.account', $next))->assertOk()->assertJsonPath('bank.iban', $this->company->bank_iban);
    $this->actingAs($this->owner);
    $url = route('portal-management.revoke', [$this->customer->public_id, $next]);
    $this->deleteJson($url, ['confirmed' => false] + $this->scope)->assertJsonValidationErrors('confirmed');
    $this->deleteJson($url, $this->scope)->assertRedirect();
    $this->getJson(route('customer-portal.account', $next))->assertForbidden();
    $this->postJson(route('customer-portal.enter'), ['portal_token' => $new['token'], 'portal_code' => $new['code']])->assertJsonValidationErrors('portal_code');
    $this->owner->workspaceMemberships()->sole()->update(['role' => WorkspaceRole::Accountant]);
    $this->get(route('portal-management.show', $this->customer))->assertOk();
    $this->postJson($this->grantUrl, $this->grantOptions)->assertForbidden();
    $this->owner->workspaceMemberships()->sole()->update(['role' => WorkspaceRole::Viewer]);
    $this->get(route('portal-management.index'))->assertForbidden();
});

test('wrong access codes are bounded and never disclose a customer', function (): void {
    $grant = ($this->issue)();
    for ($i = 0; $i < 5; $i++) {
        $this->postJson(route('customer-portal.enter'), ['portal_token' => $grant['token'], 'portal_code' => '000000'])
            ->assertJsonValidationErrors('portal_code')->assertDontSee($this->customer->name);
    }
    expect(PortalGrant::sole()->revoked_at)->not->toBeNull();
    $this->postJson(route('customer-portal.enter'), ['portal_token' => $grant['token'], 'portal_code' => $grant['code']])->assertJsonValidationErrors('portal_code');
});

test('access is rechecked on every read, file and message', function (string $why): void {
    $doc = ($this->doc)();
    $link = ($this->issue)();
    $id = ($this->unlock)($link);
    $this->getJson(route('customer-portal.account', $id))->assertOk();
    match ($why) {
        'timeout' => $this->travel(31)->minutes(),
        'expired' => PortalGrant::sole()->update(['expires_at' => now()->subMinute()]),
        'manager' => $this->owner->workspaceMemberships()->sole()->update(['is_active' => false]),
        'nif' => $this->customer->update(['tax_identification_number' => '5123456709']),
        'email' => $this->customer->update(['email' => 'changed@example.test']),
        'inactive' => $this->customer->update(['is_active' => false]),
        'session' => $this->withCookie(config('session.cookie'), Str::random(40)),
    };
    $this->getJson(route('customer-portal.account', $id))->assertForbidden();
    $this->get(route('customer-portal.document', [$id, $doc->public_id]))->assertForbidden();
    $this->postJson(route('customer-portal.submit', [$id, $doc->public_id]), [
        'request_id' => (string) Str::uuid(), 'kind' => 'correction', 'message' => 'Rever', 'confirmed' => true,
    ])->assertForbidden();
    expect(PortalSubmission::count())->toBe(0);
})->with(['timeout', 'expired', 'manager', 'nif', 'email', 'inactive', 'session']);

test('customer proofs require review, are private and cannot post a payment or expose another client', function (): void {
    $document = ($this->doc)();
    $closed = ($this->doc)('FR APP/2');
    $id = ($this->unlock)(($this->issue)());
    $url = route('customer-portal.submit', [$id, $document->public_id]);
    $input = ['kind' => 'proof', 'request_id' => (string) Str::uuid(), 'confirmed' => true, 'message' => 'Referência privada'];
    $this->postJson($url, $input)->assertJsonValidationErrors('file');
    $malformed = UploadedFile::fake()->createWithContent('transferencia.pdf', 'invalid document');
    $this->postJson($url, ['file' => $malformed] + $input)->assertJsonValidationErrors('file');
    $contents = "%PDF-1.4\n% evidence\n%%EOF";
    $file = fn () => UploadedFile::fake()->createWithContent('transferencia.pdf', $contents);
    $this->postJson(route('customer-portal.submit', [$id, $closed->public_id]), ['file' => $file()] + $input)->assertJsonValidationErrors('file');
    $this->postJson($url, ['file' => $file(), 'confirmed' => false] + $input)->assertJsonValidationErrors('confirmed');
    $this->postJson($url, ['file' => $file()] + $input)->assertOk();
    $this->postJson($url, ['file' => $file()] + $input)->assertOk();
    $this->postJson($url, ['file' => $file(), 'request_id' => (string) Str::uuid()] + $input)->assertJsonValidationErrors('file');
    $entry = PortalSubmission::sole();
    expect(Storage::disk('local')->allFiles())->toHaveCount(1)
        ->and(Storage::disk('local')->get($entry->path))->not->toContain('%PDF')
        ->and($entry->getRawOriginal('message'))->not->toContain('privada')
        ->and($entry->reviewed_at)->toBeNull()
        ->and($document->settledBy()->count())->toBe(0)->and(FiscalDocument::count())->toBe(2);
    $this->getJson(route('customer-portal.account', [$id, 'tab' => 'activity']))->assertOk()
        ->assertJsonPath('rows.0.reviewed', false)->assertJsonMissingPath('rows.0.path')->assertJsonMissingPath('rows.0.digest');
    $this->getJson(route('customer-portal.account', $id))->assertJsonPath('summary.outstanding_minor', 11400);
    $path = route('portal-management.download', $entry->public_id);
    $this->getJson($path)->assertUnauthorized();
    $this->actingAs($this->owner);
    $this->get(route('portal-management.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('pending', 1)->where('submissions.data.0.message', 'Referência privada')->missing('submissions.data.0.path'));
    $response = $this->get($path)->assertOk()->assertHeader('content-type', 'application/octet-stream');
    expect($response->getContent())->toBe($contents);
    $this->putJson(route('portal-management.review', $entry->public_id), $this->scope)->assertRedirect();
    expect($entry->fresh()->reviewed_by)->toBe($this->owner->id)->and($document->settledBy()->count())->toBe(0);
    $outsider = User::factory()->withWorkspace()->create(['two_factor_secret' => Fortify::currentEncrypter()->encrypt('other'), 'two_factor_confirmed_at' => now()]);
    LegalEntity::factory()->configured()->create(['workspace_id' => $outsider->current_workspace_id]);
    $this->actingAs($outsider)->get($path)->assertNotFound();
    Http::assertNothingSent();
});

test('a correction is a private request and never changes the issued document', function (): void {
    $document = ($this->doc)();
    $id = ($this->unlock)(($this->issue)());
    $url = route('customer-portal.submit', [$id, $document->public_id]);
    $input = ['kind' => 'correction', 'request_id' => (string) Str::uuid(), 'confirmed' => true];
    $this->postJson($url, $input)->assertJsonValidationErrors('message');
    $this->postJson($url, ['message' => 'Por favor, rever o nome.'] + $input)->assertOk();
    $this->postJson($url, ['message' => 'Uma alteração diferente.'] + $input)->assertJsonValidationErrors('request_id');
    expect(PortalSubmission::sole()->message)->toBe('Por favor, rever o nome.')
        ->and($document->fresh()->customer_name)->toBe($document->customer_name)
        ->and($document->fresh()->document_payload_sha256)->toBe($document->document_payload_sha256);
});

test('an explicit reply changes only the reviewed current quotation and records who responded', function (string $choice): void {
    $proposal = ($this->quote)(['valid_until' => now('Africa/Luanda')->toDateString()]);
    $prior = $proposal->fresh();
    Quote::factory()->create($this->details + ['created_by_user_id' => $this->owner->id]);
    $id = ($this->unlock)(($this->issue)(['allow_quotes' => true]));
    $view = route('customer-portal.account', [$id, 'tab' => 'quotes']);
    $version = $this->getJson($view)->assertOk()->assertJsonPath('count', 1)
        ->assertJsonPath('rows.0.lines.0.name', 'Instalação')->json('rows.0.version');
    expect($version)->toHaveLength(64);
    $pdf = $this->get(route('customer-portal.quote', [$id, $proposal->public_id]))->assertOk();
    expect($pdf->getContent())->toStartWith('%PDF');
    $answer = route('customer-portal.answer', [$id, $proposal->public_id]);
    $payload = ['response' => $choice, 'version' => $version, 'confirmed' => true, 'request_id' => (string) Str::uuid()];
    $this->postJson($answer, ['confirmed' => false] + $payload)->assertJsonValidationErrors('confirmed');
    $this->postJson($answer, ['version' => str_repeat('f', 64)] + $payload)->assertJsonValidationErrors('response');
    $this->postJson($answer, $payload)->assertOk();
    $this->postJson($answer, $payload)->assertOk();
    $this->postJson($answer, ['response' => $choice === 'accepted' ? 'rejected' : 'accepted', 'request_id' => (string) Str::uuid()] + $payload)->assertJsonValidationErrors('response');
    $this->getJson($view)->assertJsonPath('rows.0.version', null);
    expect($proposal->fresh()->status)->toBe(QuoteStatus::from($choice))->and(PortalSubmission::sole()->kind)->toBe($choice)
        ->and(FiscalDocument::count())->toBe(0)->and($proposal->fresh()->converted_document_id)->toBeNull()
        ->and(DB::table('activity_log')->where('event', 'portal.submitted')->first()->causer_id)->toBeNull();
    expect(fn () => app(TransitionQuote::class)->execute($prior, $this->owner, QuoteStatus::Rejected, $this->customer->workspace))->toThrow(BillingActionRefused::class);
    Http::assertNothingSent();
})->with(['accepted', 'rejected']);

test('expired, unshared and other client quotations cannot be approved', function (): void {
    $proposal = ($this->quote)(['valid_until' => now()->subDay()]);
    $other = ($this->quote)(['customer_id' => Customer::factory()->for($this->company)->create()->id]);
    $old = ($this->issue)();
    $id = ($this->unlock)($old);
    $payload = ['response' => 'accepted', 'version' => str_repeat('a', 64), 'confirmed' => true, 'request_id' => (string) Str::uuid()];
    $this->postJson(route('customer-portal.answer', [$id, $proposal->public_id]), $payload)->assertForbidden();
    $this->actingAs($this->owner);
    $id = ($this->unlock)(($this->issue)(['allow_quotes' => true, 'replace' => $id]));
    $this->getJson(route('customer-portal.account', [$id, 'tab' => 'quotes']))->assertJsonPath('count', 1)->assertJsonPath('rows.0.version', null);
    $this->postJson(route('customer-portal.answer', [$id, $proposal->public_id]), $payload)->assertJsonValidationErrors('response');
    $this->postJson(route('customer-portal.answer', [$id, $other->public_id]), $payload)->assertNotFound();
    expect(PortalSubmission::count())->toBe(0);
});
