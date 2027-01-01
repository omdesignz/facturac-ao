<?php

use App\Fiscal\Documents\DocumentPrintStyles;
use App\Fiscal\Documents\FiscalDocumentPrints;
use App\Fiscal\Documents\KwanzaInWords;
use App\Fiscal\Documents\PrintFormat;
use App\FiscalDocumentType;
use App\LegalEntityStatus;
use App\Models\AgtConnection;
use App\Models\Establishment;
use App\Models\FiscalDocument;
use App\Models\FiscalSeries;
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
use Illuminate\Support\Facades\View;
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

test('all seven private PDFs use the current profile and only simulated verification details', function (TaxRegime $regime) {
    $this->entity->update(['tax_regime' => $regime]);
    $series = FiscalSeries::factory()->create($this->tenant);
    $workspace = $this->manager->currentWorkspace;
    $this->get(route('onboarding'))->assertInertia(fn (Assert $page) => $page->where('documentSamples', FiscalDocumentType::seriesOptions()));
    $rendered = [];
    View::composer(['documents.pdf.v11.invoice', 'documents.pdf.v11.receipt'], function (Illuminate\View\View $view) use (&$rendered): void {
        $rendered = $view->getData();
    });
    $references = [];
    foreach (['FT', 'FR', 'TV', 'GF', 'RG', 'NC', 'ND'] as $type) {
        $response = $this->get(route('company.sample', [$workspace->public_id, $type]))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename="amostra-'.$type.'.pdf"')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $pdf = $response->getContent();
        $document = $rendered['document'];
        $proof = $document['authenticity'];
        expect($pdf)->toStartWith('%PDF-')->toContain('/Subtype /Image')
            ->and(preg_match_all('~/Type\s*/Page\b~', $pdf))->toBe(1)
            ->and($response->headers->get('Cache-Control'))->toContain('no-store', 'private')
            ->and($document['document_no'])->toBe($type.' · Amostra sem valor fiscal')
            ->and($document['company']['legal_name'])->toBe($this->entity->legal_name)
            ->and($document['company'])->not->toHaveKey('bank_iban')
            ->and($document['issued_at'])->toBeNull()
            ->and($document['totals']['settled_minor'])->toBe(in_array($type, ['FR', 'TV'], true) ? $document['totals']['gross_minor'] : 0)
            ->and($document['totals']['tax_minor'] > 0)->toBe($regime === TaxRegime::General)
            ->and($proof)->not->toHaveKey('verification_url')
            ->and($proof['signature_reference'])->toStartWith('FE-DEMO-')
            ->and($proof['full_digest'])->toMatch('/^[0-9a-f]{64}$/')
            ->and($rendered['settlements'] !== [])->toBe($type === 'RG')
            ->and($document['lines'][0]['operation_date'] ?? null)->toBe($type === 'GF' ? now('Africa/Luanda')->toDateString() : null)
            ->and($document['references_document_no'])->toBe(in_array($type, ['NC', 'ND'], true) ? 'FT de exemplo' : null);
        $references[] = $proof['signature_reference'];
    }
    expect(array_unique($references))->toHaveCount(7)
        ->and($series->fresh()->next_number)->toBe(1)
        ->and(Storage::disk('local')->allFiles())->toBeEmpty();
    foreach (['fiscal_documents', 'fiscal_document_prints', 'fiscal_document_events', 'agt_submissions', 'document_print_styles'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
    Http::assertNothingSent();
})->with(TaxRegime::cases());

test('a PDF sample uses the saved logo and rejects stale workspace tabs and unsupported types', function () {
    $company = $this->manager->currentWorkspace->public_id;
    $other = User::factory()->withWorkspace()->create()->currentWorkspace->public_id;
    $this->get(route('company.sample', [$other, 'FT']))->assertNotFound();
    $this->get(route('company.sample', [$company, 'FA']))->assertNotFound();
    $this->post(route('company.logo.store'), ['logo' => UploadedFile::fake()->image('marca.png', 330, 90)])
        ->assertSessionDoesntHaveErrors();
    $pdf = $this->get(route('company.sample', [$company, 'FT']))->assertOk()->getContent();
    expect(substr_count($pdf, '/Subtype /Image'))->toBeGreaterThanOrEqual(2);
    Http::assertNothingSent();
});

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
    $this->get(route('company.sample', [$this->manager->currentWorkspace->public_id, 'FT']))->assertForbidden();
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
