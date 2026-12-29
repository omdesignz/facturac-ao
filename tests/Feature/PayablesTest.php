<?php

use App\Analytics\PayablesQuery;
use App\Models\Expense;
use App\Models\ExpenseAttachment;
use App\Models\ExpensePayment;
use App\Models\LegalEntity;
use App\Models\Supplier;
use App\Models\User;
use App\Notifications\SupplierPaymentDue;
use App\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;
use PhpOffice\PhpSpreadsheet\IOFactory;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Notification::fake();
    Storage::fake('local');
    config(['inertia.ssr.enabled' => false, 'filesystems.private_disk' => 'local']);
    $this->travelTo(CarbonImmutable::parse('2026-09-10 14:30:00', 'Africa/Luanda'));
    $this->owner = User::factory()->withWorkspace()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('payable-test'), 'two_factor_confirmed_at' => now(),
    ]);
    $this->company = LegalEntity::factory()->configured()->create(['workspace_id' => $this->owner->current_workspace_id]);
    $this->supplier = Supplier::factory()->for($this->company)->create();
    $this->expense = Expense::factory()->for($this->supplier)->create(['document_date' => '2026-09-02']);
    $this->id = $this->expense->public_id;
    $this->scope = ['company' => $this->company->public_id];
    $this->due = $this->scope + ['due_on' => '2026-09-13', 'reminder_days' => 3, 'revision' => 1];
    $this->payment = $this->scope + ['paid_on' => '2026-09-09', 'amount_minor' => 4000, 'reference' => '=2+2', 'revision' => 1,
        'request_id' => (string) Str::uuid(), 'confirmed' => true];
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
});

test('purchases become payable deliberately and separate currency balances from unchecked expenses', function (): void {
    $query = app(PayablesQuery::class);
    expect($query->upcoming($this->company, now()->toImmutable()))->toBeNull();
    $url = route('payables.schedule', $this->id);
    $this->put($url, $this->due)->assertRedirect()->assertSessionHasNoErrors();
    $this->put($url, $this->due)->assertRedirect()->assertSessionHasNoErrors();
    $this->putJson($url, ['due_on' => '2026-09-18'] + $this->due)->assertJsonValidationErrors('revision');
    $this->putJson($url, ['revision' => 2, 'due_on' => '2026-09-01'] + $this->due)->assertJsonValidationErrors('due_on');
    $this->putJson($url, ['revision' => 2, 'due_on' => null] + $this->due)->assertJsonValidationErrors('reminder_days');
    Expense::factory()->for($this->supplier)->create(['currency_code' => 'USD', 'due_on' => '2026-09-09']);
    Expense::factory()->for($this->supplier)->create();
    Expense::factory()->create(['due_on' => '2026-09-09']);
    $upcoming = $query->upcoming($this->company, now()->toImmutable());
    expect($upcoming['count'])->toBe(2)->and($upcoming['items'][0]['currency'])->toBe('USD')
        ->and($upcoming['totals'])->toBe([['currency' => 'AOA', 'open' => '11400'], ['currency' => 'USD', 'open' => '11400']]);
    $this->get(route('expenses.index', ['payment' => 'open']))->assertInertia(fn (Assert $p) => $p->where('expenses.total', 2));
    $this->get(route('expenses.index', ['payment' => 'pending']))->assertInertia(fn (Assert $p) => $p->where('expenses.total', 1));
    $this->get(route('suppliers.index'))->assertInertia(fn (Assert $p) => $p->where('suppliers.data.0.totals.0.open', '11400')
        ->where('suppliers.data.0.totals.0.unchecked', 1));
    $this->get(route('payables.show', $this->id))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertInertia(fn (Assert $p) => $p
        ->where('expense.due', '2026-09-13')->where('expense.reminder', 3)->where('expense.revision', 2)->where('expense.open', 11400));
    Http::assertNothingSent();
});

