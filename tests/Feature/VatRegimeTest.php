<?php

use App\Fiscal\Agt\Support\CanonicalJson;
use App\Fiscal\Documents\FiscalDocumentPdf;
use App\Fiscal\Documents\FiscalDocumentPresenter;
use App\Fiscal\Documents\PrintFormat;
use App\Fiscal\Documents\V2_0\FiscalDocumentPayloadBuilder;
use App\Fiscal\SupportedTaxTreatment;
use App\FiscalDocumentStatus;
use App\Models\AgtSubmission;
use App\Models\Customer;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentPrint;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../TaxpayerLookupFixtures.php';

test('company onboarding drives catalogue, FT draft and unsigned AGT preview without issuing', function (string $regime, string $choice, string $code, ?string $reason, int $tax, string $operation, string $province): void {
    Queue::fake();
    fakeActiveTaxpayer($regime);
    $user = User::factory()->withWorkspace('Empresa de demonstração')->create();
    $this->actingAs($user)->put(route('onboarding.update'), [
        'legal_name' => 'Exemplo Fiscal, Lda.', 'trade_name' => null, 'tax_identification_number' => '5412345678',
        'tax_regime' => $regime, 'tax_regime_confirmed' => true, 'main_cae_code' => '46900', 'establishment_code' => 'SEDE',
        'establishment_name' => 'Sede', 'address_line' => 'Rua de exemplo, 1', 'municipality' => 'Exemplo', 'province_code' => $province,
    ])->assertSessionHasNoErrors();
    $entity = $user->currentWorkspace->legalEntities()->sole();
    $office = $entity->establishments()->sole();
    $customer = Customer::factory()->create(['legal_entity_id' => $entity->id, 'workspace_id' => $entity->workspace_id]);
    $default = match ($regime) {
        'general' => 'IVA_NOR_14','simplified' => 'IVA_ISE_M00','exclusion' => 'IVA_ISE_M04'
    };
    $this->get(route('invoices.create'))->assertInertia(fn (Assert $page) => $page
        ->where('document.lines.0.tax_treatment', $default)
        ->where('taxTreatments', fn ($items) => in_array($choice, collect($items)->pluck('value')->all(), true)
            && ($regime === 'general' ? collect($items)->whereIn('value', ['IVA_ISE_M00', 'IVA_ISE_M04'])->isEmpty() : count($items) === 1)));
    $treatment = SupportedTaxTreatment::from($choice);
    $this->post(route('catalogue.store'), [
        'code' => 'ART1', 'type' => $operation === 'TB' ? 'product' : 'service', 'name' => 'Exemplo', 'unit_of_measure' => 'UN',
        'unit_price' => '100.00', 'is_active' => true, 'tracks_stock' => false,
        ...($choice === $default ? [] : ['tax_type' => 'IVA', 'tax_code' => $code, 'tax_percentage' => $treatment->percentage(), 'tax_exemption_code' => $reason]),
    ])->assertSessionHasNoErrors();
    $item = $entity->catalogueItems()->sole();
    expect($item->tax_code)->toBe($code)->and($item->tax_exemption_code)->toBe($reason);
    $payload = ['document_type' => 'FT', 'document_date' => now('Africa/Luanda')->toDateString(),
        'due_date' => now('Africa/Luanda')->addDay()->toDateString(), 'currency_code' => 'AOA',
        'establishment_public_id' => $office->public_id, 'customer_public_id' => $customer->public_id,
        'customer' => ['name' => $customer->name, 'tax_identification_number' => $customer->tax_identification_number, 'country_code' => 'AO'],
        'lines' => [['operation_type' => $operation, 'product_code' => $item->code, 'product_description' => $item->name,
            'quantity' => '1', 'unit_of_measure' => 'UN', 'unit_price' => '100.00', 'discount_percentage' => '0',
            'tax' => ['type' => $item->tax_type, 'code' => $item->tax_code, 'percentage' => $item->tax_percentage, 'exemption_code' => $item->tax_exemption_code]]]];
    $bad = $payload;
    $bad['lines'][0]['tax'] = ($regime === 'general' ? SupportedTaxTreatment::VatExemptSimplified : SupportedTaxTreatment::VatNormal14)->profile();
    $this->post(route('invoices.store'), $bad)->assertSessionHasErrors('lines.0.tax.percentage');
    $bad['lines'][0]['tax'] = ['type' => 'IVA', 'code' => 'ISE', 'percentage' => '0', 'exemption_code' => 'M02'];
    $this->post(route('invoices.store'), $bad)->assertSessionHasErrors('lines.0.tax.percentage');
    expect(FiscalDocument::count())->toBe(0);
    $this->post(route('invoices.store'), $payload)->assertSessionHasNoErrors();
    if ($treatment->operation()) {
        $wrong = $payload;
        $wrong['lines'][0]['operation_type'] = 'SG';
        $this->post(route('invoices.store'), $wrong)->assertSessionHasErrors('lines.0.tax.percentage');
    }
    $draft = FiscalDocument::query()->with(['lines.taxes', 'legalEntity', 'settlements', 'withholdings'])->sole();
    expect($draft->tax_payable_minor)->toBe($tax)->and($draft->gross_total_minor)->toBe(10000 + $tax);
    $preview = clone $draft;
    $preview->forceFill(['status' => FiscalDocumentStatus::Issued, 'document_no' => 'SIMULACAO-SEM-VALOR', 'system_entry_at' => now()]);
    $wire = app(FiscalDocumentPayloadBuilder::class)->document($preview);
    $data = json_decode(app(CanonicalJson::class)->encode($wire), true, flags: JSON_THROW_ON_ERROR);
    $vat = $data['lines'][0]['taxes'][0];
    expect($vat['taxCode'])->toBe($code)->and($vat['taxExemptionCode'] ?? null)->toBe($reason)
        ->and($vat['taxCountryRegion'])->toBe($province === 'CAB' ? 'AO-CAB' : 'AO')
        ->and($vat['taxPercentage'] ?? null)->toBe($tax === 0 ? null : intdiv($tax, 100))
        ->and($vat['taxContribution'])->toEqual($tax / 100);
    expect($draft->refresh()->document_no)->toBeNull()->and($draft->status)->toBe(FiscalDocumentStatus::Draft)
        ->and(AgtSubmission::count())->toBe(0)->and($entity->fiscalSeries()->count())->toBe(0);
    if ($reason !== null) {
        $notice = $treatment->reason();
        $preview->forceFill(['issued_at' => now(), 'software_validation_number' => 'DEMO', 'document_payload_sha256' => hash('sha256', 'simulation')]);
        $preview->setRelation('establishment', $office);
        $presenter = app(FiscalDocumentPresenter::class);
        $record = new FiscalDocumentPrint(['layout_version' => 'v7', 'issuer' => [
            'legal_name' => $entity->legal_name, 'trade_name' => null, 'tax_identification_number' => $entity->tax_identification_number,
            'establishment' => 'Sede', 'address_line' => 'Rua de exemplo', 'municipality' => 'Luanda', 'province_code' => $province,
            'vat_notice' => SupportedTaxTreatment::forCompany($entity)->reason(), 'support_email' => null,
            'bank_name' => null, 'bank_account_holder' => null, 'bank_iban' => null, 'bank_account_number' => null,
        ]]);
        $data = $presenter->forPrint($preview, $record);
        expect($data['lines'][0]['tax_reason'])->toBe($notice);
        $format = app(PrintFormat::class);
        $html = view('documents.pdf.v7.invoice', ['document' => $data, 'settlements' => [], 'logo' => null,
            'money' => $format->money(...), 'number' => $format->decimal(...), 'percent' => $format->percent(...)])->render();
        expect(app(FiscalDocumentPdf::class)->render($preview, $record))->toStartWith('%PDF-');
        expect($html)->toContain($notice, $reason);
    }
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->method() === 'GET' && str_ends_with($request->url(), 'numeroDocumento=5412345678'));
})->with([
    ['general', 'IVA_NOR_14', 'NOR', null, 1400, 'TB', 'LUA'],
    ['general', 'IVA_INT_7', 'INT', null, 700, 'SHS', 'LUA'],
    ['general', 'IVA_RED_5', 'RED', null, 500, 'TB', 'LUA'],
    ['general', 'IVA_RED_1', 'RED', null, 100, 'TB', 'CAB'],
    ['general', 'IVA_ISE_M21', 'ISE', 'M21', 0, 'SE', 'LUA'],
    ['general', 'IVA_ISE_M38', 'ISE', 'M38', 0, 'STP', 'LUA'],
    ['simplified', 'IVA_ISE_M00', 'ISE', 'M00', 0, 'TB', 'LUA'],
    ['exclusion', 'IVA_ISE_M04', 'ISE', 'M04', 0, 'TB', 'LUA'],
]);
