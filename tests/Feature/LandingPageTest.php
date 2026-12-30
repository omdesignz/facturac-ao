<?php

use App\DataImportType;
use App\FiscalDocumentType;
use App\LegalDocumentType;
use App\Models\LegalDocument;
use App\Models\SubscriptionPackage;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Province;
use App\SubscriptionInterval;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Inertia\Testing\AssertableInertia as Assert;

test('a visitor without an account gets the landing page', function () {
    $this->get('/')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Landing')
            ->where('setupGuideUrl', config('user-guide.quick_start'))
        );
});

test('the landing page asks a first-time visitor about cookie choices', function () {
    LegalDocument::factory()->ofType(LegalDocumentType::Cookies)->create();

    $this->get('/')
        ->assertInertia(fn (Assert $page) => $page
            ->component('Landing')
            ->where('legal.cookie_consent_required', true)
            ->etc()
        );

    expect((string) file_get_contents(resource_path('js/pages/Landing.vue')))
        ->toContain("import CookieConsent from '@/components/CookieConsent.vue';")
        ->toContain('<CookieConsent sticky />');
});

test('the landing page proves itself with the real product and accessible motion', function () {
    $landing = (string) file_get_contents(resource_path('js/pages/Landing.vue'));
    $wordmark = (string) file_get_contents(resource_path('js/components/BrandWordmark.vue'));
    $showcase = (string) file_get_contents(resource_path('js/components/LandingShowcase.vue'));

    expect($landing)
        ->toContain("import BrandWordmark from '@/components/BrandWordmark.vue';")
        ->toContain('<LandingPractice')
        ->toContain('<LandingShowcase')
        ->toContain(':href="setupGuideUrl"')
        ->and($showcase)->toContain('Imagens da aplicação com dados de demonstração.')
        ->toContain('aria-label="Escolher ecrã da aplicação"')
        ->toContain(':aria-pressed="selected === index"')
        ->toContain('class="viewer dialog-panel"')
        ->toContain('prefers-reduced-motion: no-preference')
        ->and($wordmark)
        ->toContain('role="img"')
        ->toContain('@media (prefers-reduced-motion: reduce)');
});

test('the public inventory covers the fiscal types available to issue', function () {
    $landing = (string) file_get_contents(resource_path('js/pages/Landing.vue'));
    $inventory = str($landing)->after('const included:')->before("group: 'Gestão'");

    foreach (FiscalDocumentType::issuable() as $type) {
        expect((string) $inventory)->toMatch('/\b'.$type->value.'\b/');
    }
});

test('every product image exists, is described, and keeps its size reserved', function () {
    $landing = (string) file_get_contents(resource_path('js/pages/Landing.vue'));

    $landing .= file_get_contents(resource_path('js/components/LandingShowcase.vue'));
    $landing .= file_get_contents(resource_path('js/components/LandingPractice.vue'));

    preg_match_all('#/images/landing/[a-z0-9-]+\.webp#', $landing, $sources);

    expect($sources[0])->not->toBeEmpty();

    foreach (array_unique($sources[0]) as $source) {
        expect(public_path($source))->toBeFile()
            ->and(filesize(public_path($source)))->toBeLessThan(250 * 1024);
    }

    preg_match_all('/<img\b[^>]*>/s', $landing, $images);

    foreach ($images[0] as $image) {
        expect($image)->toContain('width=')->toContain('height=');

        if (str_contains($image, ':alt="view.alt"')) {
            preg_match_all("/alt: '([^']+)'/", $landing, $descriptions);
            expect($descriptions[1])->toHaveCount(3);

            foreach ($descriptions[1] as $description) {
                expect(mb_strlen($description))->toBeGreaterThan(10);
            }
        } else {
            expect($image)->toMatch('/alt="[^"]{10,}"/');
        }
    }
});

test('the phones are whole devices, so the app bar at the foot of the screen shows', function () {
    $landing = (string) file_get_contents(resource_path('js/pages/Landing.vue'));
    $device = (string) file_get_contents(resource_path('js/components/DevicePhone.vue'));

    expect($landing)
        ->toContain('kind="iphone"')
        ->toContain('kind="android"')
        ->not->toContain('-mb-16')
        ->and($device)
        ->toContain('device-status')
        ->toContain('device-camera')
        ->toContain('device-gesture');

    preg_match_all('/<DevicePhone\\b.*?\\/>/s', $landing, $phones);

    expect($phones[0])->not->toBeEmpty();

    foreach ($phones[0] as $phone) {
        expect($phone)->toContain(':width=')->toContain(':height=')->toMatch('/alt="[^"]{10,}"/');
    }
});