test('partial and full payments are idempotent and only a deliberate reversal changes the journal', function (): void {
    $url = route('payables.pay', $this->id);
    foreach ([['confirmed' => false], ['paid_on' => '2026-09-11'], ['paid_on' => '2026-09-01'], ['amount_minor' => 0], ['amount_minor' => '1.5'], ['amount_minor' => 11401]] as $change) {
        $this->postJson($url, $change + $this->payment)->assertUnprocessable();
    }
    $this->post($url, $this->payment)->assertSessionHasNoErrors();
    $this->post($url, $this->payment)->assertSessionHasNoErrors();
    $this->postJson($url, ['amount_minor' => 6000] + $this->payment)->assertJsonValidationErrors('request_id');
    $payment = ExpensePayment::sole();
    expect($this->expense->fresh()->outstandingMinor())->toBe(7400)->and($payment->reference)->toBe('=2+2')
        ->and(DB::table('expense_payments')->value('reference'))->not->toBe('=2+2');
    $next = ['request_id' => (string) Str::uuid(), 'amount_minor' => 7400] + $this->payment;
    $this->postJson($url, $next)->assertJsonValidationErrors('revision');
    $this->postJson($url, ['revision' => 2, 'amount_minor' => 7401] + $next)->assertJsonValidationErrors('amount_minor');
    $this->post($url, ['revision' => 2] + $next)->assertSessionHasNoErrors();
    expect($this->expense->fresh()->outstandingMinor())->toBe(0);
    $void = route('payables.reverse', [$this->id, $payment->public_id]);
    $this->postJson($void, ['revision' => 3] + $this->scope)->assertJsonValidationErrors(['confirmed', 'reason']);
    $this->post($void, ['revision' => 3, 'confirmed' => true, 'reason' => 'Registo duplicado'] + $this->scope)->assertSessionHasNoErrors();
    $this->postJson($url, $this->payment)->assertJsonValidationErrors('request_id');
    expect($this->expense->fresh()->outstandingMinor())->toBe(4000)->and(ExpensePayment::count())->toBe(2)
        ->and($payment->fresh()->void_reason)->toBe('Registo duplicado');
    foreach (['fiscal_documents', 'agt_submissions', 'agt_inbox_records'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
    Http::assertNothingSent();
});

test('private payment evidence is encrypted, bound to the expense and downloaded only with fresh permission', function (): void {
    $this->post(route('payables.pay', $this->id), $this->payment)->assertSessionHasNoErrors();
    $url = route('payables.attach', $this->id);
    $pdf = "%PDF-1.4\nproof-private-42\n%%EOF";
    $data = $this->scope + ['payment' => ExpensePayment::sole()->public_id];
    $upload = fn () => UploadedFile::fake()->createWithContent('company-private.pdf', $pdf);
    $this->post($url, $data + ['file' => $upload()])->assertRedirect()->assertSessionHasNoErrors();
    $file = ExpenseAttachment::sole();
    expect(Storage::disk('local')->get($file->path))->not->toContain('proof-private-42');
    $this->postJson($url, $data + ['file' => $upload()])->assertJsonValidationErrors('file');
    $this->postJson($url, $data + ['file' => UploadedFile::fake()->createWithContent('bad.pdf', '<html><script>1</script></html>')])->assertJsonValidationErrors('file');
    $this->postJson($url, $data + ['file' => UploadedFile::fake()->createWithContent('bad.jpg', $pdf)])->assertJsonValidationErrors('file');
    $other = Expense::factory()->for($this->supplier)->create();
    $this->postJson(route('payables.attach', $other->public_id), $data + ['file' => $upload()])->assertNotFound();
    expect(Storage::disk('local')->allFiles('evidence'))->toHaveCount(1);
    $download = route('payables.download', [$this->id, $file->public_id]);
    $this->get($download)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertContent($pdf)->assertDownload();
    $this->get(route('payables.download', [$other->public_id, $file->public_id]))->assertNotFound();
    $this->get(route('payables.show', $this->id))->assertDontSee('company-private')->assertDontSee($file->digest)
        ->assertInertia(fn (Assert $p) => $p->where('attachments.0.payment', $data['payment'])->missing('attachments.0.path'));
    $this->owner->workspaceMemberships()->sole()->update(['role' => WorkspaceRole::Viewer]);
    $this->get($download)->assertForbidden();
});

test('reminders run only for opted in open expenses and check current access and settlement at delivery', function (): void {
    $this->artisan('notifications:scan')->assertSuccessful();
    Notification::assertNothingSent();
    $this->put(route('payables.schedule', $this->id), $this->due)->assertSessionHasNoErrors();
    $this->artisan('notifications:scan')->assertSuccessful();
    $this->artisan('notifications:scan')->assertSuccessful();
    Notification::assertSentToTimes($this->owner, SupplierPaymentDue::class, 1);
    $notice = Notification::sent($this->owner, SupplierPaymentDue::class)->first();
    expect($notice->shouldSend($this->owner, 'mail'))->toBeTrue();
    $other = User::factory()->create();
    expect($notice->shouldSend($other, 'mail'))->toBeFalse();
    $this->post(route('payables.pay', $this->id), ['revision' => 2, 'amount_minor' => 11400] + $this->payment)->assertSessionHasNoErrors();
    expect($notice->shouldSend($this->owner, 'mail'))->toBeFalse();
    Http::assertNothingSent();
});

test('supplier exports are tenant scoped, formula safe, and separate outstanding and unchecked amounts', function (): void {
    $this->post(route('payables.pay', $this->id), $this->payment)->assertSessionHasNoErrors();
    Expense::factory()->for($this->supplier)->create();
    $response = $this->get(route('payables.statement', $this->supplier->public_id))->assertOk()->assertDownload();
    $path = tempnam(sys_get_temp_dir(), 'payable-');
    try {
        file_put_contents($path, $response->getContent());
        $book = IOFactory::load($path);
        expect($book->getSheetNames())->toBe(['Saldos', 'Compras', 'Pagamentos'])
            ->and($book->getSheet(0)->getCell('C6')->getValue())->toEqual(228)
            ->and($book->getSheet(0)->getCell('D6')->getValue())->toEqual(40)
            ->and($book->getSheet(0)->getCell('E6')->getValue())->toEqual(74)
            ->and($book->getSheet(0)->getCell('F6')->getValue())->toEqual(114)
            ->and($book->getSheet(2)->getCell('F6')->getDataType())->toBe('s')
            ->and($book->getSheet(2)->getCell('F6')->getValue())->toBe('=2+2');
        $book->disconnectWorksheets();
    } finally {
        unlink($path);
    }
    $this->get(route('payables.statement', Supplier::factory()->create()->public_id))->assertNotFound();
    $this->postJson(route('payables.pay', $this->id), ['company' => (string) Str::ulid()] + $this->payment)->assertForbidden();
    $this->postJson(route('payables.pay', Expense::factory()->create()->public_id), $this->payment)->assertNotFound();
    $this->withSession([(string) config('impersonation.session.impersonator') => $this->owner->id]);
    $this->get(route('payables.show', $this->id))->assertForbidden();
    $this->get(route('payables.statement', $this->supplier->public_id))->assertForbidden();
});
