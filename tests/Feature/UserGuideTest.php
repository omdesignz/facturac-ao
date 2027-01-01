<?php

use App\FiscalDocumentType;
use App\Models\User;
use App\TransportDocumentType;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

test('the guide explains AGT lookup, missing data, status checks and client naming', function (): void {
    $chapters = collect(config('user-guide.chapters'))->keyBy('id');
    $content = $chapters->pluck('steps')->flatten(1)->pluck('body')->implode(' ');
    expect($content)->toContain('preenche o nome e o regime de IVA', 'Se a consulta falhar ou faltar o regime', 'Um NIF inactivo')
        ->toContain('BI do titular', 'O NIF de consumidor final não identifica a empresa', 'volta a consultar a AGT diariamente')
        ->and($chapters['pos']['steps'][1]['body'])->toContain('grelha', 'lista', 'F2', 'Ver venda', 'F9')
        ->and($chapters['pos']['steps'][2]['body'])->toContain('Turno', 'Fechar caixa')
        ->and($chapters['clientes']['steps'][0]['body'])->toContain('Novo cliente', 'Usar o nome da AGT', 'outros países')
        ->and($chapters['documentos']['tip'])->toContain('25 documentos', 'ficheiro ZIP', 'Escolher', 'Lembrar', 'não envia mensagens')
        ->and(collect($chapters['caixa-agt']['screenshots'])->pluck('instruction')->implode(' '))->toContain('Se a AGT não enviar as linhas', 'Voltar à lista', 'original', 'Abrir documento na AGT', 'verificar a validade', 'Portal do Contribuinte', 'NIF do emitente e o número da factura')
        ->and($chapters['caixa-agt']['steps'][2]['body'])->toContain('nome do fornecedor na AGT pelo NIF', 'nome, NIF ou número', 'até 10 facturas', 'Juntar ou Retirar', 'entre pesquisas', 'Rever selecção', 'Ver todas')
        ->and($chapters['caixa-agt']['tip'])->toContain('não cria despesas', '20 minutos')
        ->and($chapters['caixa-agt']['answer'])->toContain('reutiliza o fornecedor pelo NIF', 'não duplica a factura', 'despesas do mês', 'totais por moeda');
});

test('the guide and printable manual explain the optional reminder and the fiscal safeguards', function (): void {
    $this->actingAs(User::factory()->create())
        ->get(route('help.guide.index', ['chapter' => 'saft']))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('guide.edition', '2027.01')
        ->where('selectedChapter', 'saft')
        ->where('progressKey', 'facturac.guide.2026.12.'.auth()->id()));

    $guide = config('user-guide');
    $chapters = collect($guide['chapters'])->keyBy('id');
    $html = view('help.guide-pdf', ['guide' => $guide, 'logo' => public_path('brand/facturac-ao.svg')])->render();
    foreach ([
        'comecar' => ['opcional', '48 horas', 'Cancelar lembrete', 'Continuar com Google', 'Google Workspace'],
        'documentos' => ['AOA (Kz)', 'Novo rascunho em AOA', 'desconto', 'documentos já emitidos'],
        'saft' => [
            'Produção', 'Testes', 'Rever período', 'Descarregar ficheiro de testes', 'TESTE_SAFT_AO_',
            'NIF do produtor', 'campo 1.15', 'certificado electrónico', 'Monitor AGT',
            'já emite facturas electrónicas', 'Regime Geral ou Simplificado do IVA', 'contabilidade e inventário',
        ],
        'fecho' => ['apenas de produção'],
        'seguranca' => ['documentos.csv', '«pago»', '«desconto»', 'segundo factor', 'Esqueceu-se?'],
    ] as $id => $messages) {
        expect(json_encode($chapters[$id], JSON_UNESCAPED_UNICODE))->toContain(...$messages);
        expect($html)->toContain(...$messages);
    }
});

test('the guide and PDF require an authenticated account', function () {
    $this->get(route('help.guide.index'))->assertRedirect(route('login'));
    $this->get(route('help.guide.pdf'))->assertRedirect(route('login'));
});