test('the homepage does not advertise SAF-T, which electronic invoicing does not require', function () {
    expect((string) file_get_contents(resource_path('js/pages/Landing.vue')))
        ->not->toContain('SAF-T')
        ->not->toContain('Facturas noutras moedas')
        ->toContain('Facturas e recibos em AOA (Kz).');
});

test('the catalogue lists document access without advertising SAF-T', function () {
    $this->seed(SubscriptionCatalogueSeeder::class);
    $this->get('/')->assertInertia(fn (Assert $page) => $page
        ->where('packages.0.monthly_document_limit', 100)
        ->where('packages.1.monthly_document_limit', 500)
        ->where('packages.2.monthly_document_limit', null)
        ->where('plans.0.monthly_document_limit', 100));

    $features = SubscriptionPackage::query()->pluck('features')->flatten();

    expect($features)->toContain('Consulta dos documentos emitidos')
        ->and($features->filter(fn (string $feature): bool => str_contains($feature, 'SAF-T')))->toBeEmpty();
});

test('the page keeps the wording it chose to drop out of the copy', function () {
    $page = (string) file_get_contents(resource_path('js/pages/Landing.vue'));

    foreach ([
        'Sem cartão',
        'sem cartão',
        'Emita facturas electrónicas em Angola',
        'Experimente primeiro. Decida depois.',
        'Tudo o que a AGT pede',
        'Feito para o que acontece',
        'sempre acabou em',
        'nem devia',
    ] as $phrase) {
        expect($page)->not->toContain($phrase);
    }
});

test('the wordmark is drawn as outlines so it never depends on a font file', function () {
    // Century Gothic is licensed for documents, not for serving to browsers, so
    // the logo has to be artwork rather than text set in the typeface.
    $wordmark = (string) file_get_contents(resource_path('js/components/BrandWordmark.vue'));

    expect($wordmark)
        ->toContain('<path')
        ->toContain('class="wordmark-dot"')
        ->not->toContain('<text')
        ->not->toContain('font-family');
});

test('someone already signed in is sent to their dashboard', function () {
    // They did not come to the root to be sold the thing they already pay for.
    $this->actingAs(User::factory()->withWorkspace('VAP Landing')->create())
        ->get('/')
        ->assertRedirect(route('dashboard'));
});

test('the page counts the provinces rather than stating a number', function () {
    $current = count(array_filter(
        Province::cases(),
        fn (Province $province): bool => $province->isCurrent(),
    ));

    $this->get('/')
        ->assertInertia(fn (Assert $page) => $page
            ->where('provinceCount', $current)
            ->etc()
        );
});

test('no price is shown while none is published', function () {
    /*
     * A price is a commercial promise. With nothing in the plans table the page
     * has nothing to promise, and inventing a figure to fill the section would
     * be worse than leaving it empty.
     */
    $this->get('/')
        ->assertInertia(fn (Assert $page) => $page->where('plans', [])->etc());
});

test('a published plan reaches the page as it was recorded', function () {
    SubscriptionPlan::query()->create([
        'code' => 'balcao',
        'name' => 'Balcão',
        'summary' => 'Para quem factura sozinho.',
        'amount_minor' => 750_000,
        'currency_code' => 'AOA',
        'interval' => SubscriptionInterval::Monthly,
        'trial_days' => 14,
        'features' => ['Facturas ilimitadas', 'SAF-T (AO)'],
        'is_active' => true,
        'sort_order' => 1,
    ]);

    $this->get('/')
        ->assertInertia(fn (Assert $page) => $page
            ->where('plans.0.name', 'Balcão')
            ->where('plans.0.amount', '7 500')
            ->where('plans.0.currency', 'AOA')
            ->where('plans.0.features.0', 'Facturas ilimitadas')
            ->etc()
        );
});

test('a withdrawn plan is not advertised', function () {
    SubscriptionPlan::query()->create([
        'code' => 'antigo',
        'name' => 'Plano antigo',
        'amount_minor' => 100_000,
        'currency_code' => 'AOA',
        'interval' => SubscriptionInterval::Monthly,
        'trial_days' => 0,
        'is_active' => false,
        'sort_order' => 9,
    ]);

    $this->get('/')
        ->assertInertia(fn (Assert $page) => $page->where('plans', [])->etc());
});

