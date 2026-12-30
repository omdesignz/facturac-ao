<?php

use App\Fiscal\Documents\DocumentPrintStyles;
use App\Fiscal\Documents\FiscalDocumentPrints;
use App\Fiscal\Documents\KwanzaInWords;
use App\Fiscal\Documents\PrintFormat;
use App\LegalEntityStatus;
use App\Models\AgtConnection;
use App\Models\Establishment;
use App\Models\FiscalDocument;
use App\Models\LegalEntity;
use App\Models\Quote;
use App\Models\TransportDocument;
use App\Models\User;
use App\Models\WorkspaceMembership;
use App\TaxRegime;
use App\WorkspaceRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config(['filesystems.private_disk' => 'local', 'inertia.ssr.enabled' => false]);
    Storage::fake('local');
    Http::preventStrayRequests();
    $this->manager = User::factory()->withWorkspace()->create();
    $this->entity = LegalEntity::factory()->configured()->create([
        'workspace_id' => $this->manager->current_workspace_id,
        'legal_name' => 'Kianda Comercial, Lda.',
        'trade_name' => 'Kianda',
    ]);
    $this->tenant = [
        'workspace_id' => $this->entity->workspace_id,
        'legal_entity_id' => $this->entity->id,
    ];
    $this->tenant['establishment_id'] = Establishment::factory()->headOffice()->create($this->tenant)->id;
    $this->actingAs($this->manager);
});