test('the guide is available before workspace setup and contains complete linked workflows', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('help.guide.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Help/Guide')
            ->where('selectedChapter', null)
            ->where('progressKey', 'facturac.guide.2026.12.'.$user->id)
            ->has('guide.chapters', 27)
            ->where('guide.chapters.17.id', 'caixa-agt')
            ->where('guide.chapters.8.id', 'iva')
            ->where('guide.chapters.0.url', route('onboarding'))
        );

    $chapters = config('user-guide.chapters');
    $ids = array_column($chapters, 'id');
    expect(array_unique($ids))->toHaveCount(count($chapters));
    foreach ($chapters as $chapter) {
        expect($chapter['title'])->not->toBeEmpty()
            ->and($chapter['summary'])->not->toBeEmpty()
            ->and($chapter['steps'])->toHaveCount(3)
            ->and($chapter['checklist'])->toHaveCount(3)
            ->and($chapter['tip'])->not->toBeEmpty()
            ->and($chapter['answer'])->not->toBeEmpty()
            ->and(Route::getRoutes()->getByName($chapter['route'])?->methods())->toContain('GET');
        foreach ($chapter['related'] as $related) {
            expect($ids)->toContain($related);
        }
    }
});

test('the guide opens on its home, shelving every chapter under a described topic', function () {
    $guide = config('user-guide');
    $ids = array_column($guide['chapters'], 'id');
    $ordered = collect($guide['chapters'])->groupBy('category');
    expect($ordered->keys()->all())->toBe(array_keys($guide['categories']))
        ->and($ordered->flatten(1)->pluck('id')->all())->toBe($ids);

    foreach ($guide['chapters'] as $chapter) {
        expect($guide['categories'])->toHaveKey($chapter['category']);
    }
    foreach ($guide['categories'] as $description) {
        expect($description)->not->toBeEmpty();
    }
    foreach ($guide['popular'] as $task) {
        expect($ids)->toContain($task['chapter'])
            ->and($task['label'])->not->toBeEmpty();
    }

    $this->actingAs(User::factory()->create())
        ->get(route('help.guide.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('selectedChapter', null)
            ->where('guide.categories', $guide['categories'])
            ->where('guide.popular', $guide['popular'])
        );
});

test('chapters can be deep linked and invalid chapters are rejected', function () {
    $this->actingAs(User::factory()->create());
    $this->get(route('help.guide.index', ['chapter' => 'pos']))
        ->assertOk()->assertInertia(fn (Assert $page) => $page->where('selectedChapter', 'pos'));
    $this->get(route('help.guide.index', ['chapter' => 'missing']))->assertNotFound();
    $this->get(route('help.guide.index', ['chapter' => ['pos']]))->assertNotFound();
});

test('the representative can follow key verification and series setup without a test invoice', function () {
    $chapters = collect(config('user-guide.chapters'));
    $chapter = $chapters->firstWhere('id', 'empreendedor-agt');

    $this->actingAs(User::factory()->create())
        ->get(route('help.guide.index', ['chapter' => $chapter['id']]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('selectedChapter', 'empreendedor-agt')
            ->where('guide.chapters.2.id', 'empreendedor-agt')
            ->where('guide.chapters.2.url', route('agt.connection.show'))
            ->where('guide.chapters.2.tip', $chapter['tip'])
        );

    expect($chapters->firstWhere('id', 'comecar')['related'])->toContain($chapter['id'])
        ->and($chapters->firstWhere('id', 'empresa')['related'])->toContain($chapter['id'])
        ->and($chapter['summary'])->toContain('empreendedores individuais')
        ->and($chapter['steps'][0]['body'])->toContain('Espaço do Contribuinte', 'Detalhes da adesão', 'ACTIVA', 'SOFTWARE',
            'Rota de Callback em branco', 'Se o Portal exigir um endereço, peça apoio')
        ->and($chapters->firstWhere('id', 'empresa')['screenshots'][1]['instruction'])->toContain('Número da agência na AGT', 'zeros iniciais')
        ->and($chapter['steps'][1]['body'])->toContain('Verificar com a AGT', 'não cria uma série')
        ->and($chapter['steps'][2]['body'])->toContain('Cada estabelecimento usa as suas séries', 'Aprovar e pedir série', 'sem emitir factura', '1 de Janeiro')
        ->and($chapter['tip'])->toContain('chave privada fica no dispositivo', 'passkey', 'Nunca a envie')
        ->and(collect($chapter['screenshots'])->last()['instruction'])->toContain('Aprovar simulação')
        ->and(json_encode($chapter, JSON_UNESCAPED_UNICODE))->not->toContain('factura de teste', 'associação preparada', 'homologação');

    $html = view('help.guide-pdf', ['guide' => config('user-guide'), 'logo' => public_path('brand/facturac-ao.svg')])->render();
    expect($html)->toContain('href="#empreendedor-agt"', 'name="empreendedor-agt"', e($chapter['title']), e($chapter['summary']), e($chapter['tip']), e($chapter['answer']));
    foreach ($chapter['steps'] as $step) {
        expect($html)->toContain(e($step['title']), e($step['body']));
    }
});

test('the plan guide distinguishes free activation from a confirmed payment in the app and manual', function (): void {
    $guide = config('user-guide');
    $chapters = collect($guide['chapters'])->keyBy('id');
    $plans = $chapters['planos'];

    $this->actingAs(User::factory()->create())
        ->get(route('help.guide.index', ['chapter' => 'planos']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('selectedChapter', 'planos')
            ->where('guide.chapters.3.id', 'planos')
            ->where('guide.chapters.3.url', route('billing.show'))
            ->has('guide.chapters.3.screenshots', 7));

    expect(array_column($guide['popular'], 'chapter'))->toContain('planos')
        ->and($chapters['comecar']['related'])->toContain('planos')
        ->and($chapters['seguranca']['related'])->toContain('planos')
        ->and($plans['steps'][0]['body'])->toContain('experiência', 'proprietário ou administrador', 'dois passos')
        ->and($plans['steps'][1]['body'])->toContain('Essencial', 'Negócio', 'Avançado', 'limite mensal', '0 Kz')
        ->and($plans['steps'][2]['body'])->toContain('Continuar na WiPay', 'Aguarde a confirmação')
        ->and($plans['tip'])->toContain('mesmo plano e período', 'dias restantes')
        ->and($plans['answer'])->toContain('Histórico de cobranças');

    $printed = view('help.guide-pdf', ['guide' => $guide, 'logo' => public_path('brand/facturac-ao.svg')])->render();
    expect($printed)->toContain('href="#planos"', 'name="planos"', 'AMOSTRA é um exemplo fictício', 'Activar 90 dias grátis', '0 Kz', 'WiPay estiver disponível');
    foreach ($plans['screenshots'] as $screenshot) {
        expect($printed)->toContain(e($screenshot['title']), e($screenshot['instruction']), $screenshot['src'])
            ->not->toContain($screenshot['mobile']['src']);
    }
});

test('site billing and representatives have searchable chapters with matching private manual instructions', function (): void {
    $this->actingAs(User::factory()->create());
    $guide = config('user-guide');
    $chapters = collect($guide['chapters'])->keyBy('id');
    $printed = view('help.guide-pdf', ['guide' => $guide, 'logo' => public_path('brand/facturac-ao.svg')])->render();
    foreach (['estabelecimentos' => 'establishments.index', 'representantes' => 'representatives.index'] as $id => $route) {
        $position = array_search($id, array_column($guide['chapters'], 'id'), true);
        $this->get(route('help.guide.index', ['chapter' => $id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('selectedChapter', $id)
            ->where("guide.chapters.{$position}.url", route($route))
            ->has("guide.chapters.{$position}.screenshots", 5));
        expect(array_column($guide['popular'], 'chapter'))->toContain($id)
            ->and($chapters['empreendedor-agt']['related'])->toContain($id)
            ->and($printed)->toContain('name="'.$id.'"', 'href="#'.$id.'"', route($route));
        foreach ($chapters[$id]['screenshots'] as $shot) {
            expect($printed)->toContain($shot['src'], e($shot['instruction']))
                ->not->toContain($shot['mobile']['src']);
        }
    }
    expect($printed)->toContain('Guardar sem activar', 'Ver preço e activar', '4 750 Kz', '19 000 Kz',
        '1 000 documentos', 'Activar sem custo adicional', 'Não pague novamente', 'renovação conjunta',
        'Escolher pessoas', '72 horas', 'autenticação em dois passos', 'Revogar acesso', 'O local continua restrito',
        'FT, FR, TV, NC, ND, RG e GF', 'As guias de transporte mantêm as permissões habituais.');
    expect($chapters['planos']['related'])->toContain('estabelecimentos')
        ->and($chapters['seguranca']['related'])->toContain('representantes');
});

test('the public illustrated guide is available alongside the authenticated manual', function () {
    $url = config('user-guide.quick_start');
    $this->actingAs(User::factory()->create())->get(route('help.guide.index'))
        ->assertInertia(fn (Assert $page) => $page->where('guide.quick_start', $url)
            ->has('guide.chapters.0.screenshots', 3)
            ->has('guide.chapters.1.screenshots', 2)
            ->has('guide.chapters.2.screenshots', 6)
            ->has('guide.chapters.9.screenshots', 2)
            ->has('guide.chapters.17.screenshots', 8)
            ->where('guide.chapters.17.screenshots.1.src', '/brand/guide-inbox-expanded.png')
            ->where('guide.chapters.17.screenshots.2.mobile.src', '/brand/guide-phone-inbox-qr.png')
            ->where('guide.chapters.17.screenshots.3.src', '/brand/guide-inbox-detail.png')
            ->where('guide.chapters.17.screenshots.4.mobile.src', '/brand/guide-phone-inbox-history.png')
            ->where('guide.chapters.17.screenshots.6.title', 'Rever as facturas antes de importar')
            ->where('guide.chapters.17.screenshots.7.title', 'Consultar as compras de um fornecedor'));

    foreach (collect(config('user-guide.chapters'))->pluck('screenshots')->filter()->flatten(1) as $screenshot) {
        expect($screenshot['alt'])->not->toBeEmpty()
            ->and($screenshot['caption'])->not->toBeEmpty()
            ->and($screenshot['instruction'])->not->toBeEmpty();
        foreach (array_filter([$screenshot, $screenshot['mobile'] ?? null]) as $image) {
            [$width, $height] = getimagesize(public_path(ltrim($image['src'], '/')));
            expect($width)->toBeGreaterThan(500)->toBe($image['width'])
                ->and($height)->toBe($image['height']);
        }
    }
    $path = parse_url($url, PHP_URL_PATH);
    expect($path)->toBe('/guia-primeiros-passos.pdf')
        ->and(parse_url($url, PHP_URL_QUERY))->toBe('v='.config('user-guide.asset_revision'))
        ->and(file_get_contents(public_path(ltrim($path, '/')), false, null, 0, 5))->toBe('%PDF-')
        ->and(view('help.guide-pdf', ['guide' => config('user-guide'), 'logo' => public_path('brand/facturac-ao.svg')])->render())
        ->toContain(e(url($url)), 'Activar MFA', 'Guardar perfil da empresa', 'Rever pedido de série FT',
            'FT, FR, TV, GF, RG, NC e ND', 'Simular assinatura', 'Aprovar e emitir é definitivo', 'Consultar estado na AGT', 'Comparar com Excel', 'Cada página requer aprovação',
            'A imagem fica no dispositivo', 'Consultar detalhe', 'Alterações e notas', 'Guardar nova versão', 'não aceita nem rejeita a factura', 'Abrir documento na AGT', 'verificar a validade',
            'Em Colunas e folhas', 'No telemóvel, use as setas ou escolha Tabela.', 'Descarregar Excel');
});

test('the 36-page quick start links to billing, establishments, representatives, AGT enrolment and expense import', function (): void {
    $pdf = file_get_contents(public_path('guia-primeiros-passos.pdf'));
    preg_match_all('~/URI \((https://[^)]+)\)~', $pdf, $links);

    expect(preg_match_all('~/Type\s*/Page\b~', $pdf))->toBe(36)
        ->and(str_contains($pdf, 'Rota de Callback'))->toBeTrue()
        ->and($pdf)->toContain('/Subject (Registo', '48 horas')
        ->and($links[1])->toContain(
            'https://facturac.ao/settings/billing',
            'https://facturac.ao/estabelecimentos',
            'https://facturac.ao/estabelecimentos/representantes',
            'https://portaldocontribuinte.minfin.gov.ao/',
            'https://facturac.ao/agt/taxpayer-keys',
            'https://facturac.ao/agt/connection',
            'https://facturac.ao/agt/inbox',
            'https://facturac.ao/settings/agents',
        );
});

test('every illustration in the onboarding PDF has a browser-compatible zoom link', function () {
    $pdf = file_get_contents(public_path('guia-primeiros-passos.pdf'));
    // The full-page cover is the only embedded image that is not a screenshot.
    $illustrations = preg_match_all('~/Subtype\s*/Image\b~', $pdf) - 1;

    // Chromium ignores same-page FitR links. XYZ destinations set an explicit zoom.
    preg_match_all('~/Contents \(Ampliar imagem [^)]*\)\s*/Dest \[\s*\d+ 0 R /XYZ [\d.]+ [\d.]+ ([\d.]+)\s*\]~', $pdf, $links);

    expect($illustrations)->toBeGreaterThanOrEqual(53)
        ->and($links[1])->toHaveCount($illustrations);

    foreach ($links[1] as $zoom) {
        expect((float) $zoom)->toBeGreaterThan(1);
    }
});

test('the illustrated quick start provides a reading order and text alternatives for every image', function (): void {
    $pdf = file_get_contents(public_path('guia-primeiros-passos.pdf'));
    $images = preg_match_all('~/Subtype\s*/Image\b~', $pdf);
    preg_match_all('~/S\s*/Figure\b(.*?)endobj~s', $pdf, $figures);

    expect(str_contains($pdf, '/StructTreeRoot'))->toBeTrue()
        ->and(str_contains($pdf, '/Marked true'))->toBeTrue()
        ->and(preg_match_all('~/S\s*/Sect\b~', $pdf))->toBe(36)
        ->and($figures[1])->toHaveCount($images);

    foreach ($figures[1] as $figure) {
        expect($figure)->toMatch('~/Alt\s*(?:\([^\r\n)]+|<[a-fA-F0-9]+)~');
    }
});

test('reading progress is separated between user accounts', function () {
    $first = User::factory()->create();
    $second = User::factory()->create();
    foreach ([$first, $second] as $user) {
        $this->actingAs($user)->get(route('help.guide.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('progressKey', 'facturac.guide.2026.12.'.$user->id));
    }
});

test('the complete guide downloads as a branded PDF with cover contents and every chapter', function () {
    $response = $this->actingAs(User::factory()->create())
        ->get(route('help.guide.pdf'))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertDownload('facturac-guia-de-utilizacao.pdf');
    $pdf = $response->getContent();
    expect($pdf)->toStartWith('%PDF-')->and(strlen($pdf))->toBeGreaterThan(20000);
    expect(view('help.guide-pdf', ['guide' => config('user-guide'), 'logo' => public_path('brand/facturac-ao.svg')])->render())
        ->toContain('class="cover"', 'Comece por aqui.', 'name="guide-footer"');
    if ($path = getenv('GUIDE_PDF_PREVIEW')) {
        file_put_contents($path, $pdf);
    }
});

test('the guide HTML is rendered in the authenticated application shell', function () {
    $user = User::factory()->withWorkspace('Guide preview')->create();
    $response = $this->actingAs($user)->get(route('help.guide.index'))->assertOk();
    $response->assertInertia(fn (Assert $page) => $page->component('Help/Guide'));
    if ($path = getenv('GUIDE_HTML_PREVIEW')) {
        file_put_contents($path, $response->getContent());
    }
});

test('document scenarios cover every issuable type and distinguish unavailable options', function () {
    $chapters = collect(config('user-guide.chapters'));
    $scenarios = $chapters->flatMap(fn (array $chapter): array => $chapter['scenarios'] ?? []);
    foreach (FiscalDocumentType::issuable() as $type) {
        expect($scenarios->pluck('code'))->toContain($type->value);
    }
    foreach (TransportDocumentType::cases() as $type) {
        expect($scenarios->pluck('code'))->toContain($type->value);
    }
    expect($scenarios->firstWhere('code', 'PF')['action'])->toContain('ainda não dispõe')
        ->and($scenarios->firstWhere('code', 'GC')['action'])->toContain('bloqueada')
        ->and($scenarios->firstWhere('code', 'GF')['when'])->toContain('instituição financeira');
    $html = view('help.guide-pdf', ['guide' => config('user-guide'), 'logo' => public_path('brand/facturac-ao.svg')])->render();
    foreach ($scenarios as $scenario) {
        expect($html)->toContain(e($scenario['example']), e($scenario['attention']));
    }
    expect($html)->toContain('brand/vap-developer.svg', 'DESENVOLVIDO POR VAP', 'brand/guide-cover-art.svg');
});

test('guide screenshots have real application screens with demonstration data', function () {
    require_once __DIR__.'/../PosFixtures.php';
    $company = posCompany();
    $company['owner']->update(['name' => 'Joana Demo', 'email' => 'joana@example.test']);
    $company['legalEntity']->update(['legal_name' => 'Empresa de demonstração', 'trade_name' => 'Loja Demo']);
    $company['owner']->currentWorkspace()->firstOrFail()->update(['name' => 'Demonstração']);
    posOpenSession($company);
    posSeries($company['legalEntity'], $company['establishment'], $company['connection'], [
        'document_type' => FiscalDocumentType::SalesTicket,
        'series_code' => 'TVDEMO',
    ]);
    posItem($company, ['code' => 'DEMO-01', 'name' => 'Bilhete de entrada', 'type' => 'service']);
    $this->actingAs($company['owner']);
    foreach (['pos' => ['pos.show', 'Pos/Index'], 'transport' => ['transport-documents.create', 'TransportDocuments/Form']] as $name => [$route, $component]) {
        $response = $this->get(route($route))->assertOk();
        $response->assertInertia(fn (Assert $page) => $page->component($component));
        if ($directory = getenv('GUIDE_SCREEN_PREVIEWS')) {
            file_put_contents($directory.'/'.$name.'.html', $response->getContent());
        }
    }
    foreach (config('user-guide.chapters') as $chapter) {
        foreach ($chapter['screenshots'] ?? [] as $screenshot) {
            expect(is_file(public_path(ltrim($screenshot['src'], '/'))))->toBeTrue()
                ->and($screenshot['alt'])->not->toBeEmpty();
        }
    }
});

test('the finance guide explains what is saved, what affects stock and what remains a simulation', function (): void {
    $chapters = collect(config('user-guide.chapters'))->keyBy('id');
    $links = [
        'despesas' => 'expenses.index', 'precos' => 'supply.index', 'banco' => 'bank.index',
        'fecho' => 'month-end.index', 'portal-cliente' => 'customers.index', 'simulacao-agt' => 'agt.inbox',
    ];
    $this->actingAs(User::factory()->create());
    $manual = view('help.guide-pdf', ['guide' => config('user-guide'), 'logo' => public_path('brand/facturac-ao.svg')])->render();
    foreach ($links as $id => $route) {
        $chapter = $chapters[$id];
        $this->get(route('help.guide.index', ['chapter' => $id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('selectedChapter', $id));
        expect($chapter['route'])->toBe($route);
        expect($manual)->toContain('name="'.$id.'"', e(route($route)), e($chapter['answer']));
        foreach ($chapter['screenshots'] as $image) {
            expect($image['mobile']['src'])->toStartWith('/brand/guide-phone-');
            expect($manual)->toContain(e($image['title']), e($image['instruction']));
        }
    }
    expect($chapters['despesas']['steps'][0]['body'])->toContain('Adicionar fornecedor', 'NIF ou BI', 'sem criar despesas ou alterar o stock');
    expect($chapters['despesas']['answer'])->toContain('não envia uma cobrança', 'não emite recibos')
        ->and($chapters['precos']['answer'])->toContain('Dar entrada', 'uma só vez')
        ->and($chapters['precos']['screenshots'][3]['instruction'])->toContain('3 800 Kz', '90 dias')
        ->and($chapters['banco']['steps'][0]['body'])->toContain('2 000 movimentos', 'sem fórmulas')
        ->and($chapters['fecho']['tip'])->toContain('não envia ficheiros')
        ->and($chapters['portal-cliente']['steps'][1]['body'])->toContain('outro canal')
        ->and($chapters['portal-cliente']['screenshots'][0]['caption'])->toContain('Os PDF já emitidos mantêm os dados bancários')
        ->and($chapters['simulacao-agt']['summary'])->toContain('decisões reais estão desactivadas');
});