test('the legal pages the footer points at open without an account', function () {
    // A footer link that 404s is worse than no footer link, and someone still
    // deciding whether to sign up has to be able to read the terms first.
    foreach (LegalDocumentType::cases() as $type) {
        // Publishing is deliberately not mass-assignable, so it is a separate
        // and visible act rather than a field someone can post.
        LegalDocument::query()->create([
            'type' => $type,
            'version' => 1,
            'title' => $type->value,
            'body' => 'Conteúdo de exemplo.',
            'effective_at' => now()->subDay(),
        ])->forceFill(['published_at' => now()->subDay()])->save();
    }

    foreach (LegalDocumentType::cases() as $type) {
        $this->get('/'.$type->slug())->assertOk();
    }
});

test('the migration copy promises only what the import accepts', function () {
    $page = (string) file_get_contents(resource_path('js/pages/Landing.vue'));

    // Customers and catalogue items are what an import can bring in. If that
    // list grows, the page can say so; until then it must not promise debts.
    expect(array_map(fn (DataImportType $type): string => $type->value, DataImportType::cases()))
        ->toBe(['customers', 'catalogue_items'])
        ->and($page)->toContain('Clientes e artigos mudam')
        ->toContain('Clientes e artigos ficam prontos para facturar')
        ->not->toContain('artigos e dívidas');
});

test('the counter section sells the till with four promises and nothing it cannot keep', function () {
    $page = (string) file_get_contents(resource_path('js/pages/Landing.vue'));

    expect($page)
        ->toContain('id="balcao"')
        ->toContain('<!-- ------------------------------------------------------- counter -->')
        ->toContain('Ao balcão, é tocar e cobrar')
        ->toContain('Toque no artigo ou leia o código de barras.')
        ->toContain('Numerário com troco calculado, Multicaixa ou transferência.')
        ->toContain('O stock desce sozinho a cada venda.')
        ->toContain('Abre e fecha a caixa com a contagem do dinheiro.')
        ->toContain('O talão sai em impressoras térmicas de 80 mm.')
        // The till is shown as the real screen, described for a screen reader.
        ->toContain('/images/landing/till-1440.webp')
        ->toContain('O ponto de venda da aplicação')
        // The till is reachable from the footer, but the header keeps four links.
        ->toContain("{ href: '#balcao', label: 'Ponto de venda' }")
        ->toContain('v-for="section in footerSections"');

    // Nothing the till cannot do today: no selling without a connection, and no
    // card terminal wired into the sale. Multicaixa is recorded as a payment.
    foreach (['offline', 'sem internet', 'TPA integrado'] as $claim) {
        expect(mb_strtolower($page))->not->toContain(mb_strtolower($claim));
    }
});

test('the counter shows up as a situation, a feature and a section that agree', function () {
    $page = (string) file_get_contents(resource_path('js/pages/Landing.vue'));

    $practice = (string) file_get_contents(resource_path('js/components/LandingPractice.vue'));

    expect($practice)
        ->toContain("id: 'counter'")
        ->toContain('Quanto tem de dar de troco?')
        ->toContain('prepara o talão para impressão')
        ->and($page)
        ->toContain('O talão sai em impressoras térmicas de 80 mm.')
        // Listed first under "Gestão".
        ->toContain("group: 'Gestão',\n        items: [\n            'Ponto de venda com abertura e fecho de caixa',")
        // The header links stay at four.
        ->toContain("{ href: '#perguntas', label: 'Perguntas' },\n];");

    expect(strpos($practice, "id: 'counter'"))
        ->toBeGreaterThan(strpos($practice, "id: 'sale'"))
        ->toBeLessThan(strpos($practice, "id: 'balance'"))
        // The counter sits between the phone and the migration banner.
        ->and(strpos($page, 'id="pequenos"'))->toBeLessThan(strpos($page, 'id="balcao"'))
        ->and(strpos($page, 'id="balcao"'))->toBeLessThan(strpos($page, 'id="mudar"'));
});

test('no package is advertised while none is published', function () {
    $this->get('/')
        ->assertInertia(fn (Assert $page) => $page->where('packages', [])->etc());
});

test('a published package reaches the page with prices already worked out by the server', function () {
    SubscriptionPackage::factory()->featured()->withPlans([
        'monthly' => 12_500_00,
        'quarterly' => 34_875_00,
        'annual' => 127_500_00,
    ])->create(['name' => 'Essencial', 'trial_days' => 14, 'features' => ['Facturas ilimitadas']]);

    $this->get('/')
        ->assertInertia(fn (Assert $page) => $page
            ->where('packages.0.name', 'Essencial')
            ->where('packages.0.is_featured', true)
            ->where('packages.0.trial_days', 14)
            ->where('packages.0.features', ['Facturas ilimitadas'])
            ->where('packages.0.prices.0.amount', '12 500')
            ->where('packages.0.prices.1.amount', '34 875')
            ->where('packages.0.prices.1.monthly_equivalent', '11 625')
            ->where('packages.0.prices.1.saving_percentage', 7)
            ->where('packages.0.prices.2.period_label', 'por ano')
            ->where('packages.0.prices.2.saving_percentage', 15)
            ->etc()
        );
});