test('preview renders a private one-page example without writing any logo, number or fiscal records', function (TaxRegime $regime) {
    $this->entity->update(['tax_regime' => $regime]);
    AgtConnection::factory()->create(['legal_entity_id' => $this->entity->id]);
    $this->get(route('onboarding'))->assertInertia(fn (Assert $page) => $page
        ->where('canUpdate', false)->where('canUpdateLogo', true)->where('company.has_logo', false));
    foreach (['factura', 'recibo'] as $kind) {
        $response = $this->get(route('company.logo.preview', $kind))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename="amostra-'.$kind.'.pdf"')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $pdf = $response->getContent();
        expect($pdf)->toStartWith('%PDF-')->not->toContain('/Subtype /Image', 'quiosqueagt')
            ->and(preg_match_all('~/Type\s*/Page\b~', $pdf))->toBe(1)
            ->and($response->headers->get('Cache-Control'))->toContain('no-store', 'private');
    }
    $this->get('/empresa/logotipo/amostra/guia')->assertNotFound();
    foreach (['fiscal_documents', 'fiscal_document_prints', 'document_print_styles'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
    expect($this->entity->fresh()->logo_path)->toBeNull()->and(Storage::disk('local')->allFiles())->toBeEmpty();
    Http::assertNothingSent();
})->with(TaxRegime::cases());

it('allows branding changes independently of a locked fiscal identity', function (WorkspaceRole $role) {
    WorkspaceMembership::query()->where('user_id', $this->manager->id)->sole()->update(['role' => $role]);
    $connection = AgtConnection::factory()->create(['legal_entity_id' => $this->entity->id]);
    $this->entity->update(['status' => LegalEntityStatus::Active]);
    expect($this->manager->can('update', $this->entity))->toBeFalse();
    $original = $this->entity->fresh()->only(['tax_identification_number', 'legal_name', 'tax_regime', 'status']);
    $this->post(route('company.logo.store'), ['logo' => UploadedFile::fake()->image('marca.png', 600, 180), 'tax_identification_number' => '1234'])
        ->assertSessionDoesntHaveErrors();
    $company = $this->entity->fresh();
    Storage::disk('local')->assertExists($company->logo_path);
    $this->get(route('company.logo.show'))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->delete(route('company.logo.destroy'))->assertSessionDoesntHaveErrors();
    expect($this->entity->fresh()->logo_path)->toBeNull()
        ->and($this->entity->fresh()->only(array_keys($original)))->toBe($original)
        ->and($connection->fresh()->status)->toBe($connection->status);
    Http::assertNothingSent();
})->with([WorkspaceRole::Owner, WorkspaceRole::Administrator]);

it('protects the preview and both writes against unauthorised accounts', function (string $reason) {
    match ($reason) {
        'viewer' => WorkspaceMembership::query()->where('user_id', $this->manager->id)->sole()->update(['role' => WorkspaceRole::Viewer]),
        'suspended' => $this->entity->update(['status' => LegalEntityStatus::Suspended]),
        'impersonation' => $this->withSession([(string) config('impersonation.session.impersonator') => User::factory()->supportStaff()->create()->id]),
    };
    $this->get(route('company.logo.preview', 'factura'))->assertForbidden();
    $this->post(route('company.logo.store'), ['logo' => UploadedFile::fake()->image('uma.png')])->assertForbidden();
    $this->delete(route('company.logo.destroy'))->assertForbidden();
    expect(Storage::disk('local')->allFiles())->toBeEmpty();
})->with(['viewer', 'suspended', 'impersonation']);

it('keeps the original branding of sent, issued and pre-versioned documents on every later replacement', function (bool $hadLogo) {
    $upload = fn () => $this->post(route('company.logo.store'), ['logo' => UploadedFile::fake()->image('marca.png', 520, 200)])->assertSessionDoesntHaveErrors();
    if ($hadLogo) {
        $upload();
    }
    $first = $this->entity->fresh()->logo_path;
    $invoice = FiscalDocument::factory()->issued()->create($this->tenant);
    $guide = TransportDocument::factory()->issued()->create($this->tenant);
    $sent = Quote::factory()->sent()->create($this->tenant);
    $draft = Quote::factory()->create($this->tenant);
    $other = FiscalDocument::factory()->issued()->create();
    $upload();
    $second = $this->entity->fresh()->logo_path;
    $this->assertDatabaseCount('document_print_styles', 3);
    $this->assertDatabaseMissing('document_print_styles', ['legal_entity_id' => $other->legal_entity_id]);
    $styles = app(DocumentPrintStyles::class);
    $newQuote = Quote::factory()->sent()->create($this->tenant);
    $styles->freeze($newQuote);
    $liveGuide = TransportDocument::factory()->issued()->create([...$this->tenant, 'document_no' => 'GT EXEMPLO/2', 'issue_sequence' => 2]);
    $styles->freeze($liveGuide);
    $this->delete(route('company.logo.destroy'))->assertSessionDoesntHaveErrors();
    $this->assertDatabaseCount('document_print_styles', 5);
    $upload();
    $third = $this->entity->fresh()->logo_path;
    foreach ([$guide, $sent] as $document) {
        expect($styles->forDocument($document))->toBe(['layout_version' => 'v1', 'logo_path' => $first]);
    }
    foreach ([$newQuote, $liveGuide] as $document) {
        expect($styles->forDocument($document))->toBe(['layout_version' => 'v2', 'logo_path' => $second]);
    }
    expect($styles->forDocument($draft->fresh()))->toBe(['layout_version' => 'v2', 'logo_path' => $third])
        ->and($styles->forDocument($invoice))->toBe(['layout_version' => 'v7', 'logo_path' => $first]);
    $record = app(FiscalDocumentPrints::class)->record($invoice);
    expect($record->logo_path)->toBe($first)->and($record->layout_version)->toBe('v7');
    $this->assertDatabaseCount('document_print_styles', 5);
    Storage::disk('local')->assertExists(array_values(array_filter([$first, $second, $third])));
})->with([true, false]);

it('keeps the uploaded logo ratio inside the same physical box on every sheet', function (int $width, int $height, float $mmWidth, float $mmHeight) {
    $bytes = UploadedFile::fake()->image('amostra.png', $width, $height)->get();
    expect(PrintFormat::logoBox('data:image/png;base64,'.base64_encode($bytes)))
        ->toBe(['width' => $mmWidth, 'height' => $mmHeight]);
})->with([[600, 200, 45.0, 15.0], [40, 200, 3.6, 18.0], [120, 120, 18.0, 18.0], [2000, 1, 45.0, .023]]);

it('spells prices and totals in Portuguese without rounding through floats', function (int $amount, string $words) {
    expect(KwanzaInWords::format($amount))->toBe($words);
})->with([
    [0, 'zero kwanzas'], [101, 'um kwanza e um cêntimo'], [-1234, 'menos doze kwanzas e trinta e quatro cêntimos'],
    [10000, 'cem kwanzas'], [124456, 'mil duzentos e quarenta e quatro kwanzas e cinquenta e seis cêntimos'],
    [100000000, 'um milhão de kwanzas'], [200000000099, 'dois mil milhões de kwanzas e noventa e nove cêntimos'],
]);
