import assert from 'node:assert/strict';
import { after, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { createInertiaApp } from '@inertiajs/vue3';
import vue from '@vitejs/plugin-vue';
import { renderToString } from '@vue/server-renderer';
import { provideSSRWidth } from '@vueuse/core';
import { createServer } from 'vite';
import { createSSRApp, h } from 'vue';

const server = await createServer({
    configFile: false,
    plugins: [vue()],
    resolve: {
        alias: {
            '@': fileURLToPath(new URL('../resources/js', import.meta.url)),
        },
    },
    server: { middlewareMode: true, ws: false, hmr: false },
    appType: 'custom',
});
after(() => server.close());

const shared = {
    errors: {},
    flash: {},
    auth: {
        user: {
            name: 'Demo',
            email: 'demo@example.test',
            is_support_staff: false,
        },
        workspaces: [
            {
                public_id: 'workspace_1',
                name: 'Empresa de teste',
                role: 'owner',
                role_label: 'Proprietário',
                current: true,
            },
        ],
    },
    currentWorkspace: {
        name: 'Empresa de teste',
        role: 'owner',
        role_label: 'Proprietário',
        legal_entity: null,
    },
    workspaces: [],
    legal: { links: [], terms_reacceptance_required: false },
    workSession: { enabled: false },
    notifications: { unread: 0, items: [] },
};

async function render(
    component,
    props = {},
    url = '/dashboard',
    width,
    inspectSetup,
) {
    const { default: Screen } = await server.ssrLoadModule(
        `/resources/js/${component}.vue`,
    );
    const warnings = [];
    const response = await createInertiaApp({
        page: {
            component: 'Test',
            props: { ...shared, ...props },
            url,
            version: 'test',
            clearHistory: false,
            encryptHistory: false,
        },
        resolve: () =>
            inspectSetup
                ? {
                      ...Screen,
                      setup(props, context) {
                          const state = Screen.setup(props, context);
                          inspectSetup(state);

                          return state;
                      },
                  }
                : Screen,
        setup: ({ App, props, plugin }) => {
            const app = createSSRApp({ render: () => h(App, props) }).use(
                plugin,
            );

            if (width !== undefined) {
                provideSSRWidth(width, app);
            }

            app.config.warnHandler = (warning) => warnings.push(warning);

            return app;
        },
        render: renderToString,
    });
    assert.deepEqual(warnings, []);

    return response.body;
}

test('large document counts remain exact while the decorative plot is bounded', async () => {
    const html = await render('components/dashboard/DocumentBalanceOverview', {
        summary: {
            from: '2026-11-01',
            to: '2026-11-07',
            cleared: 20000,
            current: 10000,
            overdue: 50,
            drafts: 7,
            issued: 30050,
            total: 30057,
        },
        period: 'novembro',
        href: '/documentos',
    });
    assert.equal((html.match(/size-\[5px\]/g) ?? []).length, 320);
    assert.match(html, /250 documentos/);
    assert.match(html, /<dt\b[^]*?Sem saldo/);
    assert.match(html, /20[\s\u00a0\u202f]?000/);
    assert.match(html, /href="\/documentos"/);
});

test('an empty document overview explains its zeros without inventing sales', async () => {
    const html = await render('components/dashboard/DocumentBalanceOverview', {
        summary: {
            from: '2026-11-01',
            to: '2026-11-07',
            cleared: 0,
            current: 0,
            overdue: 0,
            drafts: 0,
            issued: 0,
            total: 0,
        },
        period: 'novembro',
        href: '/documentos',
    });
    assert.match(html, /Ainda não há documentos de venda neste mês/);
    assert.doesNotMatch(html, /Cada ponto colorido corresponde/);
});

async function invoiceEditor(overrides = {}) {
    let editor;
    const html = await render(
        'pages/Invoices/Create',
        {
            recoveryScope: 'test-entity',
            company: { legal_name: 'Empresa de teste', currency_code: 'AOA' },
            establishments: [
                { public_id: 'head-office', name: 'Sede', code: 'SEDE' },
            ],
            customers: [
                {
                    public_id: 'customer-1',
                    name: 'Cliente guardado',
                    tax_identification_number: '5000000001',
                    country_code: 'AO',
                    address_line: 'Luanda',
                    payment_terms_days: 0,
                    agreed_prices: { 'article-1': '4123.45' },
                    withholding: null,
                },
            ],
            catalogueItems: [
                {
                    public_id: 'article-1',
                    code: 'CAFE',
                    name: 'Café',
                    description: null,
                    unit_of_measure: 'UN',
                    unit_price: '4500.00',
                    tax_type: 'IVA',
                    tax_code: 'NOR',
                    tax_percentage: '14',
                    tax_exemption_code: null,
                },
            ],
            transportLines: [],
            adjustableDocuments: [],
            paymentMethods: [],
            currencies: ['AOA'],
            withholdingTypes: [],
            eligibleSeries: [],
            operationTypes: [{ value: 'TB', label: 'Transmissão de bens' }],
            documentTypes: [
                {
                    value: 'FT',
                    label: 'Factura',
                    is_adjustment: false,
                    is_feminine: true,
                    is_receipt: false,
                    settles_other_documents: false,
                    requires_lines: true,
                    requires_line_operation_date: false,
                },
            ],
            taxTreatments: [
                {
                    value: 'IVA_NOR_14',
                    label: 'IVA 14%',
                    operation: null,
                    operations: ['TB', 'SG'],
                    type: 'IVA',
                    code: 'NOR',
                    percentage: '14',
                    exemption_code: null,
                },
            ],
            document: {
                public_id: null,
                revision: 0,
                status: 'draft',
                document_no: null,
                document_type: 'FT',
                document_date: '2026-11-07',
                due_date: '2026-12-07',
                goods_available_at: '',
                goods_available_location: '',
                currency_code: 'AOA',
                exchange_rate: '1',
                withholdings: [],
                withholding_total: '0',
                establishment_public_id: 'head-office',
                customer_public_id: null,
                customer: {
                    name: '',
                    tax_identification_number: '',
                    country_code: 'AO',
                    address_line: '',
                },
                notes: '',
                references_document_public_id: null,
                references_document_no: null,
                adjustment_reason: '',
                payment_method: '',
                payment_date: '',
                settlements: [],
                lines: [
                    {
                        operation_type: 'TB',
                        operation_date: '',
                        product_code: '',
                        product_description: '',
                        quantity: '1',
                        unit_of_measure: 'UN',
                        unit_price: '0',
                        discount_percentage: '0',
                        tax_treatment: 'IVA_NOR_14',
                    },
                ],
                totals: { settlement: '0', net: '0', tax: '0', gross: '0' },
            },
            permissions: { issue: false },
            guardrails: {
                draft_only: true,
                schema_version: '1',
                number_assigned: false,
                mfa_enabled: false,
            },
            ...overrides,
        },
        '/documents/invoices/create',
        1440,
        (state) => {
            editor = state;
        },
    );

    return { ...editor, html };
}

test('a saved production draft exposes rehearsal separately from issuance for each supported series', async () => {
    const base = await invoiceEditor();

    for (const code of ['FT', 'FR', 'TV', 'GF', 'RG', 'NC', 'ND']) {
        const editor = await invoiceEditor({
            document: {
                ...base.props.document,
                public_id: 'saved',
                revision: 2,
                document_type: code,
            },
            permissions: { issue: true },
            guardrails: { issuing_verified: true },
            documentTypes: [
                {
                    ...base.props.documentTypes[0],
                    value: code,
                    is_receipt: ['RG', 'FR', 'TV'].includes(code),
                    is_adjustment: ['NC', 'ND'].includes(code),
                    settles_other_documents: code === 'RG',
                    requires_lines: code !== 'RG',
                    requires_line_operation_date: code === 'GF',
                },
            ],
            eligibleSeries: [
                {
                    public_id: 'series',
                    device: true,
                    environment: 'production',
                    series_code: code + '26',
                    series_year: 2026,
                    document_type: code,
                    establishment_public_id: 'head-office',
                    next_number: 1,
                    remaining_numbers: 100,
                },
            ],
        });
        assert.match(editor.html, /Simular assinatura/);
        assert.match(editor.html, /Rever e aprovar no dispositivo/);
        assert.doesNotMatch(editor.html, /Aprovar e emitir/);
    }

    assert.doesNotMatch(base.html, /Simular assinatura/);
});
test('empty optional invoice sections start closed', async () => {
    const { html } = await invoiceEditor();

    for (const title of ['withholding-title', 'notes-title']) {
        const details = html.match(
            new RegExp(`<details\\b[^>]*aria-labelledby="${title}"[^>]*>`),
        )?.[0];
        assert.ok(details);
        assert.doesNotMatch(details, /\sopen(?:[\s=>])/);
    }
});

test('saved optional invoice content stays expanded on arrival', async () => {
    const baseline = await invoiceEditor();
    const { html, form } = await invoiceEditor({
        document: {
            ...baseline.props.document,
            withholdings: [{ type: 'IS', rate_percentage: '6.5' }],
            notes: 'Entregar na recepção.',
        },
    });

    for (const title of ['withholding-title', 'notes-title']) {
        const details = html.match(
            new RegExp(`<details\\b[^>]*aria-labelledby="${title}"[^>]*>`),
        )?.[0];
        assert.match(details, /\sopen(?:[\s=>])/);
    }

    assert.equal(form.notes, 'Entregar na recepção.');
    assert.equal(form.withholdings[0].rate_percentage, '6.5');
});

test('saved customer details are compact without removing their fiscal snapshot', async () => {
    const baseline = await invoiceEditor();
    const editor = await invoiceEditor({
        document: {
            ...baseline.props.document,
            customer_public_id: 'customer-1',
            customer: {
                name: 'Nome guardado no rascunho',
                tax_identification_number: '5000000001',
                country_code: 'AO',
                address_line: 'Morada guardada',
            },
        },
    });
    assert.match(editor.html, /Ver dados do cliente/);
    assert.match(
        editor.html,
        /id="customer-snapshot-fields"[^>]*style="display:none;"/,
    );
    assert.equal(editor.form.customer.name, 'Nome guardado no rascunho');
    assert.equal(editor.form.customer.address_line, 'Morada guardada');
});

test('server errors reveal optional and saved-customer fields before focus moves', async () => {
    const editor = await invoiceEditor();
    editor.form.setError({
        'customer.country_code': 'País inválido.',
        'withholdings.0.rate_percentage': 'Taxa inválida.',
        'lines.0.product_description': 'A descrição é obrigatória.',
        notes: 'As observações são demasiado longas.',
    });
    editor.revealFormProblems();
    assert.equal(editor.customerDetailsOpen.value, true);
    assert.equal(editor.withholdingsOpen.value, true);
    assert.equal(editor.notesOpen.value, true);
    assert.equal(editor.lineDetailsOpen.value[editor.form.lines[0].key], true);
    assert.equal(Object.keys(editor.form.errors).length, 4);
});

test('manual customer and article fields remain visible without opening disclosures', async () => {
    const { html } = await invoiceEditor();

    for (const id of [
        'customer-snapshot-fields',
        'mobile-line-details-line-1',
    ]) {
        const fields = html.match(
            new RegExp(`<div\\b[^>]*id="${id}"[^>]*>`),
        )?.[0];
        assert.ok(fields);
        assert.doesNotMatch(fields, /display:none/);
    }
});

test('catalogue metadata is optional but operation dates remain visible when the document requires them', async () => {
    const baseline = await invoiceEditor();
    const document = {
        ...baseline.props.document,
        lines: [
            {
                ...baseline.props.document.lines[0],
                product_code: 'CAFE',
                product_description: 'Descrição guardada',
            },
        ],
    };
    const ordinary = await invoiceEditor({ document });
    assert.match(
        ordinary.html,
        /id="mobile-line-details-line-1"[^>]*style="display:none;"/,
    );
    assert.equal(
        ordinary.form.lines[0].product_description,
        'Descrição guardada',
    );

    const generic = await invoiceEditor({
        document: { ...document, document_type: 'GF' },
        documentTypes: [
            {
                ...baseline.props.documentTypes[0],
                value: 'GF',
                requires_line_operation_date: true,
            },
        ],
    });
    const fields = generic.html.match(
        /<div\b[^>]*id="mobile-line-details-line-1"[^>]*>/,
    )?.[0];
    assert.ok(fields);
    assert.doesNotMatch(fields, /display:none/);
    assert.match(generic.html, /Data da operação/);
});

test('invoice lines choose their layout from the editor width rather than the browser width', async () => {
    const { html } = await invoiceEditor();
    assert.match(html, /@container\/invoice-lines/);
    assert.match(html, /@min-\[36rem\]\/invoice-lines:block/);
    assert.match(html, /@min-\[36rem\]\/invoice-lines:hidden/);
    assert.match(html, /role="group" aria-label="Linha 1"/);
    assert.match(html, /aria-label="Tratamento fiscal da linha 1"/);
    assert.doesNotMatch(html, /min-w-\[58rem\]/);
});

test('choosing a saved customer removes obsolete snapshot errors while preserving unrelated errors', async () => {
    const editor = await invoiceEditor();
    editor.form.setError({
        'customer.name': 'O nome é obrigatório.',
        'customer.tax_identification_number': 'O NIF é obrigatório.',
        'lines.0.product_code': 'O código é obrigatório.',
        revision: 'Este rascunho foi alterado por outra pessoa.',
    });
    editor.form.customer_public_id = 'customer-1';
    editor.selectCustomer();
    assert.equal(editor.form.customer.name, 'Cliente guardado');
    assert.equal(editor.form.customer.tax_identification_number, '5000000001');
    assert.equal(editor.form.due_date, '2026-11-07');
    assert.deepEqual(Object.keys(editor.form.errors).sort(), [
        'lines.0.product_code',
        'revision',
    ]);
});

test('a catalogue selection clears only errors for fields it fills and keeps exact agreed prices', async () => {
    const editor = await invoiceEditor();
    editor.form.customer_public_id = 'customer-1';
    editor.selectCustomer();
    editor.form.setError({
        'lines.0.product_code': 'O código é obrigatório.',
        'lines.0.product_description': 'A descrição é obrigatória.',
        'lines.0.quantity': 'A quantidade tem de ser positiva.',
        revision: 'Reveja a versão guardada.',
    });
    editor.applyCatalogueItem(editor.form.lines[0], 'article-1');
    assert.equal(editor.form.lines[0].unit_price, '4123.45');
    assert.equal(editor.form.lines[0].product_description, 'Café');
    assert.deepEqual(Object.keys(editor.form.errors).sort(), [
        'lines.0.quantity',
        'revision',
    ]);
    assert.match(
        editor.catalogueOptions.value[1].hint,
        /4[\s\u00a0\u202f]?123,45\sKz \(acordado\)/,
    );
});

test('daily navigation keeps a rare active destination open under More', async () => {
    const html = await render('components/AppSidebar', {}, '/orcamentos');
    assert.match(
        html,
        /href="\/orcamentos"[^]*?aria-current="page"|aria-current="page"[^]*?href="\/orcamentos"/,
    );

    for (const href of [
        '/customers',
        '/catalogue',
        '/documentos',
        '/analises',
        '/agt/submissions',
        '/saft',
    ]) {
        assert.ok(html.includes(`href="${href}"`), href);
    }

    assert.doesNotMatch(html, /href="\/support"/);
});

test('a viewer cannot see an invoice creation shortcut', async () => {
    const html = await render('components/AppSidebar', {
        auth: {
            ...shared.auth,
            workspaces: [{ ...shared.auth.workspaces[0], role: 'viewer' }],
        },
        currentWorkspace: { ...shared.currentWorkspace, role: 'viewer' },
    });
    assert.doesNotMatch(html, /href="\/documents\/invoices\/create"/);
});

test('support staff retain access to the internal destinations under More', async () => {
    const html = await render(
        'components/AppSidebar',
        {
            auth: {
                ...shared.auth,
                user: { ...shared.auth.user, is_support_staff: true },
            },
        },
        '/support/reclamacoes',
    );
    assert.match(html, /href="\/support\/reclamacoes"/);
    assert.match(html, /href="\/support\/pacotes"/);
});

test('appearance choices and account navigation expose named keyboard controls', async () => {
    const appearance = await render('components/AppearancePicker');

    for (const label of ['Claro', 'Escuro', 'Sistema']) {
        assert.ok(appearance.includes(label));
    }

    assert.equal((appearance.match(/aria-pressed=/g) ?? []).length, 3);
    const nav = await render('components/AccountSettingsNav');
    assert.match(nav, /href="\/settings\/conta"/);
    assert.match(nav, /href="\/settings\/security"/);
    assert.match(nav, /href="\/settings\/billing"/);
});

const dashboard = {
    simplifiedVat: null,
    setupGuideUrl: null,
    companyReadiness: {
        configured: true,
        status: 'configured',
        status_label: 'Completa',
    },
    agtReadiness: {
        configured: true,
        verified: true,
        status: 'ready',
        status_label: 'Ligada',
    },
    now: '2026-11-07T12:00:00+01:00',
    currencyCode: 'AOA',
    kpis: {
        billed_today_minor: 0,
        outstanding_minor: 0,
        overdue_minor: 0,
        issued_today: 0,
        overdue_count: 0,
    },
    focus: null,
    review: {
        attention_count: 0,
        in_flight_count: 0,
        overdue_count: 0,
        drafts_open: 0,
    },
    canRemindCustomers: false,
};

test('the dashboard links to the PDF once throughout setup and retires it when ready', async () => {
    const setupGuideUrl = '/guia-primeiros-passos.pdf';

    for (const configured of [false, true]) {
        const html = await render(
            'pages/Dashboard',
            {
                ...dashboard,
                companyReadiness: { ...dashboard.companyReadiness, configured },
                setupGuideUrl,
            },
            '/dashboard',
            375,
        );
        const links =
            html.match(
                /<a [^>]*href="\/guia-primeiros-passos\.pdf"[^>]*>.*?<\/a>/gs,
            ) ?? [];
        assert.equal(links.length, 1);
        assert.match(links[0], /target="_blank"/);
        assert.match(links[0], /rel="noopener noreferrer"/);
        assert.match(links[0], /Guia ilustrado \(PDF\)/);

        if (configured) {
            assert.match(html, /Facturado hoje/);
            assert.match(html, /href="\/documents\/invoices\/create"/);
        } else {
            assert.match(
                html,
                /<section[^>]*aria-labelledby="setup-title"[^>]*>.*?Guia ilustrado.*?<\/section>/s,
            );
        }
    }

    const ready = await render('pages/Dashboard', dashboard);
    assert.ok(!ready.includes(setupGuideUrl));
});

test('the first-use dashboard gives a viewer no write actions', async () => {
    const html = await render('pages/Dashboard', {
        ...dashboard,
        auth: {
            ...shared.auth,
            workspaces: [{ ...shared.auth.workspaces[0], role: 'viewer' }],
        },
        currentWorkspace: { ...shared.currentWorkspace, role: 'viewer' },
    });
    assert.match(html, /Ainda não emitiu nenhum documento/);
    assert.doesNotMatch(html, /href="\/documents\/invoices\/create"/);
    assert.doesNotMatch(html, /href="\/imports"/);
});

test('the document register preserves cents and currency beside independent collection and AGT states', async () => {
    const html = await render(
        'pages/Documents/Index',
        {
            documents: {
                total: 1,
                data: [
                    {
                        public_id: 'doc_1',
                        document_no: 'FT TEST/1',
                        document_type: 'FT',
                        document_type_label: 'Factura',
                        family: 'invoice',
                        document_date: '2026-11-07',
                        due_date: '2026-11-01',
                        customer_public_id: null,
                        customer_name: 'Cliente de teste',
                        gross_total_minor: 123456,
                        currency_code: 'USD',
                        status: 'valid',
                        workflow_status: 'valid',
                        workflow_label: 'Validada pela AGT',
                        balance: {
                            label: 'Em atraso',
                            tone: 'danger',
                            outstanding_minor: 123456,
                        },
                        can_print: true,
                    },
                ],
            },
            summary: { total: 1, draft: 0, active: 0, valid: 1, attention: 0 },
            filters: {
                q: '',
                status: 'all',
                family: 'all',
                type: '',
                establishment: '',
                from: '',
                to: '',
            },
            options: {
                types: [],
                statuses: [],
                families: [],
                establishments: [],
            },
            permissions: { create: false },
            canRemindCustomers: false,
            selected: null,
        },
        '/documentos',
    );
    assert.match(html, /1[\s\u00a0\u202f]?234,56/);
    assert.match(html, /USD/);
    assert.match(html, /Em atraso/);
    assert.match(html, /Validada pela AGT/);
    // Inertia observes the items' ancestors. A horizontal scroller around its
    // triggers makes the entire list visible and loads repeated pages on arrival.
    const register = html.match(
        /<section\b[^>]*aria-label="Documentos"[^>]*>/,
    )?.[0];
    assert.ok(register);
    assert.doesNotMatch(register, /overflow-[xy]?-?(?:auto|scroll)/);
    assert.match(html, /<div class="overflow-x-auto rounded-xl">/);
});

test('the POS catalogue keeps exact prices and full article names on keyboard-operable tiles', async () => {
    const html = await render('components/pos/PosCatalogue', {
        items: [
            {
                public_id: 'item_1',
                name: 'Serviço de instalação',
                code: 'S-001',
                barcode: null,
                type: 'service',
                unit_price_minor: 1250,
                tax_percentage: '14',
                price_includes_tax: false,
                unit_of_measure: 'un',
            },
        ],
        stock: {},
        quantities: {},
        currencyCode: 'AOA',
    });
    assert.match(html, /Serviço de instalação/);
    assert.match(html, /id="pos-search"/);
    assert.match(html, /<button\b/);
    assert.match(html, /Kz/);
    assert.match(html, /14,25/);
});

test('an unissued draft is not presented as money already owed in the inspector', async () => {
    const draft = {
        public_id: 'draft_1',
        document_no: null,
        document_type: 'FT',
        document_type_label: 'Factura',
        family: 'invoice',
        document_date: '2026-11-07',
        due_date: '2026-12-07',
        customer_public_id: null,
        customer_name: 'Cliente de teste',
        gross_total_minor: 123456,
        currency_code: 'AOA',
        status: 'draft',
        workflow_status: 'draft',
        workflow_label: 'Rascunho',
        balance: null,
        can_edit: true,
        can_print: false,
        can_send: false,
    };
    const html = await render(
        'pages/Documents/Index',
        {
            documents: { total: 1, data: [draft] },
            summary: { total: 1, draft: 1, active: 0, valid: 0, attention: 0 },
            filters: {
                q: '',
                status: 'all',
                family: 'all',
                type: '',
                establishment: '',
                from: '',
                to: '',
            },
            options: {
                types: [],
                statuses: [],
                families: [],
                establishments: [],
            },
            permissions: { create: false },
            canRemindCustomers: false,
            selected: {
                ...draft,
                snapshot: {
                    gross_total_minor: 123456,
                    outstanding_minor: 123456,
                    days_past_due: 0,
                    due_date: '2026-12-07',
                    steps: [],
                    agt_operational: { observed_at: null },
                },
                history: [],
                credit_note: null,
            },
        },
        '/documentos',
        1440,
    );
    assert.match(html, /Continuar rascunho/);
    assert.doesNotMatch(html, />Por receber[^<]*</);
});

test('representatives can find their exact company and get a key from the Portal without sharing the NIF in the link', async () => {
    const company = {
        public_id: 'sample',
        legal_name: 'Empresa de teste',
        nif: '5000000019',
    };
    const screen = await render(
        'pages/Agt/TaxpayerKeys',
        {
            company,
            canCheckAgt: true,
            seriesYears: [2026, 2027],
            registration: {
                fingerprint: null,
                proved_at: null,
                confirmed_at: null,
            },
        },
        '/agt/taxpayer-keys',
        375,
    );
    const html = screen.replace(/\s+/g, ' ');
    assert.match(
        html,
        /Espaço do Contribuinte.*Seleccionar.*5000000019.*Menu de Serviços.*Facturação Electrónica.*Consultar.*Detalhes da adesão.*Chave Privada/,
    );
    assert.match(html, /Aderir à Facturação Electrónica/);
    assert.match(html, /href="https:\/\/portaldocontribuinte.minfin.gov.ao\/"/);
    assert.match(html, /rel="noopener noreferrer"/);
    assert.match(html, /placeholder="Cole a chave privada"/);
    assert.doesNotMatch(html, /Rever pedido de série FT/);
    const dialogGuide = await render('components/TaxpayerKeyGuide', {
        nif: company.nif,
    });
    assert.match(dialogGuide, /5000000019/);
    assert.doesNotMatch(dialogGuide, /Aderir à Facturação Electrónica/);
});

test('the inbox starts empty and offers a read-only approval only on connected workspaces', async () => {
    const props = {
        company: 'workspace_1',
        companyName: 'Fábrica',
        nif: '5000000001',
        start: '2026-12-01',
        today: '2026-12-28',
        connected: true,
    };
    const html = await render('pages/Agt/Inbox', props, '/agt/inbox', 375);
    assert.match(html, /Caixa AGT/);
    assert.match(html, /Consultar facturas/);
    assert.match(html, /Só leitura/);
    assert.doesNotMatch(html, /Aprovar e emitir|Aprovar e pedir série/);
    const disconnected = await render(
        'pages/Agt/Inbox',
        { ...props, connected: false },
        '/agt/inbox',
        375,
    );
    assert.doesNotMatch(disconnected, /Consultar facturas/);
    assert.match(disconnected, /Ligação AGT/);
});

test('received invoices display escaped supplier names and support accent-insensitive search without changing reconciliation', async () => {
    const props = {
        company: 'workspace_1',
        companyName: 'Fábrica',
        nif: '5000000001',
        start: '2026-09-01',
        today: '2026-09-30',
        connected: true,
    };
    const receipt = {
        supplier: '5000000018',
        supplierName: 'Banco Soluções & <Exemplo>',
        number: 'FT TESTE/1',
        type: 'FT',
        date: '2026-09-30',
        gross: 11400,
        currency: 'AOA',
    };
    const other = {
        supplier: '5000000021',
        number: 'FT OUTRA/2',
        type: 'FT',
        date: '2026-09-30',
        gross: 11400,
        currency: 'AOA',
    };
    const page = {
        start: props.start,
        end: props.today,
        page: 0,
        lists: { RECEBIDAS: { rows: [receipt, other], total: 2, more: false } },
    };
    let inbox;
    const html = await render(
        'pages/Agt/Inbox',
        props,
        '/agt/inbox',
        375,
        (state) => {
            inbox = state;
            state.direction.value = 'RECEBIDAS';
            state.receive(page);
        },
    );
    assert.match(html, /Banco Soluções &amp; &lt;Exemplo&gt;/);
    assert.match(html, /Fornecedor, NIF ou número/);
    assert.match(html, /5000000018/);
    assert.match(html, /5000000021/);
    assert.match(html, /Nome indisponível/);

    for (const term of [' SOLUCOES ', 'banco', '5000000018', 'teste/1']) {
        inbox.search.value = term;
        assert.deepEqual(
            inbox.visible.value.map((item) => item.row.number),
            ['FT TESTE/1'],
        );
    }

    inbox.pasted.value = '5000000018;FT TESTE/1;2026-09-30;114,00';
    inbox.comparePurchases();
    assert.equal(inbox.matched.value, 1);
    inbox.clearResults();
    assert.equal(inbox.visible.value.length, 0);
    assert.equal(inbox.search.value, '');
});

test('returning verified companies can go straight to an explicit series review', async () => {
    const html = await render(
        'pages/Agt/TaxpayerKeys',
        {
            company: {
                public_id: 'sample',
                legal_name: 'Empresa de teste',
                nif: '5000000019',
            },
            canCheckAgt: true,
            seriesYears: [2026, 2027],
            registration: {
                fingerprint: 'a'.repeat(64),
                proved_at: '2026-12-28T12:00:00Z',
                confirmed_at: '2026-12-28T12:00:00Z',
            },
        },
        '/agt/taxpayer-keys',
        375,
    );
    assert.match(html, /Rever pedido de série FT · 2026/);
    assert.match(html, /31 de Dezembro/);
    assert.doesNotMatch(
        html,
        /placeholder="Cole a chave privada"|Primeira adesão ao serviço/,
    );
});

test('expired invoicing access explains the block before opening any series challenge', async () => {
    const html = await render(
        'components/DeviceApproval',
        {
            purpose: 'series',
            context: { company: 'sample', year: 2026 },
            allowSavedSeries: true,
            subscriptionAccess: {
                status: 'expired',
                features: { invoicing: false },
            },
        },
        '/agt/connection',
        375,
    );
    assert.match(html, /Para pedir a série FT de 2026, active um plano/);
    assert.match(html, /href="\/settings\/billing"/);
    assert.doesNotMatch(html, /Rever pedido|Já emiti facturas/);
});

test('the production connection stays free of internal checks even with multiple years', async () => {
    const html = await render(
        'pages/Agt/Connection/Show',
        {
            companyName: 'Empresa Exemplo',
            productionSigning: {
                year: 2026,
                series: 'FT26LIVE',
                next: 1,
                establishment: 'SEDE',
                verified_at: '2026-12-28T12:00:00Z',
            },
            deviceApproval: {
                company: 'example',
                series: 'current',
                currentYear: 2026,
                live: true,
                years: [],
                choices: [
                    {
                        value: 'FR',
                        label: 'Factura/Recibo',
                        years: [2026, 2027],
                    },
                    { value: 'NC', label: 'Nota de crédito', years: [2027] },
                ],
                otherSeries: [
                    { year: 2027, code: 'FT27NEXT' },
                    {
                        year: 2026,
                        code: 'RG26LIVE',
                        type: 'RG',
                        available: true,
                    },
                    {
                        year: 2026,
                        code: 'ND26CLOSED',
                        type: 'ND',
                        available: false,
                    },
                ],
            },
            taxpayerKeyState: 'connected',
            setupProgress: {
                production_ready: true,
                next_step: 'draft',
                items: ['company', 'office', 'security', 'key', 'series'].map(
                    (key) => ({ key, label: key, done: true }),
                ),
            },
        },
        '/agt/connection',
        375,
    );
    assert.match(html, /5 de 5 etapas concluídas/);
    assert.match(html, /Preparar factura/);
    assert.match(html, /FT26LIVE/);
    assert.match(html, /FT27NEXT/);
    assert.match(html, /Preparar RG/);
    assert.doesNotMatch(html, /Preparar ND/);
    assert.match(html, /type=RG/);
    assert.doesNotMatch(html, /disponível apenas para FT/);
    assert.match(html, /Rever pedido de série FR · 2026/);
    assert.match(html, /NC · Nota de crédito/);
    assert.doesNotMatch(html, /Rever pedido de série FT/);
    assert.match(html, /1 de Janeiro de 2027/);
    assert.match(html, /Simular assinatura/);
    assert.doesNotMatch(
        html,
        /Verificação local|Ambiente de testes|Homologação|API do produtor|support\/agt|taxpayer-association/,
    );
});

test('changing the VAT regime preserves the local company form until a successful save', async () => {
    const company = {
        status_label: 'Em preparação',
        legal_name: 'Original',
        tax_identification_number: '',
        tax_regime: '',
        province_code: 'LUA',
        address_line: '',
    };
    let form;
    await render(
        'pages/Onboarding',
        {
            company,
            taxpayerKeyState: null,
            canUpdate: true,
            canUpdateBankDetails: false,
            bankDetails: {},
            agtConnection: { configured: false, verified: false },
            setupProgress: {
                production_ready: false,
                next_step: 'company',
                items: [],
            },
            taxRegimes: [{ value: 'general', label: 'Regime geral' }],
            provinces: [{ value: 'LUA', label: 'Luanda' }],
        },
        '/onboarding',
        1160,
        (state) => {
            form = state;
        },
    );
    const typed = {
        legal_name: 'Oficina',
        tax_identification_number: '000000001LA123',
        address_line: 'Rua das Flores, 12',
    };
    Object.assign(form.profile.value, typed);
    form.profile.value.tax_regime = 'general';
    form.regimeConfirmed.value = true;

    for (const [field, value] of Object.entries(typed)) {
        assert.equal(form.profile.value[field], value);
    }

    assert.equal(company.legal_name, 'Original');
    form.applyRegime('simplified');
    assert.equal(form.regimeConfirmed.value, false);
    assert.equal(form.profile.value.tax_regime, 'simplified');
    form.resetTaxpayer();
    assert.equal(form.profile.value.tax_regime, '');
    assert.equal(form.profile.value.address_line, typed.address_line);
    form.syncSavedProfile();
    assert.equal(form.profile.value.legal_name, 'Original');
});

test('finishing a successful series request always loads fresh production status', async (t) => {
    const { router } = await server.ssrLoadModule('@inertiajs/vue3');
    const visit = t.mock.method(router, 'visit', () => {});
    let approval;
    await render(
        'components/DeviceApproval',
        { purpose: 'series', context: { company: 'demo', year: 2026 } },
        '/agt/taxpayer-keys',
        390,
        (state) => {
            approval = state;
        },
    );
    approval.result.value = { series: 'FT26DEMO', next: 1 };
    globalThis.window = { clearTimeout };

    try {
        approval.close();
    } finally {
        delete globalThis.window;
    }

    assert.deepEqual(visit.mock.calls[0].arguments, [
        '/agt/connection',
        { fresh: true },
    ]);
});

test('only simplified businesses see the monthly VAT estimate separately from the invoice total', async () => {
    const report = {
        month: '2026-11',
        previous: '2026-10',
        next: '2026-12',
        count: 3,
        received: 10000,
        review: 0,
        estimate: 700,
    };
    const html = await render(
        'pages/Dashboard',
        { ...dashboard, simplifiedVat: report },
        '/dashboard',
        375,
    );
    assert.match(html, /IVA · Regime Simplificado/);
    assert.match(html, /vat_month=2026-10/);
    assert.match(html, /7,00 Kz/);
    assert.doesNotMatch(
        await render('pages/Dashboard', dashboard),
        /IVA · Regime Simplificado/,
    );
});

test('tax selection matches the exact exemption and product type even for identical percentages', async () => {
    const { selectedVat, vatFields, vatForKind } = await server.ssrLoadModule(
        '/resources/js/lib/vat.ts',
    );
    const base = { type: 'IVA', code: 'ISE', percentage: '0' };
    const book = { ...base, exemption_code: 'M13', operation: 'TB' };
    const school = { ...base, exemption_code: 'M21', operation: 'SE' };
    const taxes = [book, school];
    assert.equal(
        selectedVat(taxes, { ...vatFields(school), tax_percentage: '0.00' }),
        school,
    );
    assert.equal(
        selectedVat(taxes, { ...vatFields(school), tax_exemption_code: 'M00' }),
        undefined,
    );
    assert.deepEqual(vatForKind(taxes, 'product'), [book]);
    assert.deepEqual(vatForKind(taxes, 'service'), [school]);
});

test('the NIF lookup uses the selected workspace, supports BI and rejects stale results', async () => {
    let lookup;
    const company = {
        currentWorkspace: {
            ...shared.currentWorkspace,
            public_id: 'workspace-1',
        },
        purpose: 'company',
        name: '',
        number: '000.000.001la123',
    };
    const html = await render(
        'components/TaxpayerLookup',
        company,
        '/onboarding',
        1160,
        (state) => {
            lookup = state;
        },
    );
    assert.match(html, /Consultar NIF na AGT/);
    assert.equal(lookup.nif.value, '000000001LA123');
    let resolve;
    lookup.request.submit = () =>
        new Promise((done) => {
            resolve = done;
        });
    const slow = lookup.check();
    lookup.cancel();
    resolve({ record: { name: 'Outro', regime: 'general', active: true } });
    await slow;
    assert.equal(lookup.record.value, null);
    lookup.request.submit = async (route) => {
        assert.equal(route.method, 'post');
        assert.equal(route.url, '/agt/consultar-nif');

        return {
            record: { name: 'Oficina', regime: 'simplified', active: true },
        };
    };
    await lookup.check();
    assert.equal(lookup.name.value, 'Oficina');
    assert.equal(lookup.record.value.regime, 'simplified');
    lookup.request.submit = async () => {
        throw new Error('offline');
    };
    await lookup.check();
    assert.equal(lookup.state.value, 'failed');
    assert.equal(lookup.record.value, null);
});

test('customer lookup keeps manual names and skips foreign, generic and partial NIFs', async () => {
    const customer = {
        currentWorkspace: {
            ...shared.currentWorkspace,
            public_id: 'workspace-1',
        },
        purpose: 'customer',
        country: 'AO',
        name: 'Nome preenchido',
        number: '5000000001',
    };

    for (const override of [
        { country: 'PT' },
        { number: '9999999999' },
        { number: '50000' },
    ]) {
        const html = await render(
            'components/TaxpayerLookup',
            { ...customer, ...override },
            '/customers',
        );
        assert.doesNotMatch(html, /Consultar NIF na AGT/);
    }

    let lookup;
    await render(
        'components/TaxpayerLookup',
        customer,
        '/customers',
        1160,
        (state) => {
            lookup = state;
        },
    );
    lookup.request.submit = async () => ({
        record: { name: 'Oficina', regime: null, active: true },
    });
    await lookup.check();
    assert.equal(lookup.name.value, 'Nome preenchido');
    lookup.applyName();
    assert.equal(lookup.name.value, 'Oficina');
});

test('both inbox directions reconcile integer amounts, distinct suppliers, missing rows and duplicates', async () => {
    const { mergeListing, compare, purchases } = await server.ssrLoadModule(
        '/resources/js/lib/agt-inbox.ts',
    );
    const a = {
        number: 'FT EXEM/1',
        date: '2026-12-01',
        supplier: '5000000001',
        type: 'FT',
        currency: 'AOA',
        gross: 11405,
        tax: 1400,
        net: 10005,
        status: 'N',
    };
    const b = { ...a, supplier: '5000000002' };
    const list = mergeListing(
        undefined,
        { rows: [a, b], total: 2, more: false },
        0,
    );
    const parse = (text) => purchases(text, '2026-12-01', '2026-12-31');
    const records = parse(
        '5000000001;FT EXEM/1;2026-12-01;114,05\n5000000002\tFT EXEM/1\t2026-12-01\t115.00\tAOA\n5000000003;FT EXEM/2;2026-12-02;100',
    );
    const result = compare(list, records, 'RECEBIDAS');
    assert.deepEqual(result.map((r) => r.label).sort(), [
        'Confere',
        'Divergência',
        'Só nas compras',
    ]);
    assert.deepEqual(
        result.find((r) => r.row.supplier === b.supplier).differences,
        ['Total'],
    );
    assert.equal(compare(list, null, 'RECEBIDAS')[0].label, 'Por comparar');
    const summary = { ...a, summary: true, gross: null, supplier: '' };
    const partial = { rows: [summary], total: 1, more: false };
    assert.deepEqual(
        compare(partial, records, 'RECEBIDAS').map((row) => row.label),
        ['Dados parciais'],
    );
    assert.equal(
        compare(
            { ...partial, rows: [{ ...a, summary: true }] },
            [a],
            'EMITIDAS',
        )[0].label,
        'Dados parciais',
    );
    const unknown = { ...summary, gross: a.gross };
    const receipt = { ...partial, rows: [unknown] };
    const suggestion = compare(receipt, records, 'RECEBIDAS')[0];
    assert.equal(suggestion.label, 'Possível correspondência');
    assert.equal(suggestion.candidate.supplier, a.supplier);
    assert.equal(suggestion.row.supplier, '');
    assert.equal(suggestion.book, undefined);

    for (const entries of [
        [a, b],
        [a, a],
        [a, { ...a, gross: a.gross + 1 }],
        [records[1]],
        [{ ...a, date: '2026-12-02' }],
        [{ ...a, currency: 'EUR' }],
        [{ ...a, type: 'FR' }],
        [{ ...a, number: 'FT EXEM/2' }],
        null,
    ]) {
        assert.equal(
            compare(receipt, entries, 'RECEBIDAS')[0].label,
            'Dados parciais',
        );
    }

    assert.equal(compare(receipt, records, 'EMITIDAS')[0].candidate, undefined);
    assert.equal(
        compare(
            { ...receipt, rows: [unknown, unknown], total: 2 },
            records,
            'RECEBIDAS',
        )[0].candidate,
        undefined,
    );
    assert.equal(
        compare(
            { ...receipt, rows: [unknown, a], total: 2 },
            records,
            'RECEBIDAS',
        ).find((r) => !r.row.supplier).candidate,
        undefined,
    );
    assert.equal(compare(list, [a, a], 'EMITIDAS')[0].label, 'Duplicado');
    assert.equal(compare(list, [], 'EMITIDAS')[0].label, 'Só na AGT');
    assert.deepEqual(
        compare(
            list,
            [
                {
                    ...a,
                    tax: 1401,
                    net: 10004,
                    status: 'C',
                    date: '2026-12-03',
                    currency: 'EUR',
                },
            ],
            'EMITIDAS',
        )[0].differences,
        ['Data', 'Moeda', 'IVA', 'Líquido', 'Estado do documento'],
    );

    for (const bad of [
        '',
        '5000000001;FT EXEM/1;2026-11-30;114,05',
        '5000000001;FT EXEM/1;2026-12-01;114.059',
        '5000000001;FT EXEM/1;2026-12-01;1.234,56',
    ]) {
        assert.throws(() => parse(bad));
    }

    const rows = Array.from({ length: 10 }, (_, i) => ({
        ...a,
        number: 'FT EXEM/' + (i + 1),
    }));
    const first = mergeListing(undefined, { rows, total: 11, more: true }, 0);
    const missing = { ...a, number: 'FT EXEM/12' };
    assert.equal(compare(first, [missing], 'EMITIDAS').length, 10);

    for (const invalid of [
        { rows: [a], total: 11, more: false },
        { error: 'indisponível' },
        { rows: [b], total: 12, more: false },
    ]) {
        const part = mergeListing(first, invalid, 1);
        assert.ok(part.error);
        assert.equal(compare(part, [missing], 'EMITIDAS').length, 10);
    }

    const full = mergeListing(first, { rows: [b], total: 11, more: false }, 1);
    assert.equal(
        compare(full, [missing], 'EMITIDAS').find(
            (r) => r.row.number === missing.number,
        ).label,
        'Só na Facturac',
    );
});