test('the page offers only the payment periods a package really sells', function () {
    SubscriptionPackage::factory()->withPlans(['monthly' => 10_000_00, 'annual' => 100_000_00])->create();

    $this->get('/')
        ->assertInertia(fn (Assert $page) => $page
            ->has('packages.0.prices', 2)
            ->where('packages.0.prices.0.interval', 'monthly')
            ->where('packages.0.prices.1.interval', 'annual')
            ->etc()
        );
});

test('a withdrawn package is not advertised', function () {
    SubscriptionPackage::factory()->inactive()->withPlans()->create();

    $this->get('/')
        ->assertInertia(fn (Assert $page) => $page->where('packages', [])->etc());
});

test('the pricing section shows packages with the shared period switch and keeps its honest fallback', function () {
    $page = (string) file_get_contents(resource_path('js/pages/Landing.vue'));

    expect($page)
        ->toContain('id="precos"')
        ->toContain('<PeriodSwitch')
        ->toContain('v-if="packages.length > 0"')
        ->toContain('v-else-if="plans.length > 0"')
        // The fallback that states what is true when no price is published is untouched.
        ->toContain('v-for="assurance in openingAnAccount"')
        ->toContain('Recomendado')
        // Prices come formatted by the server; the page never works one out.
        ->toContain('card.price.amount')
        ->toContain('card.price.monthly_equivalent')
        ->not->toContain('amount_minor');
});

test('links to the homepage carry a share card that names the certification', function () {
    $html = (string) $this->get('/')->assertOk()->getContent();

    expect($html)->toContain('property="og:image" content="'.url('/brand/share-card.png').'"')
        ->toContain('property="og:image:width" content="1200"')
        ->toContain('name="twitter:image"')
        ->toContain('rel="canonical"')
        ->and(file_exists(public_path('brand/share-card.png')))->toBeTrue()
        ->and(getimagesize(public_path('brand/share-card.png'))[0])->toBe(1200);

    expect($html)->toContain('property="og:title" content="facturac.ao · Facturação electrónica para Angola"')
        ->toContain('name="twitter:card" content="summary_large_image"')
        ->toContain('FE/419/AGT/2026');
});

test('every call to open an account says the same thing', function () {
    $page = (string) file_get_contents(resource_path('js/pages/Landing.vue'));

    foreach (['Mudar agora', 'Começar a mudança', 'Experimentar grátis', 'Abrir conta grátis'] as $retired) {
        expect($page)->not->toContain($retired);
    }

    expect(substr_count($page, 'Comece grátis'))->toBeGreaterThanOrEqual(6);
});

test('the homepage presents a usable demonstration before certification and prices', function () {
    $page = file_get_contents(resource_path('js/pages/Landing.vue'));

    // The headline names the customer's work. The certificate and its source
    // are available separately from the product demonstration.
    expect($page)
        ->toContain('Facture e saiba')
        ->toContain('quem lhe deve')
        ->toContain('Folha Tributária da AGT')
        ->not->toContain('daysUntilMandatory')
        ->not->toContain('Continua a facturar.')
        ->toContain('Software de facturação certificado pela AGT')
        ->not->toContain('Facture com software certificado pela AGT');

    $practice = file_get_contents(resource_path('js/components/LandingPractice.vue'));

    expect($practice)
        ->toContain('aria-label="Escolher um momento do negócio"')
        ->toContain('role="tablist"')
        ->toContain('aria-controls="momento-detalhe"')
        ->toContain('id="momento-detalhe"')
        ->toContain('role="tabpanel"')
        ->toContain('Exemplo sem valor fiscal')
        ->toContain('prefers-reduced-motion: no-preference');

    // Make the AGT source reachable from the first screen before showing prices.
    expect($page)->toContain('href="#prazo"');
    expect(strpos($page, 'id="momentos"'))->toBeLessThan(strpos($page, 'id="prazo"'));
    expect(strpos($page, 'id="prazo"'))->toBeLessThan(strpos($page, 'id="precos"'));
});

test('the certification line names the certificate and version but not its issue date', function () {
    $page = (string) file_get_contents(resource_path('js/pages/Landing.vue'));

    expect($page)->toContain("number: 'FE/419/AGT/2026'")
        ->toContain("version: '1.1.0'")
        ->not->toContain('28/10/2026')
        ->not->toContain('issuedOn');
});
