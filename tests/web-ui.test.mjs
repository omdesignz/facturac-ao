import assert from 'node:assert/strict';
import { after, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import vue from '@vitejs/plugin-vue';
import { renderToString } from '@vue/server-renderer';
import { provideSSRWidth } from '@vueuse/core';
import { createServer } from 'vite';
import { createSSRApp, h, nextTick } from 'vue';

const server = await createServer({
    configFile: false,
    cacheDir: 'node_modules/.vite-tests/web-ui',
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
    siteBilling: { active: 1, covered: 1, can_activate: false, can_purchase: false, pending: false, ends_at: null },
    siteActivation: null,
    siteNotice: null,
    canBill: false,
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
    const { createInertiaApp } = await server.ssrLoadModule('@inertiajs/vue3');
    const { default: Screen } = await server.ssrLoadModule(
        `/resources/js/${component}.vue`,
    );
    const warnings = [];
    const response = await createInertiaApp({
        page: {
            component: component.replace(/^pages\//, ''),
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

test('notification history presents an event title, supporting detail and topic with a separate bell count', async () => {
    const entry = {
        id: 'notice-1',
        title: 'Pagamento confirmado',
        body: 'Plano Avançado · Acesso até 28/04/2027.',
        topic: 'billing_activity',
        topic_label: 'Plano e pagamentos',
        url: '/settings/billing',
        created_at: '2027-01-01T10:00:00+01:00',
        tone: 'success',
        read: false,
    };
    const html = await render(
        'pages/Notifications/Index',
        {
            currentWorkspace: {
                ...shared.currentWorkspace,
                legal_entity: { status: 'configured' },
            },
            notifications: {
                recent: [entry],
                unread: 1,
                data: [entry],
                links: [],
                from: 1,
                to: 1,
                total: 1,
            },
            unread: 1,
            topics: [{ label: entry.topic_label, value: entry.topic }],
            filters: { estado: 'todas', tema: '' },
        },
        '/notificacoes',
        390,
    );

    assert.match(html, /Ver notificações \(1 por ver\)/);
    assert.match(html, /Pagamento confirmado<\/span>/);
    assert.match(html, /Plano Avançado · Acesso até 28\/04\/2027\./);
    assert.match(html, /Plano e pagamentos/);
});

test('A4 and till printouts distinguish the electronic reference, full hash and AGT software notice', async () => {
    const reference = 'FE-1234-5678-90AB-CDEF';
    const digest = '0123456789abcdef'.repeat(4);
    const document = {
        document_no: 'RG TESTE/1',
        document_type: 'RG',
        document_type_label: 'Recibo',
        document_date: '2027-01-01',
        currency_code: 'AOA',
        company: {
            legal_name: 'Empresa',
            tax_identification_number: '5000000001',
        },
        customer: { name: 'Cliente', country_code: 'AO' },
        lines: [],
        tax_summary: [],
        totals: {
            gross_minor: 100,
            net_minor: 100,
            tax_minor: 0,
            settled_minor: 100,
        },
        agt_accepted: false,
        footer_text:
            'Emitido por programa validado n.º 123/AGT/2026 / facturac.ao',
        authenticity: {
            software_validation_number: '123/AGT/2026',
            digest: '01234567',
            full_digest: digest,
            signature_reference: reference,
            qr_svg: '<svg aria-label="QR de verificação AGT"></svg>',
        },
    };
    const sale = {
        payment_method_label: 'Numerário',
        tendered_minor: 100,
        change_minor: 0,
    };

    for (const [view, other] of [
        ['pages/Documents/Print', { shareUrl: null }],
        ['pages/Pos/Receipt', { sale }],
    ]) {
        const markup = await render(view, { document, ...other });
        const html = markup.match(/<article\b[\s\S]*?<\/article>/)?.[0];
        assert.ok(html);
        assert.ok(html.includes(document.footer_text));
        assert.match(html, /Assinatura electrónica · Referência Facturac/);
        assert.equal(html.split(reference).length, 2);
        assert.equal(html.split(digest).length, 2);
        assert.match(html, /SHA-256 do documento/);
        assert.match(html, /QR de verificação AGT/);
        assert.doesNotMatch(
            html,
            /Processado por programa|Aceite pela AGT|2026\/AGT/,
        );

        const legacy = structuredClone(document);
        delete legacy.authenticity.signature_reference;
        const previous = (
            await render(view, { document: legacy, ...other })
        ).match(/<article\b[\s\S]*?<\/article>/)?.[0];
        assert.ok(previous);
        assert.doesNotMatch(
            previous,
            /Referência Facturac|SHA-256 do documento/,
        );
        assert.ok(!previous.includes(digest));
    }
});

test('field feedback replaces the popup on the first invalid control and keeps its hint', async () => {
    let field;
    await render(
        'components/FormField',
        { label: 'Email', for: 'email', hintId: 'example' },
        '/login',
        390,
        (state) => {
            field = state;
        },
    );
    const validation = () => field.validation.value;
    const calls = [];
    const control = {
        isConnected: true,
        type: 'email',
        validity: { typeMismatch: true },
        focus: () => calls.push('focus'),
        scrollIntoView: () => calls.push('scroll'),
        form: {
            querySelector() {
                return control;
            },
        },
    };
    const event = {
        currentTarget: control,
        preventDefault: () => calls.push('prevent'),
    };
    assert.equal(validation()['aria-describedby'], 'example');
    await validation().onInvalid(event);
    assert.deepEqual(calls, ['prevent', 'focus', 'scroll']);
    assert.equal(validation()['aria-describedby'], 'email-error example');
    assert.equal(validation()['aria-invalid'], 'true');
    assert.match(field.message.value, /nome@empresa.ao/);
    validation().onInput();
    assert.equal(validation()['aria-invalid'], undefined);
    assert.equal(validation()['aria-describedby'], 'example');
    control.form.querySelector = () => ({});
    await validation().onInvalid(event);
    assert.deepEqual(calls, ['prevent', 'focus', 'scroll', 'prevent']);
    assert.equal(validation()['aria-invalid'], undefined);
});

test('inline validation leaves the error from a password comparison intact', async () => {
    let field;
    const message = 'As palavras-passe não coincidem.';
    const html = await render(
        'components/FormField',
        {
            label: 'Confirmar',
            for: 'confirmation',
            errorId: 'comparison-error',
            error: message,
        },
        '/register',
        390,
        (state) => {
            field = state;
        },
    );
    assert.match(html, /id="comparison-error"/);
    assert.equal((html.match(/role="alert"/g) ?? []).length, 1);
    const control = { isConnected: false, validity: { customError: true } };
    await field.validation.value.onInvalid({
        currentTarget: control,
        preventDefault() {},
    });
    assert.equal(field.message.value, message);
    assert.equal(
        field.validation.value['aria-describedby'],
        'comparison-error',
    );
});

test('field bindings expose a server error once alongside an existing hint', async () => {
    const { default: Field } = await server.ssrLoadModule(
        '/resources/js/components/FormField.vue',
    );
    const html = await renderToString(
        h(
            Field,
            {
                label: 'Palavra-passe',
                for: 'password',
                error: 'Escolha uma palavra-passe diferente.',
                hintId: 'password-hint',
            },
            {
                default: ({ validation }) =>
                    h('input', {
                        id: 'password',
                        type: 'password',
                        ...validation,
                    }),
            },
        ),
    );
    assert.match(
        html,
        /<input[^>]*aria-describedby="password-error password-hint"[^>]*>/,
    );
    assert.match(html, /<input[^>]*aria-invalid="true"/);
    assert.match(
        html,
        /<p[^>]*id="password-error"[^>]*>Escolha uma palavra-passe diferente\.<\/p>/,
    );
    assert.equal((html.match(/role="alert"/g) ?? []).length, 1);
});

test('registration keeps the password hint and the login actions remain associated with their fields', async () => {
    const html = await render(
        'pages/Auth/Register',
        { googleEnabled: false },
        '/register',
        390,
    );
    assert.match(html, /<input[^>]*aria-describedby="password-hint"[^>]*>/);
    const login = await render(
        'pages/Auth/Login',
        { canResetPassword: true, googleEnabled: false },
        '/login',
        390,
    );
    assert.match(login, /Esqueceu-se/);
    assert.match(login, /<label[^>]*for="password"[^>]*>Palavra-passe/);
    assert.match(login, /<input[^>]*autocomplete="current-password"[^>]*>/);
    assert.match(login, /Abrir conta/);
});

test('Google is an optional full-page sign-in before the forms and never replaces an invitation', async () => {
    for (const [component, path] of [
        ['pages/Auth/Login', '/login'],
        ['pages/Auth/Register', '/register'],
    ]) {
        const props = { googleEnabled: true, canResetPassword: true, canRequestReminder: true };
        const html = await render(component, props, path, 390);
        assert.match(html, /href="\/auth\/google\/redirect"/);
        assert.equal((html.match(/Continuar com Google/g) ?? []).length, 1);
        assert.ok(html.indexOf('Continuar com Google') < html.indexOf('<form'));
        assert.match(html, /name="password"/);
        if (path === '/register') {
            assert.match(html, /name="profile_reminder"/);
        }
        for (const blocked of [{ googleEnabled: false }, { invitation: 'a' }]) {
            const hidden = await render(component, { ...props, ...blocked }, path, 390);
            assert.doesNotMatch(hidden, /Continuar com Google|auth\/google\/redirect/);
        }
    }
});

test('only eligible registrations offer an unchecked company profile reminder', async () => {
    for (const [component, path, props] of [
        ['pages/Auth/Register', '/register', { googleEnabled: false }],
        ['pages/WorkspaceSetup', '/workspace/setup', { invitations: [] }],
    ]) {
        const html = await render(component, { ...props, canRequestReminder: true }, path, 390);
        const field = html.match(/<input[^>]*name="profile_reminder"[^>]*>/)?.[0];
        assert.ok(field);
        assert.match(field, /type="checkbox"/);
        assert.doesNotMatch(field, /\b(?:checked|required)\b/);
        assert.match(html, /48 horas/);
        assert.doesNotMatch(await render(component, { ...props, canRequestReminder: false }, path, 390), /name="profile_reminder"/);
    }

    const invited = await render('pages/Auth/Register', { googleEnabled: false, invitation: 'a', canRequestReminder: true }, '/register', 390);
    assert.doesNotMatch(invited, /name="profile_reminder"/);
});

test('the terms reminder uses the same clear choice for new and returning customers', async () => {
    const current = await render('components/TermsReacceptanceNotice', {
        legal: { ...shared.legal, terms_reacceptance_required: true },
    });
    assert.match(current, /Termos e Condições/);
    assert.match(current, /href="\/termos"/);
    assert.match(current, /Aceito/);
    assert.doesNotMatch(current, /Actualizámos/);
    assert.doesNotMatch(
        await render('components/TermsReacceptanceNotice'),
        /Aceito/,
    );
});

test('AGT keeps an identifiable state link in the phone header', async () => {
    for (const verified of [false, true]) {
        const html = await render(
            'components/AgtStateChip',
            { currentWorkspace: { legal_entity: { agt: { verified } } } },
            '/dashboard',
            320,
        );
        assert.ok(html.includes('href="/agt/connection"'));
        const state = verified ? 'AGT ligada' : 'AGT por verificar';
        assert.ok(html.includes('aria-label="' + state + '"'));
        assert.match(html, /<span[^>]*>AGT<\/span>/);
    }

    const empty = await render(
        'components/AgtStateChip',
        { currentWorkspace: null },
        '/dashboard',
        390,
    );
    assert.doesNotMatch(empty, /href=/);
});

test('the public studio offers payment artwork only for a published method and shares no workspace details', async () => {
    const guest = await render(
        'pages/ShareStudio',
        {
            auth: { user: null, workspaces: [] },
            currentWorkspace: null,
            payments: [],
        },
        '/partilhar',
        390,
    );
    const html = guest.split('</script>').pop();
    assert.match(html, /Página inicial/);
    assert.match(html, /Descarregar PNG/);
    assert.match(html, /Funcionalidades/);
    assert.doesNotMatch(html, />Pagamentos<|>Partilhar<|blob:/);

    const member = await render(
        'pages/ShareStudio',
        { payments: [{ name: 'PayPay', url: '/brand/payments/paypay.png' }] },
        '/partilhar',
        1280,
    );
    const studio = member.split('</script>').pop();
    assert.match(studio, /Voltar a Hoje/);
    assert.match(studio, />Pagamentos</);
    assert.match(studio, /https:\/\/wa\.me\/\?text=/);
    assert.match(studio, /https%3A%2F%2Ffacturac\.ao%2F/);
    assert.doesNotMatch(
        studio,
        /Empresa de teste|workspace_1|demo@example\.test/,
    );
});

test('landing pricing offers only published periods, names the limit and handles an empty catalogue', async () => {
    const pricing = (html) => {
        const section = html.match(
            /<section\b[^>]*id="precos"[^>]*>([\s\S]+?)<\/section>/,
        );
        assert.ok(section);

        return section[1].replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ');
    };
    const base = {
        auth: { user: null, workspaces: [] },
        currentWorkspace: null,
        plans: [],
        contact: { company: null, support_email: null },
        footer: { whatsapp: null, networks: [], payments: [] },
        setupGuideUrl: '/guia-primeiros-passos.pdf',
        provinceCount: 21,
        trialDays: 0,
    };
    const empty = await render(
        'pages/Landing',
        { ...base, packages: [] },
        '/',
        390,
    );
    assert.ok(empty.includes('href="/guia-primeiros-passos.pdf"'));
    assert.match(empty, /href="\/partilhar"/);
    assert.doesNotMatch(empty, /wa\.me\//);
    assert.doesNotMatch(empty, /aria-label="Consentimento de cookies"/);
    const firstVisit = await render(
        'pages/Landing',
        {
            ...base,
            packages: [],
            legal: { ...shared.legal, cookie_consent_required: true },
            footer: {
                ...base.footer,
                payments: [
                    {
                        name: 'PayPay',
                        description: 'Carteira',
                        url: '/brand/payments/paypay.png',
                    },
                ],
            },
        },
        '/',
        390,
    );
    assert.match(
        firstVisit,
        /Meios de pagamento[\s\S]+<\/footer>\s*<div[^>]*aria-label="Consentimento de cookies"[^>]*class="sticky /,
    );
    assert.match(firstVisit, /Apenas essenciais/);
    assert.match(firstVisit, /Aceitar todos/);
    assert.match(empty, /Prepare rascunhos/);
    assert.doesNotMatch(
        empty,
        /Escolha um pacote|dias grátis|Passa a produção|Opções para este pacote/,
    );

    const starter = {
        name: 'Base',
        trial_days: 0,
        summary: null,
        features: ['Registo de clientes'],
        monthly_document_limit: 1,
        is_featured: false,
        prices: [
            {
                amount: '2 750',
                currency: 'AOA',
                interval: 'monthly',
                months: 1,
                interval_label: 'Mensal',
                period_label: 'por mês',
                monthly_equivalent: '2 750',
                saving_percentage: null,
            },
        ],
    };
    const advanced = {
        ...starter,
        name: 'Completo',
        is_featured: true,
        monthly_document_limit: null,
        features: [...starter.features, 'Relatórios'],
        prices: [
            {
                amount: '62 400',
                currency: 'AOA',
                interval: 'annual',
                months: 12,
                interval_label: 'Anual',
                period_label: 'por ano',
                monthly_equivalent: '5 200',
                saving_percentage: null,
            },
        ],
    };
    const offer = { ...base, packages: [starter, advanced], trialDays: 1 };
    const initial = pricing(await render('pages/Landing', offer, '/', 1280));
    assert.match(initial, /durante 1 dia\./);
    assert.doesNotMatch(initial, /sem cartão/i);
    assert.match(initial, /1 documento fiscal por mês/);
    assert.match(initial, /Documentos fiscais ilimitados/);
    assert.match(initial, /2 750/);
    assert.match(initial, /Ver preço anual/);
    assert.doesNotMatch(initial, /62 400|5 200|undefined/);
    const annual = pricing(
        await render('pages/Landing', offer, '/', 390, (state) =>
            state.choosePeriod('annual'),
        ),
    );
    assert.match(annual, /62 400/);
    assert.match(annual, /5 200/);
    assert.match(annual, /Ver preço mensal/);
    assert.doesNotMatch(annual, /2 750|undefined/);
});

test('the six shop examples agree with the receipt, keep their amounts separate and support keyboard navigation', async () => {
    let demo;
    const html = await render(
        'components/LandingPractice',
        {},
        '/',
        375,
        (state) => {
            demo = state;
        },
    );
    assert.match(html, /Café do Planalto/);
    assert.match(html, /Exemplo sem valor fiscal/);
    assert.equal((html.match(/role="tab"/g) ?? []).length, 6);
    assert.equal((html.match(/aria-selected="true"/g) ?? []).length, 1);
    assert.doesNotMatch(html, /<form|<input/);

    const receipt = () => demo.paper.value;
    const total = () => receipt().amount.replace(/\s+/g, ' ');
    const choose = (id) =>
        demo.choose(
            demo.examples.findIndex((example) => example.id === id),
            { detail: 1 },
        );
    const key = (value) => {
        let handled = false;
        demo.navigate({
            key: value,
            preventDefault: () => {
                handled = true;
            },
        });

        return handled;
    };
    assert.equal(total(), '15 000 Kz');
    demo.choice.value = 3;
    assert.equal(total(), '22 500 Kz');
    assert.equal(key('ArrowRight'), true);
    assert.equal(demo.current.value.id, 'counter');
    assert.equal(total(), '5 000 Kz');
    demo.choice.value = 0;
    assert.equal(total(), '0 Kz');
    demo.choice.value = 2;
    assert.equal(total(), '10 000 Kz');

    choose('balance');
    assert.equal(total(), '30 000 Kz');
    demo.choice.value = 2;
    assert.equal(total(), '0 Kz');
    choose('purchases');
    assert.equal(receipt().reference, '1 fornecedor');
    assert.equal(total(), '30 000 Kz');
    demo.choice.value = 0;
    assert.equal(receipt().reference, '1 fornecedor');
    assert.equal(total(), '18 000 Kz');
    choose('credit');
    assert.equal(demo.maximum.value, 3);
    demo.choice.value = 2;
    assert.equal(total(), '15 000 Kz');
    assert.equal(key('End'), true);
    assert.equal(demo.current.value.id, 'net');
    assert.equal(total(), '100 500 Kz');
    demo.choice.value = 0;
    assert.equal(total(), '114 000 Kz');
    key('ArrowRight');
    assert.equal(total(), '22 500 Kz');
    assert.equal(key('Tab'), false);
    key('ArrowLeft');
    assert.equal(demo.current.value.id, 'net');
    key('Home');
    assert.equal(demo.current.value.id, 'sale');
});

test('each SDK filter changes both the printable code and the preview rows without sending an operation', async () => {
    let sdk;
    const html = await render(
        'components/LandingDevelopers',
        { supportEmail: null, integrationPackages: [] },
        '/',
        390,
        (state) => {
            sdk = state;
        },
    );
    assert.match(html, /Filtrar o exemplo por tipo de documento/);
    assert.match(html, /Dados fictícios/);
    assert.match(html, /Simular pedido repetido/);
    assert.doesNotMatch(html, /<form/);

    for (const [type, count] of [
        ['all', 5],
        ['FT', 2],
        ['FR', 2],
        ['NC', 1],
    ]) {
        sdk.changeFilter(type, { detail: 0 });
        const data = sdk.documents.value;
        const snippet = sdk.examples.value.find(
            (example) => example.id === 'documents',
        );
        assert.equal(data.length, count);
        assert.ok(data.every((doc) => type === 'all' || doc.type === type));
        const visible = snippet.lines
            .map((line) => line.map((token) => token.text).join(''))
            .join('\n');
        assert.equal(visible.includes('type:'), type !== 'all');

        if (type !== 'all') {
            assert.ok(visible.includes("type: '" + type + "'"));
        }

        assert.ok(snippet.code.endsWith(visible));
        assert.match(snippet.code, /process\.env\.FACTURAC_TOKEN!/);
    }

    assert.match(sdk.examples.value[0].code, /gross_total_minor \/ 100/);
    sdk.toggleUnit({ detail: 0 });
    assert.equal(sdk.kwanzas.value, false);
    assert.doesNotMatch(sdk.examples.value[0].code, /gross_total_minor \/ 100/);
    assert.equal(sdk.documents.value.length, 1);
    sdk.onTabKeydown({ key: 'ArrowLeft', preventDefault() {} }, 0);
    assert.equal(sdk.selected.value, 'sandbox');
    sdk.onTabKeydown({ key: 'Home', preventDefault() {} }, 3);
    assert.equal(sdk.selected.value, 'documents');
});

test('landing previews switch the description and both image sizes together', async () => {
    const screens = [
        ['Hoje', 'today', 'iphone-today', 'quanto facturou'],
        [
            'Documentos',
            'documents',
            'documents-compact',
            'número e veja a resposta da AGT',
        ],
        [
            'Despesas',
            'expenses',
            'expenses-compact',
            'mesmo NIF identifica o fornecedor',
        ],
    ];

    for (const [step, expected] of [
        [0, 0],
        [1, 1],
        [-1, 2],
        [3, 0],
    ]) {
        const [title, image, phone, description] = screens[expected];
        const html = await render(
            'components/LandingShowcase',
            {},
            '/',
            390,
            (setup) => setup.move(step),
        );

        assert.equal(html.match(/aria-pressed="true"/g)?.length, 1);
        assert.ok(html.includes('aria-label="Ampliar o ecrã ' + title + '"'));
        assert.ok(html.includes('/images/landing/' + image + '-1440.webp'));
        assert.ok(html.includes('/images/landing/' + image + '-2880.webp'));
        assert.ok(html.includes('/images/landing/' + phone + '.webp'));
        assert.ok(html.includes(description));
    }
});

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
    assert.equal((html.match(/flex-grow:/g) ?? []).length, 4);
    assert.doesNotMatch(html, /NaN|Infinity|<text\b/);
    assert.match(html, /Rascunhos, 7, &lt;0,1%/);
    assert.match(html, /30[\s\u00a0\u202f]?057/);
    assert.match(html, /Em atraso/);
    assert.match(html, /<button\b[^>]*aria-label="Sem saldo, /);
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
    assert.doesNotMatch(
        html,
        /Cada ponto colorido corresponde|flex-grow:|NaN|Infinity|%<\/text>/,
    );
});

test('the Hoje bar keeps exact proportions, even for zero and tiny shares', async () => {
    const { chartShare } = await server.ssrLoadModule(
        '/resources/js/lib/chart-axis.ts',
    );
    assert.equal(chartShare(0, 0), '0%');
    assert.equal(chartShare(9999, 10000), '>99,9%');
    assert.equal(chartShare(1, 10000), '<0,1%');
    assert.equal(chartShare(1, 1000), '0,1%');
    assert.equal(chartShare(22, 64), '34,4%');
    assert.equal(chartShare(1, 1), '100%');

    for (const [cleared, current, overdue, drafts] of [
        [0, 0, 0, 0],
        [0, 0, 1, 0],
        [2, 0, 2, 0],
        [5, 5, 45, 45],
        [5000, 1, 7, 19],
        [1, 1, 1, 1],
        [1, 999999, 0, 0],
        [1, 10, 0, 1234],
    ]) {
        const issued = cleared + current + overdue;
        const total = issued + drafts;
        const html = await render(
            'components/dashboard/DocumentBalanceOverview',
            {
                summary: {
                    from: '2026-12-01',
                    to: '2026-12-29',
                    cleared,
                    current,
                    overdue,
                    drafts,
                    issued,
                    total,
                },
                period: 'dezembro',
                href: '/documentos',
            },
        );
        assert.doesNotMatch(
            html,
            /NaN|Infinity|undefined|<path[^>]* d="M[ -]?[0-9.]+,[ -]?[0-9.]+ A/,
        );
        assert.equal((html.match(/class="balance-track"/g) ?? []).length, 1);
        assert.equal((html.match(/<li\b/g) ?? []).length, 4);
        const counts = [cleared, current, overdue, drafts];
        assert.deepEqual(
            [...html.matchAll(/flex-grow:\s*(\d+)/g)].map(([, value]) =>
                Number(value),
            ),
            counts.filter(Boolean),
        );

        for (const count of counts) {
            const share = chartShare(count, total)
                .replace('<', '&lt;')
                .replace('>', '&gt;');
            assert.ok(html.includes('>' + share + '</span>'), share);
        }
    }
});

test('Hoje offers the same sales figures to keyboard and touch users and restores a pinned selection', async () => {
    let chart;
    const html = await render(
        'components/dashboard/DocumentBalanceOverview',
        {
            summary: {
                from: '2026-12-01',
                to: '2026-12-29',
                cleared: 22,
                current: 29,
                overdue: 7,
                drafts: 6,
                issued: 58,
                total: 64,
            },
            period: 'dezembro',
            href: '/documentos',
        },
        '/dashboard',
        390,
        (state) => {
            chart = state;
        },
    );
    assert.equal((html.match(/flex-grow:/g) ?? []).length, 4);
    assert.equal((html.match(/<button\b/g) ?? []).length, 4);

    for (const [, body] of html.matchAll(
        /<button\b[^>]*>([\s\S]*?)<\/button>/g,
    )) {
        assert.match(body, /class="balance-count"[^>]*>\d+/);
        assert.match(body, /class="balance-share"[^>]*>[\d,]+%/);
    }

    assert.match(html, /34,4%<\/span>/);
    assert.match(html, /9,4%<\/span>/);
    assert.match(html, /aria-label="Por vencer, 29, 45,3%"/);
    assert.match(html, /aria-label="Em atraso, 7, 10,9%"/);
    assert.equal(chart.active.value, undefined);
    chart.toggle('overdue');
    assert.equal(chart.active.value.count, 7);
    chart.preview('drafts', { pointerType: 'touch' });
    assert.equal(chart.active.value.count, 7);
    chart.preview('current', { pointerType: 'mouse' });
    assert.equal(chart.active.value.count, 29);
    chart.hovered.value = null;
    assert.equal(chart.active.value.count, 7);
    chart.toggle('overdue');
    assert.equal(chart.active.value, undefined);
    chart.toggle('drafts');
    assert.equal(chart.active.value.key, 'drafts');
    chart.reset();
    assert.equal(chart.active.value, undefined);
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

test('links to sections keep the same page name and active navigation as the base URL', async () => {
    for (const [url, label] of [
        ['/onboarding#company-profile', 'Preparar empresa'],
        ['/settings/security#passkeys', 'Conta e segurança'],
        ['/despesas?category=travel#despesas', 'Despesas'],
        ['/ajuda/guia#caixa-agt', 'Guia de utilização'],
    ]) {
        const html = await render('components/AppHeader', {}, url, 1440);
        const match = html.match(
            /aria-current="location"[^>]*>([^<]+)<\/span>/,
        );
        assert.equal(match?.[1]?.trim(), label, url);
    }
});

test('the breadcrumb and heading follow the selected document and distinguish editing a saved draft', async () => {
    const { props } = await invoiceEditor();
    const documentTypes = [
        ['FT', 'Factura', true],
        ['FR', 'Factura/Recibo', true],
        ['GF', 'Factura genérica', true],
        ['TV', 'Talão de venda', false],
        ['RG', 'Recibo', false],
        ['NC', 'Nota de crédito', true],
        ['ND', 'Nota de débito', true],
    ].map(([value, label, is_feminine]) => ({
        ...props.documentTypes[0],
        value,
        label,
        is_feminine,
    }));

    for (const id of [null, 'draft']) {
        const editor = await invoiceEditor({
            documentTypes,
            document: { ...props.document, public_id: id, document_type: 'RG' },
        });
        const expected = id ? 'Editar recibo' : 'Novo recibo';
        assert.match(
            editor.html,
            new RegExp('aria-current="location"[^>]*>' + expected + '</span>'),
        );
        assert.match(editor.html, new RegExp('<h1[^>]*>' + expected + '</h1>'));

        for (const type of documentTypes) {
            editor.form.document_type = type.value;
            const verb = id ? 'Editar' : type.is_feminine ? 'Nova' : 'Novo';
            assert.equal(
                editor.editorTitle.value,
                verb + ' ' + type.label.toLowerCase(),
            );
        }
    }
});

test('switching sites replaces the selected series and never substitutes another site or year', async () => {
    const base = await invoiceEditor();
    const establishments = [
        ...base.props.establishments,
        { public_id: 'branch', name: 'Kilamba', code: 'LOJA2' },
        { public_id: 'third', name: 'Outra loja', code: 'LOJA3' },
    ];
    const eligibleSeries = [
        ['head-office', 2026],
        ['branch', 2026],
        ['third', 2027],
    ].map(([site, year], index) => ({
        public_id: 'series-' + index,
        device: true,
        environment: 'production',
        series_code: 'FT' + index,
        series_year: year,
        document_type: 'FT',
        establishment_public_id: site,
        next_number: index + 1,
        remaining_numbers: 100,
    }));
    const editor = await invoiceEditor({
        establishments,
        eligibleSeries,
        document: { ...base.props.document, establishment_public_id: 'branch' },
    });
    assert.equal(editor.issueForm.series_public_id, 'series-1');

    for (const [site, expected] of [
        ['head-office', 'series-0'],
        ['third', ''],
        ['branch', 'series-1'],
    ]) {
        editor.form.establishment_public_id = site;
        await nextTick();
        assert.deepEqual(
            editor.compatibleSeries.value.map((item) => item.public_id),
            expected ? [expected] : [],
        );
    }
});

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

test('a saved draft outside the AOA policy keeps its amounts visible without save, signing or rehearsal', async () => {
    const base = await invoiceEditor();

    for (const [currency, rate] of [
        ['USD', '1.000000'],
        ['AOA', '1.000001'],
    ]) {
        const editor = await invoiceEditor({
            document: {
                ...base.props.document,
                public_id: 'saved',
                revision: 3,
                currency_code: currency,
                exchange_rate: rate,
            },
            permissions: { issue: true },
            guardrails: { issuing_verified: true },
            eligibleSeries: [
                {
                    public_id: 'series',
                    device: true,
                    environment: 'production',
                    series_code: 'FT26',
                    series_year: 2026,
                    document_type: 'FT',
                    establishment_public_id: 'head-office',
                    next_number: 1,
                    remaining_numbers: 100,
                },
            ],
        });

        assert.match(editor.html, /Rascunho apenas para consulta/);
        assert.match(editor.html, /Novo rascunho em AOA/);
        assert.doesNotMatch(editor.html, /Simular assinatura/);
        assert.match(editor.html, /<button[^>]*disabled[^>]*aria-keyshortcuts/);
        assert.equal(editor.form.currency_code, currency);
        assert.equal(editor.form.exchange_rate, rate);
        assert.equal(editor.canStartIssue.value, false);
        assert.equal(editor.canReviewSavedDraft.value, false);
    }

    assert.doesNotMatch(base.html, /Rascunho apenas para consulta/);
    assert.match(base.html, /AOA \(Kz\)/);
});

test('the composer distinguishes pre-discount value, discount, tax and converted amount in the correct currencies', async () => {
    const { props } = await invoiceEditor();
    const editor = await invoiceEditor({
        currencies: ['AOA'],
        document: {
            ...props.document,
            currency_code: 'USD',
            exchange_rate: '10',
            lines: [
                {
                    ...props.document.lines[0],
                    unit_price: '100',
                    discount_percentage: '10',
                },
            ],
        },
    });
    const summary = editor.html.match(
        /<aside[^>]*aria-label="Totais e emissão"[\s\S]*?<\/aside>/,
    )?.[0];
    assert.ok(summary);
    const text = summary.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ');
    assert.match(
        text,
        /Subtotal 100,00 USD Descontos − 10,00 USD Impostos 12,60 USD Total a receber 102,60 USD Equivalente em AOA 1 ?026,00 Kz/,
    );
    assert.equal((editor.html.match(/Guardar rascunho/g) ?? []).length, 1);
    assert.match(editor.html, /aria-keyshortcuts="Control\+S Meta\+S"/);
    assert.equal(editor.form.lines[0].discount_percentage, '10');
    assert.doesNotMatch((await invoiceEditor()).html, /−\s*0,00\sKz/);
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

test('the invoice table exposes the exact VAT rate or exemption without changing the full menu', async () => {
    const { props } = await invoiceEditor();
    const [normal] = props.taxTreatments;
    const cases = [
        ['14', null, 'IVA', 'IVA 14%'],
        ['5', null, 'IVA', 'IVA 5%'],
        ['7', null, 'IVA', 'IVA 7%'],
        ['1', null, 'IVA', 'IVA 1%'],
        ['0', 'M00', 'IVA', 'M00 · Isento'],
        ['0', 'M04', 'IVA', 'M04 · Isento'],
        ['0', 'M02', 'NS', 'M02 · Não sujeito'],
    ];
    const taxTreatments = cases.map(
        ([percentage, exemption_code, type], i) => ({
            ...normal,
            percentage,
            exemption_code,
            type,
            value: String(i),
            label: 'Opção ' + i,
        }),
    );
    const editor = await invoiceEditor({ taxTreatments });
    const options = editor.taxTreatmentOptions(editor.form.lines[0]);
    assert.deepEqual(
        options.map((row) => row.compactLabel),
        cases.map((row) => row[3]),
    );
    assert.deepEqual(
        options.map((row) => row.label),
        taxTreatments.map((row) => row.label),
    );
    assert.deepEqual(
        options.map((row) => row.value),
        taxTreatments.map((row) => row.value),
    );
});

test('a short sale folds complete lines only, and the same money is visible before and after editing', async () => {
    const editor = await invoiceEditor();
    editor.typedSale.value = '2 café, 4 café';
    editor.addTypedSale();
    const [first, second] = editor.form.lines;
    assert.equal(editor.form.lines.length, 2);
    assert.equal(editor.foldedLines.value[first.key], true);
    assert.equal(editor.foldedLines.value[second.key], true);
    const summary = editor.mobileSummaries.value[0];
    assert.match(summary.total, /10\s?260,00\sKz/);
    assert.equal(summary.quantity, '2 UN');
    assert.equal(summary.treatment, 'IVA 14%');
    const before = editor.totals.value.gross;
    editor.foldedLines.value[first.key] = false;
    assert.equal(editor.totals.value.gross, before);
    first.discount_percentage = '5';
    assert.equal(editor.mobileSummaries.value[0].discount, '5');
    assert.match(editor.mobileSummaries.value[0].total, /9\s?747,00\sKz/);
    first.unit_price = '1,001';
    assert.equal(editor.mobileSummaries.value[0], null);
    editor.form.setError('lines.1.tax.percentage', 'Verifique a taxa.');
    editor.revealFormProblems();
    assert.equal(editor.mobileSummaries.value[1], null);
    assert.equal(editor.foldedLines.value[second.key], false);
    assert.equal(editor.lineDetailsOpen.value[second.key], true);
    assert.equal('foldedLines' in editor.form.data(), false);
});

test('entering a sale never discards a partially written manual line', async () => {
    const editor = await invoiceEditor();
    const first = editor.form.lines[0];
    first.product_code = 'ESCOLHIDO';
    editor.typedSale.value = '3 café';
    editor.addTypedSale();
    assert.equal(editor.form.lines.length, 2);
    assert.equal(editor.form.lines[0].product_code, 'ESCOLHIDO');
    assert.equal(editor.mobileSummaries.value[0], null);
    assert.equal(editor.form.lines[1].quantity, '3');
});

test('undo puts the exact draft item and each indexed validation message back on its own line', async () => {
    const editor = await invoiceEditor();
    editor.typedSale.value = '2 café, 4 café a 200, 1 café';
    editor.addTypedSale();
    const before = JSON.parse(JSON.stringify(editor.form.data()));
    const gross = editor.totals.value.gross;
    const original = {
        'customer.name': 'Nome',
        'lines.0': 'Rever a primeira linha',
        'lines.1.product_description': 'Texto em falta',
        'lines.2.tax.percentage': 'Taxa inválida',
    };
    editor.form.setError({ ...original });
    const previousDocument = globalThis.document;

    try {
        globalThis.document = { getElementById: () => null };
        await editor.removeLine(1);
        assert.equal(editor.form.lines.length, 2);
        assert.equal(editor.form.lines[1].quantity, '1');
        assert.equal(
            editor.form.errors['lines.1.tax.percentage'],
            'Taxa inválida',
        );
        assert.equal(
            editor.form.errors['lines.1.product_description'],
            undefined,
        );
        assert.equal(editor.form.errors['customer.name'], 'Nome');
        assert.equal(editor.form.errors['lines.0'], 'Rever a primeira linha');
        assert.equal('removedLine' in editor.form.data(), false);
        editor.form.processing = true;
        await editor.restoreLine();
        assert.equal(editor.form.lines.length, 2);
        editor.form.processing = false;
        await editor.restoreLine();
        await editor.restoreLine();
        assert.equal(editor.totals.value.gross, gross);
        assert.deepEqual(editor.form.data(), before);
        assert.deepEqual(editor.form.errors, original);
        assert.equal(editor.removedLine.value, null);
    } finally {
        if (previousDocument === undefined) {
            delete globalThis.document;
        } else {
            globalThis.document = previousDocument;
        }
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
    assert.match(
        html,
        /<summary[^>]*pointer-coarse:min-h-11[^>]*>[^]*?Guias de origem dos artigos/,
    );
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

test('the secondary menu groups operations and company controls while naming the active location', async () => {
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
    assert.doesNotMatch(html, /href="\/support\/empresas"/);
    assert.match(html, /Mais opções, Orçamentos/);
    assert.match(html, /Operações/);
    assert.match(html, /Empresa e conta/);
});

test('purchase navigation follows the active role and stays private during support access', async () => {
    for (const [role, canRead, canImport] of [
        ['owner', true, true],
        ['administrator', true, true],
        ['accountant', true, false],
        ['billing', false, false],
        ['viewer', false, false],
    ]) {
        const html = await render('components/AppSidebar', {
            auth: {
                ...shared.auth,
                workspaces: [{ ...shared.auth.workspaces[0], role }],
            },
            currentWorkspace: { ...shared.currentWorkspace, role },
        });
        assert.equal(html.includes('href="/agt/inbox"'), canImport);
        assert.equal(html.includes('href="/despesas"'), canRead);
        assert.equal(html.includes('href="/fornecedores"'), canRead);
    }

    const support = await render('components/AppSidebar', {
        impersonation: { name: 'Conta de teste' },
    });
    assert.doesNotMatch(
        support,
        /href="\/despesas"|href="\/fornecedores"|href="\/agt\/inbox"/,
    );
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

test('company navigation has no staff destinations even with a stray WiPay grant', async () => {
    for (const name of ['AppSidebar', 'MobileTabBar', 'SidebarNavigation']) {
        const html = await render(
            'components/' + name,
            {
                auth: {
                    ...shared.auth,
                    user: {
                        ...shared.auth.user,
                        is_support_staff: false,
                        can_manage_wipay: true,
                    },
                },
            },
            '/dashboard',
        );
        assert.doesNotMatch(html, /href="\/support(?:\/|")|Equipa Facturac/);
    }
});

test('staff menus keep the active support tool clear on desktop, mobile and in the drawer', async () => {
    const props = {
        auth: {
            ...shared.auth,
            user: { ...shared.auth.user, is_support_staff: true },
        },
    };

    for (const component of [
        'AppSidebar',
        'MobileTabBar',
        'SidebarNavigation',
    ]) {
        const html = await render(
            'components/' + component,
            props,
            '/support/pacotes',
        );
        assert.match(html, /href="\/support\/pacotes"/);
        assert.equal((html.match(/aria-current="page"/g) ?? []).length, 1);
        assert.doesNotMatch(
            html,
            /Nova factura|href="\/despesas"|Mudar de empresa|Mudar de espaço|href="\/dividas"/,
        );

        if (component !== 'MobileTabBar') {
            for (const title of [
                'Equipa Facturac',
                'Atendimento',
                'Comercial',
                'Plataforma',
                'Área de cliente',
            ]) {
                assert.ok(html.includes(title), title);
            }

            assert.match(html, /href="\/support\/cupoes"/);
            assert.match(html, /href="\/support\/agt"/);
            assert.doesNotMatch(html, /href="\/support\/wipay"/);
        }
    }

    const standard = await render('components/AppSidebar', props, '/dashboard');
    assert.match(standard, /Nova factura/);
    assert.match(standard, /Mais opções/);
    assert.match(standard, /href="\/support"/);
});

test('only authorised staff see Google, and saving and activating require different controls', async () => {
    const auth = {
        ...shared.auth,
        user: { ...shared.auth.user, is_support_staff: true, can_manage_google_sign_in: true },
    };
    const menu = await render('components/AppSidebar', { auth }, '/support/google');
    assert.match(menu, /href="\/support\/google"/);
    assert.doesNotMatch(menu, /href="\/support\/wipay"/);
    assert.equal((menu.match(/aria-current="page"/g) ?? []).length, 1);
    for (const change of [
        { is_support_staff: false },
        { can_manage_wipay: true, can_manage_google_sign_in: false },
    ]) {
        const hidden = await render(
            'components/AppSidebar',
            { auth: { ...auth, user: { ...auth.user, ...change } } },
            '/support',
        );
        assert.doesNotMatch(hidden, /href="\/support\/google"/);
    }

    const callbackUrl = 'https://facturac.ao/auth/google/callback';
    const view = (canChange, fields = {}) =>
        render(
            'pages/Support/GoogleSignIn',
            { auth, canChange, callbackUrl, settings: { revision: 1, ...fields } },
            '/support/google',
            390,
        );
    const readOnly = await view(false);
    assert.doesNotMatch(readOnly, /Client Secret|Guardar sem activar/);
    const form = await view(true);
    assert.match(form, /https:\/\/facturac.ao\/auth\/google\/callback/);
    assert.match(form, /Guardar sem activar/);
    assert.equal((form.match(/type="password"/g) ?? []).length, 2);
    assert.doesNotMatch(form, /Activar entrada|name="client_secret"|name="client_id"/);
    const pending = await view(true, { pendingId: '••••123456' });
    assert.match(pending, /Activar entrada/);
    assert.doesNotMatch(pending, /Client Secret|Guardar sem activar/);
    assert.match(await view(true, { enabled: true, activeId: '••••123456' }), /Pausar entrada/);
    assert.match(await view(true, { paused: true, activeId: '••••123456' }), /Retomar entrada/);
    assert.match(
        await render('pages/Auth/ConfirmPassword', { googleLinked: true }, '/user/confirm-password'),
        /palavra-passe da Facturac/,
    );
});

test('only designated staff see WiPay, with separate read-only, verification and activation states', async () => {
    const auth = {
        ...shared.auth,
        user: {
            ...shared.auth.user,
            is_support_staff: true,
            can_manage_wipay: true,
        },
    };
    const gateway = {
        environment: 'sandbox',
        available: false,
        revision: 1,
        activatedAt: null,
        activeId: null,
        pausedAt: null,
        pendingId: null,
        checkedAt: null,
    };
    const view = async (canChange, fields = {}) => {
        const page = await render(
            'pages/Support/WiPay',
            { auth, canChange, gateway: { ...gateway, ...fields } },
            '/support/wipay',
            1280,
        );

        return page.split('</script>').pop();
    };
    const menu = await render(
        'components/AppSidebar',
        { auth },
        '/support/wipay',
    );
    assert.match(menu, /href="\/support\/wipay"/);
    assert.equal((menu.match(/aria-current="page"/g) ?? []).length, 1);
    const readOnly = await view(false);
    assert.match(readOnly, /Modo de testes/);
    assert.doesNotMatch(
        readOnly,
        /Client Secret|Testar sem guardar|Verificar e guardar|Activar pagamentos reais/,
    );
    const form = await view(true);
    assert.match(form, /href="\/support\/wipay\/reconciliacoes"/);
    const merchantForm =
        form.match(
            /<form[^>]*aria-labelledby="merchant-credentials"[^>]*>[\s\S]*?<\/form>/,
        )?.[0] ?? '';
    const buttons =
        merchantForm.match(/<button\b[^>]*>[\s\S]*?<\/button>/g) ?? [];
    const submissions = buttons.filter((button) =>
        button.includes('type="submit"'),
    );
    assert.equal(submissions.length, 1);
    assert.match(submissions[0], /Testar sem guardar/);
    assert.match(
        buttons.find((button) => button.includes('Verificar e guardar')) ?? '',
        /type="button"/,
    );
    assert.ok(
        merchantForm.indexOf('Testar sem guardar') <
            merchantForm.indexOf('Verificar e guardar'),
    );
    assert.equal((form.match(/type="password"/g) ?? []).length, 2);
    assert.doesNotMatch(form, /Activar pagamentos reais/);
    const pending = await view(true, {
        pendingId: 'wp_••••1234',
        checkedAt: '2026-12-30T12:33:00Z',
    });
    assert.match(pending, /wp_••••1234/);
    assert.match(pending, /Activar pagamentos reais/);
    assert.doesNotMatch(pending, /type="password"/);
    assert.match(
        await view(true, {
            activeId: 'wp_••••1234',
            available: true,
            environment: 'production',
        }),
        /Suspender pagamentos/,
    );
});

test('a company with multiple sites does not appear to be invoicing from headquarters in every view', async () => {
    const html = await render(
        'components/AppSidebar',
        {
            currentWorkspace: {
                ...shared.currentWorkspace,
                legal_entity: {
                    establishment_count: 3,
                    establishment_name: 'Sede',
                },
            },
        },
        '/agt/connection',
    );
    assert.match(html, /3 estabelecimentos/);
    assert.doesNotMatch(html, />Sede</);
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
    assert.match(html, /href="\/support\/empresas"/);
    assert.match(html, /href="\/support\/reclamacoes"/);
    assert.match(html, /href="\/support\/pacotes"/);
    assert.match(html, /href="\/support\/receitas"/);
    assert.match(html, /href="\/support\/documentos-extra"/);
});

test('the company directory shows registration details, filters, pagination and empty results', async () => {
    const page = (data) =>
        render(
            'pages/Support/Companies',
            {
                auth: {
                    ...shared.auth,
                    user: { ...shared.auth.user, is_support_staff: true },
                },
                filters: {
                    search: 'Kianda',
                    status: 'configured',
                    review: 'possible',
                    nif: '',
                },
                counts: {
                    accounts: 28,
                    registrations: 29,
                    possible: 26,
                    test: 2,
                    invalid: 0,
                    generic: 0,
                    pending: 1,
                    attention: 0,
                },
                statuses: [
                    { value: 'configured', label: 'Perfil configurado' },
                ],
                companies: {
                    data,
                    total: data.length ? 26 : 0,
                    current_page: 1,
                    last_page: data.length ? 2 : 1,
                    prev_page_url: null,
                    next_page_url: data.length
                        ? '/support/empresas?search=Kianda&status=configured&page=2'
                        : null,
                },
            },
            '/support/empresas',
            390,
        );
    const html = await page([
        {
            public_id: 'company_1',
            name: 'Kianda Comércio',
            trade_name: 'Loja Kianda',
            workspace: 'Kianda',
            registrant: { name: 'Rita Campos', email: 'rita@example.test' },
            email_verified: true,
            phone: '+244923123456',
            workspace_public_id: 'account_1',
            review: 'unreviewed',
            review_label: 'Possível teste',
            signal: 'Domínio de email de exemplo',
            nif: '5000000099',
            status: 'configured',
            registered_at: '2026-12-28T15:00:00Z',
        },
        {
            public_id: 'company_2',
            name: 'Kianda Sul',
            workspace: 'Kianda Sul',
            registrant: null,
            workspace_public_id: 'account_2',
            review: 'unreviewed',
            review_label: 'Possível teste',
            signal: 'Nome do espaço ou de uma empresa sugere um teste',
            status: 'configured',
        },
    ]);
    assert.match(html, /action="\/support\/empresas"/);
    assert.match(html, /Exportar Excel/);
    assert.match(
        html,
        /href="\/support\/empresas\/excel\?search=Kianda&amp;status=configured&amp;review=possible"/,
    );
    assert.match(html, /href="mailto:rita@example\.test"/);
    assert.match(html, /href="tel:\+244923123456"/);
    assert.match(html, /Copiar telefone de Kianda Comércio/);
    assert.match(html, /Classificar Kianda · Possível teste/);
    assert.match(html, /Domínio de email de exemplo/);
    assert.doesNotMatch(html, /<select\b/);
    assert.match(html, /Registada por/);
    assert.match(html, /Rita Campos/);
    assert.match(html, /rita@example\.test/);
    assert.match(html, /Indisponível/);
    assert.match(html, /Kianda Comércio/);
    assert.match(html, /Loja Kianda/);
    assert.match(html, /5000000099/);
    assert.match(html, /Perfil configurado/);
    assert.match(html, /26 empresas/);
    assert.match(
        html,
        /href="\/support\/empresas\?search=Kianda&amp;status=configured&amp;page=2"/,
    );
    const empty = await page([]);
    assert.match(empty, /Nenhuma empresa corresponde aos filtros/);
    assert.match(empty, /Ver todas as empresas/);
    assert.doesNotMatch(empty, /href="\/support\/empresas\/excel/);
});

test('the private aggregate view renders counts without contacts or a download action', async () => {
    const html = await render(
        'pages/Support/Companies',
        {
            auth: {
                ...shared.auth,
                user: { ...shared.auth.user, is_support_staff: true },
            },
            filters: {},
            statuses: [],
            companies: null,
            counts: {
                accounts: 52,
                registrations: 56,
                possible: 7,
                test: 2,
                invalid: 6,
                generic: 5,
                pending: 1,
                attention: 0,
            },
        },
        '/support/empresas?resumo=1',
        1160,
    );
    assert.match(html, /Mostrar empresas/);
    assert.match(html, /Com NIF de consumidor final/);
    assert.match(html, /Possíveis testes/);
    assert.doesNotMatch(
        html,
        /Exportar Excel|Classificar |Copiar email|\/support\/empresas\/excel/,
    );
});

test('the support workspace explains disclosure before offering any real account action', async () => {
    const auth = {
        ...shared.auth,
        user: { ...shared.auth.user, is_support_staff: true },
    };
    const html = await render(
        'pages/Support/Index',
        {
            auth,
            filters: { search: 'rui' },
            results: [
                {
                    name: 'Rui Faria',
                    workspace: 'Kwanza',
                    id: 55,
                    email: 'rui@example.test',
                    last_impersonated_at: null,
                },
            ],
            sessions: [],
            reasonMinLength: 12,
            maxMinutes: 25,
        },
        '/support',
    );
    assert.match(html, /25 minutos/);
    assert.match(html, /email com o motivo/);
    assert.match(html, /ficam bloqueados/);
    assert.match(html, /rui@example.test/);
    assert.match(html, /Diagnosticar/);
    assert.doesNotMatch(html, /Começar sessão/);
});

test('staff can compare subscription prices, see the discount and distinguish an inactive period', async () => {
    const html = await render(
        'pages/Support/Packages',
        {
            auth: {
                ...shared.auth,
                user: { ...shared.auth.user, is_support_staff: true },
            },
            packages: [
                {
                    public_id: 'pack1',
                    name: 'Plano de teste',
                    code: 'teste',
                    currency_code: 'AOA',
                    is_active: true,
                    trial_days: 14,
                    subscribers_count: 2,
                    is_featured: true,
                    can_delete: false,
                    entitlements: [],
                    features: ['A', 'B', 'C', 'D', 'E'],
                    periods: [
                        {
                            interval: 'monthly',
                            interval_label: 'Mensal',
                            is_active: true,
                            months: 1,
                            amount_minor: 100000,
                        },
                        {
                            interval: 'quarterly',
                            interval_label: 'Trimestral',
                            is_active: true,
                            months: 3,
                            amount_minor: 255000,
                        },
                        {
                            interval: 'annual',
                            interval_label: 'Anual',
                            is_active: false,
                            months: 12,
                            amount_minor: 600000,
                        },
                    ],
                },
            ],
            intervals: [],
            currencies: ['AOA'],
            featureOptions: [],
            trialDays: 14,
        },
        '/support/pacotes',
    );
    assert.match(html, /2 subscritores activos/);
    assert.match(html, /Em destaque/);
    assert.match(html, /−15%/);
    assert.match(html, /inactivo/);
    assert.match(html, /Ver mais 1/);
    assert.doesNotMatch(html, /−50%|Apagar Plano de teste/);
});

test('the company assignment stays visible on staff coupons and the complaints filter shows the queue', async () => {
    const auth = {
        ...shared.auth,
        user: { ...shared.auth.user, is_support_staff: true },
    };
    const html = await render(
        'pages/Support/Coupons',
        {
            auth,
            coupons: [
                {
                    public_id: 'coupon_1',
                    code: 'DEMO90',
                    discount_type: 'assigned_days',
                    free_days: 90,
                    is_active: true,
                    is_expired: false,
                    used_count: 0,
                    max_redemptions: null,
                    expires_on: null,
                    companies: [{ id: 'one' }],
                },
            ],
            discountTypes: [],
            currencies: ['AOA'],
            maxFreeDays: 30,
            maxAssignedDays: 90,
        },
        '/support/cupoes',
    );
    assert.match(html, /Empresas \(1\)/);
    assert.match(html, /90 dias grátis/);
    const queue = await render(
        'pages/Support/Complaints',
        {
            auth,
            complaints: { data: [], links: [], total: 0 },
            filters: { status: 'open' },
            openCount: 0,
            overdueCount: 0,
            statuses: [{ label: 'Resolvida', value: 'resolved' }],
        },
        '/support/reclamacoes',
    );
    assert.match(queue, /Filtrar por estado/);
    assert.match(queue, /Resolvida/);
    const settings = await render(
        'pages/Support/Settings',
        {
            auth,
            settings: { contact: '', support_whatsapp: '+244 927 808 282' },
            networkBases: { Instagram: 'https://www.instagram.com/' },
            paymentCatalogue: [],
            paymentLimit: 8,
            footer: {
                revision: 'initial',
                show_whatsapp: true,
                networks: [],
                payments: [],
            },
            fields: [
                {
                    key: 'contact',
                    label: 'Email',
                    multiline: false,
                    help: 'Ajuda',
                },
            ],
        },
        '/support/definicoes',
    );
    assert.match(settings, /aria-describedby="help-contact"/);
    assert.match(settings, /Mostrar WhatsApp/);
    assert.match(settings, /Adicionar rede/);
    assert.match(settings, /Guardar rodapé/);
});

test('a skipped reminder never selects a different customer and search limits the queue to visible recipients', async () => {
    const debtors = ['Óptica', 'Figueira'].map((name, index) => ({
        customer_public_id: 'p' + index,
        name,
        oldest_days_past_due: 5,
        document_count: 1,
        outstanding_minor: 5000,
        overdue_minor: 5000,
        over_limit: false,
        buckets: { d1_30: 5000 },
        payment_terms_days: 30,
        credit_limit_minor: null,
    }));
    const props = {
        customers: debtors,
        followUps: [],
        totals: [{ key: 'd1_30', label: '1–30', total_minor: 10000 }],
        buckets: [{ key: 'd1_30', label: '1–30' }],
        preselected: [],
        preselectedSkipped: 1,
        currencyCode: 'AOA',
        summary: {
            outstanding_minor: 10000,
            overdue_minor: 10000,
            customer_count: 2,
            over_limit_count: 0,
        },
    };
    const screen = async (extra, check) =>
        render(
            'pages/Debts/Index',
            { ...props, ...extra },
            '/dividas',
            1280,
            check,
        );
    const skipped = await screen({}, ({ selected }) =>
        assert.deepEqual(selected.value, []),
    );
    assert.match(skipped, /cliente escolhido não tem/);
    const longName = 'Cooperativa de Transportes do Porto de Luanda';
    const longRow = await screen({
        customers: [{ ...debtors[0], name: longName }],
    });
    assert.match(
        longRow,
        /<a [^>]*wrap-anywhere[^>]*>Cooperativa de Transportes do Porto de Luanda<\/a>/,
    );
    await screen({ preselectedSkipped: 0 }, ({ selected }) =>
        assert.deepEqual(selected.value, ['p0']),
    );
    const filtered = await screen(
        { preselected: ['p0', 'p1'], preselectedSkipped: 0 },
        (state) => {
            for (const [id, index] of [
                ['p0', 0],
                ['p1', 1],
            ]) {
                state.drafts[id] = {
                    customer_name: debtors[index].name,
                    to: id + '@example.test',
                    whatsapp_to: null,
                    subject: 'Lembrete',
                    body: 'Texto',
                    tone: 'cordial',
                    documents: [{}],
                    total_minor: 5000,
                    currency_code: 'AOA',
                    last_sent_at: null,
                };
            }

            assert.equal(state.toSend.value.length, 2);
            state.search.value = 'optica';
            assert.deepEqual(
                state.toSend.value.map((entry) => entry.id),
                ['p0'],
            );
            state.toggleVisible();
            assert.equal(state.toSend.value.length, 0);
            state.search.value = '';
            assert.deepEqual(
                state.toSend.value.map((entry) => entry.id),
                ['p1'],
            );
        },
    );
    assert.match(filtered, /p1@example.test/);
    assert.doesNotMatch(filtered, /p0@example.test/);
});

test('batch classification fills only unclassified expenses and uses the earliest approved Luanda deadline', async () => {
    const rows = [1, 2, 3].map((n) => ({
        supplier: '5000000018',
        supplierName: 'Loja',
        number: 'FT LOJA/' + n,
        date: '2026-09-10',
        currency: 'AOA',
        type: 'FT',
        gross: 1000,
        expense: {
            state: 'ready',
            newSupplier: true,
            token: 'never-render-this',
            expiresAt: Date.parse('2026-09-11T22:15:00Z') / 1000 + n * 60,
        },
    }));
    const html = await render(
        'components/ExpenseReview',
        {
            rows,
            categories: [{ value: 'uncategorised', label: 'Por classificar' }],
        },
        '/agt/inbox',
        375,
        (state) => {
            assert.equal(state.newSuppliers.value, 1);
            assert.equal(state.groups.value.length, 1);
            assert.deepEqual(
                state.groups.value[0].entries.map(({ i }) => i),
                [0, 1, 2],
            );
            assert.equal(state.expiresAt.value, '23:16');
            assert.equal(state.canFillCategories.value, false);
            state.chosen.value = ['bank', 'other', 'uncategorised'];
            assert.equal(state.canFillCategories.value, true);
            state.fillCategories();
            assert.deepEqual(state.chosen.value, ['bank', 'other', 'bank']);
        },
    );
    // These are direct component props in this SSR harness. The actual inbox receives them after device approval.
    assert.doesNotMatch(
        html.slice(html.indexOf('</script>') + 9),
        /never-render-this/,
    );
});

test('company search opens the supplier register or the exact expense only for eligible roles', async () => {
    for (const role of ['owner', 'viewer', 'accountant']) {
        await render(
            'components/GlobalSearch',
            {
                auth: {
                    ...shared.auth,
                    workspaces: [{ ...shared.auth.workspaces[0], role }],
                },
            },
            '/dashboard',
            1440,
            (state) => {
                state.query.value = 'teste';
                state.expenses.value = [
                    {
                        id: 'one',
                        number: 'FT TESTE/1',
                        date: '2026-12-05',
                        supplier: 'Teste',
                        gross: 1000,
                        currency: 'AOA',
                    },
                ];
                state.suppliers.value = [
                    { id: 'two', name: 'Teste', nif: '5000000001' },
                ];
                const hits = state.resultGroups.value.flatMap((g) => g.results);
                const expense = hits.find((item) => item.key === 'expense:one');
                const supplier = hits.find(
                    (item) => item.key === 'supplier:two',
                );

                if (role === 'viewer') {
                    assert.equal(expense, undefined);
                    assert.equal(supplier, undefined);
                } else {
                    assert.equal(expense.href, '/despesas?expense=one');
                    assert.equal(supplier.href, '/despesas?supplier=two');
                }

                state.resetResults();
                assert.equal(
                    state.suppliers.value.length + state.expenses.value.length,
                    0,
                );
            },
        );
    }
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

test('the package editor can change a monthly limit or leave it unlimited', async () => {
    const row = {
        public_id: 'basic',
        code: 'essencial',
        name: 'Essencial',
        features: [],
        entitlements: ['invoicing'],
        monthly_document_limit: 100,
        currency_code: 'AOA',
        is_active: true,
        is_featured: false,
        sort_order: 1,
        subscribers_count: 0,
        periods: [
            {
                interval: 'monthly',
                amount_minor: 450000,
                interval_label: 'Mensal',
                is_active: true,
            },
        ],
    };
    let editor;
    const html = await render(
        'pages/Support/Packages',
        {
            packages: [row],
            intervals: [{ value: 'monthly', label: 'Mensal', months: 1 }],
            currencies: ['AOA'],
            featureOptions: [{ value: 'invoicing', label: 'Facturação' }],
            trialDays: 14,
        },
        '/support/pacotes',
        390,
        (state) => {
            editor = state;
        },
    );
    assert.match(html, /100 documentos fiscais por mês/);
    editor.openEdit(row);
    assert.equal(editor.form.monthly_document_limit, '100');
    editor.form.monthly_document_limit = '0';
    assert.equal(editor.validate(), false);
    assert.match(editor.form.errors.monthly_document_limit, /número inteiro/);
    editor.form.monthly_document_limit = '';
    assert.equal(editor.validate(), true);
    editor.form.monthly_document_limit = '200';
    assert.equal(editor.validate(), true);
});

const packTrend = {
    granularity: 'day',
    points: [
        {
            from: '2026-12-01T00:00:00+01:00',
            to: '2026-12-01T23:59:59+01:00',
            sales_count: 2,
            revenue_minor: 300000,
        },
        {
            from: '2026-12-02T00:00:00+01:00',
            to: '2026-12-02T23:59:59+01:00',
            sales_count: 0,
            revenue_minor: 0,
        },
        {
            from: '2026-12-03T00:00:00+01:00',
            to: '2026-12-03T23:59:59+01:00',
            sales_count: 1,
            revenue_minor: 190055,
        },
    ],
};

const subscriptionTrend = {
    granularity: 'day',
    points: packTrend.points.map(({ from, to }, index) => ({
        from,
        to,
        new_revenue_minor: index === 0 ? 249945 : 0,
        renewal_revenue_minor: index === 2 ? 750000 : 0,
    })),
};

test('the subscription chart switches plans, keeps both amounts, quiet days and an empty selection', async () => {
    let chart;
    const newOnly = {
        ...subscriptionTrend,
        points: subscriptionTrend.points.map((point) => ({
            ...point,
            renewal_revenue_minor: 0,
        })),
    };
    const html = await render(
        'components/billing/SubscriptionRevenueChart',
        {
            trend: subscriptionTrend,
            plans: [
                { public_id: 'basic', name: 'Essencial', trend: newOnly },
                { public_id: 'inactive', name: 'Avançado', trend: null },
            ],
        },
        '/support/receitas',
        390,
        (state) => {
            chart = state;
        },
    );
    assert.match(html, /Todos os planos/);
    assert.match(html, /Por dia · 01\/12\/2026 – 03\/12\/2026/);
    assert.match(html, /Novas subscrições · 2\s499,45 Kz/);
    assert.match(html, /Renovações · 7\s500 Kz/);
    assert.match(html, /Ver tabela/);
    assert.deepEqual(chart.rows.value[1], ['02/12/2026', '0 Kz', '0 Kz']);
    chart.planId.value = 'basic';
    assert.equal(chart.rows.value[2][2], '0 Kz');
    assert.equal(chart.points.value[0].value, 249945);
    chart.planId.value = 'inactive';
    assert.deepEqual(chart.rows.value, []);
    chart.planId.value = 'all';
    assert.equal(chart.points.value[2].comparison, 750000);
});

test('the pack chart pairs counts and exact Kz amounts, keeps empty days and offers a table', async () => {
    let chart;
    const html = await render(
        'components/billing/SalesChart',
        { trend: packTrend },
        '/support/documentos-extra',
        390,
        (state) => {
            chart = state;
        },
    );
    assert.match(html, /Vendas e receita bruta/);
    assert.match(html, /Por dia · 01\/12\/2026 – 03\/12\/2026/);
    assert.match(html, /Ver tabela/);
    assert.match(html, /3 vendas/);
    assert.match(html, /4[\s\u00a0\u202f]900,55 Kz/);
    assert.match(html, /role="slider"/);
    assert.match(html, /aria-valuemax="3"/);
    assert.match(
        html,
        /aria-valuetext="03\/12\/2026, 1 venda, 1[\s\u00a0\u202f]900,55 Kz"/,
    );
    assert.doesNotMatch(html, /NaN|Infinity/);
    assert.equal(chart.plot.value.length, 3);

    for (const { x, y } of chart.plot.value) {
        assert.ok(chart.line.value.includes(x.toFixed(2) + ',' + y.toFixed(2)));
    }

    assert.equal(chart.plot.value[1].bar, 0);
    assert.equal(chart.plot.value[0].bar, 2 * chart.plot.value[2].bar);
    assert.equal(chart.rows.value[1].join(' '), '02/12/2026 0 0 Kz');
    const step = (key) => chart.step({ key, preventDefault() {} });
    step('Home');
    assert.equal(chart.current.value[0], '01/12/2026');
    step('ArrowRight');
    assert.equal(chart.current.value[2], '0 Kz');
    step('End');
    assert.equal(chart.current.value[1], '1');
    assert.match(chart.current.value[2], /900,55 Kz/);
    step('Escape');
    assert.equal(chart.current.value, null);
    const empty = await render('components/billing/SalesChart', {
        trend: null,
    });
    assert.match(empty, /Sem vendas no período seleccionado/);
    assert.doesNotMatch(empty, /role="slider"|Ver tabela/);
});

test('the pack chart names Luanda hours and grouped years without relying on the browser time zone', async () => {
    const chart = (granularity, from, to) =>
        render('components/billing/SalesChart', {
            trend: {
                granularity,
                points: [{ ...packTrend.points[0], from, to }],
            },
        });
    const hourly = await chart(
        'hour',
        '2026-12-01T00:00:00+01:00',
        '2026-12-01T00:59:59+01:00',
    );
    assert.match(hourly, /Por hora · 01\/12\/2026/);
    assert.match(hourly, /00:00 – 00:59, 2 vendas/);
    const years = await chart(
        'year',
        '2023-01-01T00:00:00+01:00',
        '2025-12-31T23:59:59+01:00',
    );
    assert.match(years, /A cada 3 anos · 01\/01\/2023 – 31\/12\/2025/);
});

const recentPeriod = { from: '2026-11-16', to: '2026-12-15' };
const changeFigures = {
    sales_count: 3,
    previous_sales_count: 2,
    revenue_minor: 490055,
    previous_revenue_minor: 600000,
    sales_change_percent: 50,
    revenue_change_percent: -18.32416666666667,
};
const packComparison = {
    from: '2026-11-23',
    to: '2026-11-30',
    total: changeFigures,
    packs: { pack1: changeFigures },
};

test('staff can distinguish increases, declines, unchanged sales and first sales without a misleading percentage', async () => {
    const renderChange = (percent) =>
        render('components/billing/SalesChange', { percent });
    assert.match(await renderChange(50), /\+50%/);
    assert.match(await renderChange(-18.324), /−18,32%/);
    assert.match(await renderChange(-100), /−100%/);
    assert.match(await renderChange(0), /0%/);
    assert.match(await renderChange(0.001), /↑ &lt;0,01%/);
    const first = await renderChange(null);
    assert.match(first, /Novo/);
    assert.match(first, /Sem vendas no período anterior/);
    assert.doesNotMatch(first, /NaN|Infinity|100%/);
    const newActivity = await render('components/billing/SalesChange', {
        percent: null,
        noPreviousSalesLabel: 'Antes 0 Kz',
    });
    assert.match(newActivity, /Antes 0 Kz/);
    assert.doesNotMatch(newActivity, /Novo/);
});

test('the revenue panel shows the combined trend, source shares and changes, and opens the pack report for the same dates', async () => {
    const subscriptions = {
        sales_count: 1,
        revenue_minor: 367541,
        previous_sales_count: 1,
        previous_revenue_minor: 300000,
        sales_change_percent: 0,
        revenue_change_percent: 22.513666,
    };
    const document_packs = {
        sales_count: 2,
        revenue_minor: 122514,
        previous_sales_count: 1,
        previous_revenue_minor: 300000,
        sales_change_percent: 100,
        revenue_change_percent: -59.162,
    };
    const sources = { subscriptions, document_packs, establishments: { sales_count: 0, revenue_minor: 0,
        previous_sales_count: 0, previous_revenue_minor: 0, sales_change_percent: 0, revenue_change_percent: 0 } };
    const subscriptionBreakdown = {
        new: { sales_count: 0, revenue_minor: 0 },
        renewals: { sales_count: 1, revenue_minor: 367541 },
        comparison: {
            new: {
                previous_revenue_minor: 300000,
                revenue_change_percent: -100,
            },
            renewals: {
                previous_revenue_minor: 0,
                revenue_change_percent: null,
            },
        },
    };
    const html = await render(
        'pages/Support/Revenue',
        {
            sources,
            subscriptionBreakdown,
            subscriptionTrend,
            plans: [
                {
                    public_id: 'p1',
                    name: 'Essencial',
                    periods: [],
                    ...subscriptions,
                    breakdown: subscriptionBreakdown,
                    trend: subscriptionTrend,
                    companies_count: 1,
                    comparison: subscriptions,
                },
            ],
            total: changeFigures,
            filters: { from: '2026-12-01', to: '2026-12-03' },
            recentPeriod,
            comparison: {
                from: '2026-11-28',
                to: '2026-11-30',
                total: changeFigures,
                sources,
            },
            trend: packTrend,
        },
        '/support/receitas',
        390,
    );
    assert.match(html, /Receita da Facturac/);
    assert.match(html, /Receita por plano de subscrição/);
    assert.match(html, /Receita de novas subscrições e renovações/);
    assert.match(html, /Plano do gráfico de subscrições/);
    assert.match(html, /primeira subscrição paga/);
    assert.match(html, /Novas subscrições.*?0 Kz.*?0\s?%/s);
    assert.match(html, /Renovações.*?3\s675,41 Kz.*?100\s?%/s);
    assert.match(html, /Período anterior · 28\/11\/2026 – 30\/11\/2026/);
    assert.match(html, /Novas subscrições.*?Antes 3\s000 Kz.*?−100%/s);
    assert.match(
        html,
        /Renovações.*?Antes 0 Kz.*?Sem receita no período anterior/s,
    );
    assert.match(html, /Ver empresas de Essencial · 1 empresa/);
    assert.match(
        html,
        /href="\/support\/receitas\/planos\/p1\?from=2026-12-01&amp;to=2026-12-03"/,
    );
    assert.match(html, /Subscrições/);
    assert.match(html, /Documentos extra/);
    assert.match(html, /75\s?% da receita/);
    assert.match(html, /25\s?% da receita/);
    assert.match(html.replace(/<[^>]+>/g, ''), /4[\s\u00a0\u202f]900,55 Kz/);
    assert.match(html, /aria-controls="sales-period"/);
    assert.match(html, /1–3 dez 2026/);
    assert.match(html, /28\/11\/2026.*30\/11\/2026/);
    assert.match(html, /−18,32%/);
    assert.match(html, /\+22,51%/);
    assert.match(html, /−59,16%/);
    assert.match(html, /Vendas e receita bruta/);
    assert.match(
        html,
        /href="\/support\/documentos-extra\?from=2026-12-01&amp;to=2026-12-03"/,
    );
    assert.match(html, /href="\/support\/receitas"/);
    assert.match(html, /Exportar Excel/);
    assert.match(
        html,
        /href="\/support\/receitas\/excel\?from=2026-12-01&amp;to=2026-12-03"/,
    );
    assert.doesNotMatch(html, /documentos-extra\/vendas\/excel/);
    const none = { sales_count: 0, revenue_minor: 0 };
    const empty = await render('pages/Support/Revenue', {
        plans: [],
        subscriptionTrend: null,
        subscriptionBreakdown: { new: none, renewals: none, comparison: null },
        sources: { subscriptions: none, document_packs: none, establishments: none },
        total: none,
        filters: { from: null, to: null },
        recentPeriod,
        comparison: null,
        trend: null,
    });
    assert.match(empty, /Sem vendas no período seleccionado/);
    assert.match(empty, /Ainda não há planos de subscrição/);
    assert.match(empty, /Sem subscrições pagas nesta selecção/);
    assert.match(
        empty,
        /href="\/support\/receitas\?from=2026-11-16&amp;to=2026-12-15"/,
    );
    assert.match(empty, /href="\/support\/receitas\/excel"/);
    assert.doesNotMatch(
        empty,
        /NaN|Infinity|Comparação com o período anterior|Período anterior ·|Antes 0 Kz/,
    );
});

test('subscription shares exclude packs and display the amounts paid by new and returning companies', async () => {
    const breakdown = {
        new: { sales_count: 1, revenue_minor: 249945 },
        renewals: { sales_count: 4, revenue_minor: 1400055 },
        comparison: {
            new: {
                previous_revenue_minor: 300000,
                revenue_change_percent: -16.685,
            },
            renewals: {
                previous_revenue_minor: 300000,
                revenue_change_percent: 366.685,
            },
        },
    };
    const html = await render('components/billing/SubscriptionBreakdownPanel', {
        breakdown,
    });
    assert.match(
        html,
        /Novas subscrições.*?2\s499,45 Kz.*?15,15\s?%.*?1 compra/s,
    );
    assert.match(html, /Renovações.*?14\s000,55 Kz.*?84,85\s?%.*?4 compras/s);
    assert.match(
        html,
        /15,15\s?% da receita de subscrições.*?Antes 3\s000 Kz.*?−16,685%/s,
    );
    assert.match(
        html,
        /84,85\s?% da receita de subscrições.*?Antes 3\s000 Kz.*?\+366,685%/s,
    );
    const history = await render(
        'components/billing/SubscriptionBreakdownPanel',
        {
            breakdown: { ...breakdown, comparison: null },
        },
    );
    assert.doesNotMatch(history, /Antes |−16,685%|\+366,685%/);
});

test('a zero revenue baseline shows the amount without inventing a growth rate', async () => {
    const change = await render('components/billing/RevenueChange', {
        comparison: { previous_revenue_minor: 0, revenue_change_percent: null },
    });
    assert.match(change, /Antes 0 Kz/);
    assert.doesNotMatch(change, /%|Novo|Infinity|NaN/);
    const unchanged = await render('components/billing/RevenueChange', {
        comparison: { previous_revenue_minor: 0, revenue_change_percent: 0 },
    });
    assert.match(unchanged, /Antes 0 Kz.*?0%/s);
});

test('staff can narrow plan buyers by payment interval and retain dates when paging, exporting or returning', async () => {
    const monthly = {
        public_id: 'monthly',
        label: 'Mensal',
        sales_count: 22,
        trend: subscriptionTrend,
        revenue_minor: 7250000,
        companies_count: 21,
        breakdown: {
            new: { sales_count: 20, revenue_minor: 6500000 },
            renewals: { sales_count: 2, revenue_minor: 750000 },
            comparison: {
                new: {
                    previous_revenue_minor: 4800000,
                    revenue_change_percent: 35.41666,
                },
                renewals: {
                    previous_revenue_minor: 1000000,
                    revenue_change_percent: -25,
                },
            },
        },
        comparison: {
            ...changeFigures,
            sales_count: 22,
            revenue_minor: 7250000,
            previous_sales_count: 20,
            previous_revenue_minor: 5800000,
            sales_change_percent: 10,
            revenue_change_percent: 25,
        },
    };
    const annual = {
        public_id: 'annual',
        label: 'Anual',
        sales_count: 0,
        trend: null,
        revenue_minor: 0,
        companies_count: 0,
        breakdown: {
            new: { sales_count: 0, revenue_minor: 0 },
            renewals: { sales_count: 0, revenue_minor: 0 },
            comparison: null,
        },
        comparison: null,
    };
    const plan = {
        ...monthly,
        name: 'Negócio',
        public_id: 'p1',
        periods: [monthly, annual],
    };
    const props = {
        plan,
        filters: { from: '2026-12-01', to: '2026-12-15' },
        recentPeriod,
        previousPeriod: { from: '2026-11-16', to: '2026-11-30' },
        period: 'monthly',
        companies: {
            current_page: 1,
            last_page: 2,
            data: [
                {
                    public_id: 'company1',
                    name: 'Comércio do Sul',
                    last_paid_at: '2026-12-14T23:15:00Z',
                    sales_count: 2,
                    revenue_minor: 345055,
                },
            ],
        },
    };
    const html = await render(
        'pages/Support/SubscriptionPlanSales',
        props,
        '/support/receitas/planos/p1/monthly',
        390,
    );
    assert.match(html, /Negócio/);
    assert.match(html, /Negócio · Mensal · Por dia/);
    assert.doesNotMatch(html, /Plano do gráfico de subscrições/);
    assert.match(html, /Novas subscrições.*?65\s000 Kz.*?20 compras/s);
    assert.match(html, /Renovações.*?7\s500 Kz.*?2 compras/s);
    assert.match(html, /65\s000 Kz.*?Antes 48\s000 Kz.*?\+35,417%/s);
    assert.match(html, /7\s500 Kz.*?Antes 10\s000 Kz.*?−25%/s);
    assert.match(html, /Empresas compradoras/);
    assert.match(html, /Procurar uma empresa compradora/);
    assert.match(html, /· Mensal/);
    assert.match(html, /16\/11\/2026.*30\/11\/2026/);
    assert.match(html, /\+25%/);
    assert.match(html, /Ver empresas de Anual · 0 empresas/);
    assert.match(html, /Comércio do Sul/);
    assert.match(html, /id="empresas" tabindex="-1"/);
    assert.match(html, /15\/12\/2026/);
    assert.match(html, /2 compras/);
    assert.match(html, /3[\s\u00a0\u202f]450,55 Kz/);
    assert.match(html, /Exportar relatório completo/);
    assert.doesNotMatch(html, /NaN|undefined|>Documentos</);

    for (const suffix of ['', '/excel', '/planos/p1', '/planos/p1/annual']) {
        assert.ok(
            html.includes(
                'href="/support/receitas' +
                    suffix +
                    '?from=2026-12-01&amp;to=2026-12-15"',
            ),
        );
    }

    assert.match(
        html,
        /href="\/support\/receitas\/planos\/p1\/monthly\?from=2026-12-01&amp;to=2026-12-15&amp;page=2#empresas"/,
    );
    const empty = await render('pages/Support/SubscriptionPlanSales', {
        ...props,
        period: 'annual',
        companies: { current_page: 1, last_page: 1, data: [] },
    });
    assert.match(empty, /Sem compras nesta selecção/);
    assert.match(empty, /Sem subscrições pagas nesta selecção/);
    assert.doesNotMatch(empty, /Comércio do Sul/);
});

test('staff can start a new offer or edit the document count, kwanza price and status', async () => {
    const pack = {
        public_id: 'pack1',
        quantity: 75,
        amount_minor: 195055,
        revision: 3,
        is_active: false,
        can_delete: false,
        sales_count: 3,
        companies_count: 2,
        documents_count: 175,
        revenue_minor: 490055,
    };
    let editor;
    const html = await render(
        'pages/Support/DocumentPacks',
        {
            packs: [pack],
            filters: { from: null, to: null },
            trend: packTrend,
            recentPeriod,
            comparison: null,
        },
        '/support/documentos-extra',
        390,
        (state) => {
            editor = state;
        },
    );
    assert.match(html, /Novo pacote/);
    assert.match(html, /Comparar os últimos 30 dias/);
    assert.match(
        html,
        /href="\/support\/documentos-extra\?from=2026-11-16&amp;to=2026-12-15"/,
    );
    assert.doesNotMatch(html, /Comparação com o período anterior/);
    assert.match(html, /Vendas e receita bruta/);
    assert.match(html, /1[\s\u00a0\u202f]950,55 Kz/);
    assert.match(html, /Inactivo/);
    assert.match(html, /3 vendas/);
    assert.match(html, /2 empresas/);
    assert.match(html, /4[\s\u00a0\u202f]900,55 Kz/);
    assert.match(html, /href="\/support\/documentos-extra\/pack1\/vendas"/);
    assert.match(html, /href="\/support\/documentos-extra\/vendas\/excel"/);
    assert.doesNotMatch(html, /Apagar pacote de/);
    editor.openEditor(pack);
    assert.equal(editor.form.quantity, '75');
    assert.equal(editor.form.amount, '1950,55');
    assert.equal(editor.form.is_active, false);
    assert.equal(editor.form.revision, 3);
    assert.equal(editor.unitPrice.value, '≈ 26,01 Kz');
    editor.quantity.value = 50;
    editor.form.amount = '1 500,00';
    assert.equal(editor.unitPrice.value, '30 Kz');
    editor.form.amount = '12,007';
    assert.equal(editor.unitPrice.value, null);
    editor.quantity.value = '9999999999';
    assert.equal(editor.validOffer.value, false);
    editor.openEditor(null);
    assert.equal(editor.form.amount, '');
    assert.equal(editor.form.revision, null);
    assert.equal(editor.form.is_active, true);
    const empty = await render('pages/Support/DocumentPacks', {
        packs: [],
        trend: null,
        recentPeriod,
        comparison: null,
        filters: { from: null, to: null },
    });
    assert.match(empty, /Ainda não há pacotes/);
    const filtered = await render('pages/Support/DocumentPacks', {
        packs: [pack],
        trend: packTrend,
        recentPeriod,
        comparison: packComparison,
        filters: { from: '2026-12-01', to: '2026-12-08' },
    });
    assert.match(filtered, /value="01\/12\/2026"/);
    assert.match(filtered, /Comparação com o período anterior/);
    assert.match(filtered, /23\/11\/2026.*30\/11\/2026/);
    assert.match(filtered, /Antes 2/);
    assert.match(filtered, /Antes 6[\s\u00a0\u202f]000 Kz/);
    assert.equal(filtered.match(/\+50%/g).length, 3);
    assert.equal(filtered.match(/−18,32%/g).length, 3);
    assert.match(filtered, /value="08\/12\/2026"/);
    assert.match(
        filtered,
        /href="\/support\/documentos-extra\/pack1\/vendas\?from=2026-12-01&amp;to=2026-12-08"/,
    );
    assert.match(
        filtered,
        /href="\/support\/documentos-extra\/vendas\/excel\?from=2026-12-01&amp;to=2026-12-08"/,
    );
    assert.match(filtered, /Exportar Excel/);
    assert.match(filtered, /Limpar/);
});

test('staff see historic quantities, payments and Luanda purchase dates by buyer, with pagination and an empty state', async () => {
    const pack = {
        public_id: 'pack1',
        quantity: 75,
        amount_minor: 195055,
        revision: 3,
        is_active: false,
        sales_count: 23,
        companies_count: 21,
        documents_count: 1200,
        revenue_minor: 3500055,
    };
    const company = {
        public_id: 'company1',
        name: 'Comércio do Sul',
        last_paid_at: '2026-12-14T23:15:00Z',
        sales_count: 2,
        documents_count: 125,
        revenue_minor: 345055,
    };
    const report = (
        pack,
        companies,
        width,
        filters = { from: null, to: null },
    ) =>
        render(
            'pages/Support/DocumentPackSales',
            {
                pack,
                companies,
                filters,
                recentPeriod,
                comparison: filters.from ? packComparison : null,
                trend: pack.sales_count ? packTrend : null,
            },
            '/support/documentos-extra/pack1/vendas',
            width,
        );
    const html = await report(
        pack,
        { current_page: 1, last_page: 2, data: [company] },
        390,
    );
    assert.match(html, /Vendas do pacote/);
    assert.match(
        html,
        /href="\/support\/documentos-extra\/pack1\/vendas\?from=2026-11-16&amp;to=2026-12-15"/,
    );
    assert.match(html, /Vendas e receita bruta/);
    assert.match(html, /Receita bruta/);
    assert.match(html, /35[\s\u00a0\u202f]000,55/);
    assert.match(html, /Comércio do Sul/);
    assert.match(html, /id="empresas" tabindex="-1"/);
    assert.match(html, /15\/12\/2026/);
    assert.match(html, /2 compras/);
    assert.match(html, /125 documentos/);
    assert.match(html, /3[\s\u00a0\u202f]450,55 Kz/);
    assert.match(
        html,
        /href="\/support\/documentos-extra\/pack1\/vendas\?page=2#empresas"/,
    );
    assert.doesNotMatch(html, />Anterior</);
    const last = await report(
        pack,
        { current_page: 2, last_page: 2, data: [company] },
        1440,
    );
    assert.match(
        last,
        /href="\/support\/documentos-extra\/pack1\/vendas\?page=1#empresas"/,
    );
    assert.doesNotMatch(last, />Seguinte</);
    const filtered = await report(
        pack,
        { current_page: 2, last_page: 3, data: [company] },
        390,
        { from: '2026-12-01', to: '2026-12-15' },
    );
    assert.match(filtered, /Comparação com o período anterior/);
    assert.match(filtered, /−18,32%/);
    assert.match(
        filtered,
        /href="\/support\/documentos-extra\?from=2026-12-01&amp;to=2026-12-15"/,
    );
    assert.match(
        filtered,
        /href="\/support\/documentos-extra\/vendas\/excel\/pack1\?from=2026-12-01&amp;to=2026-12-15"/,
    );
    assert.match(
        filtered,
        /href="\/support\/documentos-extra\/pack1\/vendas\?from=2026-12-01&amp;to=2026-12-15&amp;page=3#empresas"/,
    );
    assert.match(
        filtered,
        /href="\/support\/documentos-extra\/pack1\/vendas\?from=2026-12-01&amp;to=2026-12-15&amp;page=1#empresas"/,
    );
    const periodWithoutSales = await report(
        {
            ...pack,
            sales_count: 0,
            companies_count: 0,
            documents_count: 0,
            revenue_minor: 0,
        },
        { current_page: 1, last_page: 1, data: [] },
        320,
        { from: null, to: '2026-11-30' },
    );
    assert.match(periodWithoutSales, /Sem vendas neste período/);
    assert.match(
        periodWithoutSales,
        /href="\/support\/documentos-extra\/vendas\/excel\/pack1\?to=2026-11-30"/,
    );
    const empty = await report(
        {
            ...pack,
            sales_count: 0,
            companies_count: 0,
            documents_count: 0,
            revenue_minor: 0,
        },
        { current_page: 1, last_page: 1, data: [] },
        390,
    );
    assert.match(empty, /Este pacote ainda não tem vendas/);
    assert.match(empty, /href="\/support\/documentos-extra"/);
    assert.doesNotMatch(empty, /Empresas compradoras/);
});

test('the buyer sees a reviewed offer and a changed pack cannot be submitted at the old price', async () => {
    let state;
    const packs = [
        { public_id: 'pack1', revision: 1, quantity: 50, amount_minor: 150000 },
        {
            public_id: 'pack2',
            revision: 6,
            quantity: 100,
            amount_minor: 270000,
        },
    ];
    const html = await render(
        'components/billing/DocumentPackCheckout',
        {
            packs,
            canManage: true,
            gatewayAvailable: true,
            auth: {
                ...shared.auth,
                user: { ...shared.auth.user, two_factor_enabled: true },
            },
        },
        '/settings/billing',
        360,
        (data) => {
            state = data;
        },
    );
    assert.match(html, /30 Kz por documento/);
    assert.match(html, /27 Kz por documento/);
    assert.match(html, /class="peer sr-only"/);
    assert.equal(state.changed.value, false);
    state.selectOffer(packs[1]);
    assert.equal(state.form.pack_revision, 6);
    state.form.pack_revision = 5;
    assert.equal(state.changed.value, true);
    state.checkout();
    assert.equal(state.form.processing, false);
    state.selectOffer(packs[1]);
    assert.equal(state.changed.value, false);
    state.form.customer_phone = '123';
    state.checkout();
    assert.match(state.form.errors.customer_phone, /9 algarismos/);
    assert.equal(state.form.processing, false);
    const submissions = [];
    state.form.post = (url, options) => submissions.push({ url, options });
    state.form.customer_phone = '900 000 000';
    state.checkout();
    assert.equal(submissions[0].url, '/settings/billing/documents');
    submissions[0].options.onHttpException({
        status: 423,
        data: { code: 'confirm_password' },
    });
    state.selectOffer(packs[0]);
    state.checkout();
    state.finish(true);
    assert.equal(submissions.length, 1);
    assert.equal(state.form.customer_phone, '900000000');
    assert.equal(state.form.pack_public_id, 'pack2');
    assert.equal(state.form.pack_revision, 6);
});

test('billing shows the purchased allowance separately from the price of a renewal', async () => {
    const plan = {
        public_id: 'annual',
        name: 'Essencial',
        amount_minor: 4500000,
        currency_code: 'AOA',
        interval: 'annual',
        interval_label: 'Anual',
        monthly_document_limit: 100,
        features: [],
    };
    const props = {
        plans: [plan],
        packages: [],
        subscription: {
            public_id: 'sub',
            status: 'active',
            status_label: 'Activo',
            period_started_at: '2026-01-01T00:00:00+01:00',
            period_ends_at: '2027-01-01T00:00:00+01:00',
            plan,
        },
        charges: [],
        activePayment: null,
        canManage: true,
        gateway: {
            available: true,
            environment: 'production',
            maximum_amount_minor: 3000000000,
        },
        auth: {
            ...shared.auth,
            user: { ...shared.auth.user, two_factor_enabled: true },
        },
        documentPacks: [
            {
                public_id: 'original',
                revision: 1,
                quantity: 50,
                amount_minor: 150000,
            },
        ],
    };
    const billing = (limit, remaining, extras = 0, overrides = {}) =>
        render('pages/Billing/Show', {
            ...props,
            ...overrides,
            subscriptionAccess: {
                status: 'active',
                features: { invoicing: true },
                document_usage: {
                    used: 49,
                    limit,
                    remaining,
                    extra_documents: extras,
                    near_limit: remaining === 1,
                    resets_at: '2026-12-01T00:00:00+01:00',
                },
            },
        });
    const html = await billing(50, 1);
    assert.match(html, /1 disponível/);
    assert.equal(html.match(/Perto do limite mensal/g)?.length, 1);
    assert.match(html, /O limite renova-se em/);
    assert.match(html, /100 documentos fiscais por mês/);
    assert.doesNotMatch(html, /Pagar na WiPay/);
    const full = await billing(49, 0);
    assert.match(full, /Limite atingido/);
    assert.match(full, /50 documentos extra por/);
    assert.match(full, /1[\s\u00a0\u202f]500 Kz/);
    assert.match(full, /fim do mês em que a WiPay confirmar/);
    assert.match(full, /id="pack-phone"/);
    assert.match(full, /Pagar na WiPay/);
    const multiple = await billing(49, 0, 0, {
        documentPacks: [
            ...props.documentPacks,
            {
                public_id: 'large',
                revision: 2,
                quantity: 100,
                amount_minor: 245075,
            },
        ],
    });
    assert.match(multiple, /100 documentos/);
    assert.match(multiple, /2[\s\u00a0\u202f]450,75 Kz/);
    assert.equal(multiple.match(/name="document-pack"/g)?.length, 2);
    assert.match(multiple, /Pagar 1[\s\u00a0\u202f]500 Kz/);
    const withdrawn = await billing(49, 0, 0, { documentPacks: [] });
    assert.doesNotMatch(withdrawn, /id="pack-phone"|Comprar documentos extra/);
    const added = await billing(99, 50, 50);
    assert.match(added, /Inclui 50 documentos extra/);
    assert.match(added, /50 disponíveis/);
    assert.doesNotMatch(added, /id="pack-phone"/);
    const staff = await billing(49, 0, 0, { canManage: false });
    assert.match(staff, /Peça ao proprietário/);
    assert.doesNotMatch(staff, /id="pack-phone"/);
    const pending = await billing(49, 0, 0, {
        activePayment: {
            public_id: 'pack',
            amount_minor: 150000,
            currency_code: 'AOA',
            status: 'pending',
            status_label: 'Pendente',
            can_resume: true,
            extra_documents: 50,
        },
    });
    assert.match(pending, /50 documentos extra/);
    assert.match(pending, /Continuar na WiPay/);
    assert.match(pending, /Verificar estado/);
    assert.match(pending, /Já confirmou no banco ou houve débito/);
    assert.match(pending, /Não volte a pagar/);
    assert.match(
        pending,
        /<details[^>]*class="resume-payment"[^>]*>[\s\S]*Ainda não pagou/,
    );
    assert.doesNotMatch(
        pending,
        /<details[^>]*class="resume-payment"[^>]*open/,
    );
    assert.doesNotMatch(pending, /id="pack-phone"/);
    const legacy = await billing(null, null);
    assert.match(legacy, /Emissão ilimitada/);
    assert.doesNotMatch(legacy, /O limite renova-se em|id="pack-phone"/);
});

function invoiceEditorWithAllowance(remaining, nearLimit) {
    const series = {
        establishment_public_id: 'head-office',
        document_type: 'FT',
        series_year: 2026,
        next_number: 1,
        remaining_numbers: 200,
    };

    return invoiceEditor({
        permissions: { issue: true },
        guardrails: { issuing_verified: true },
        subscriptionAccess: {
            status: 'active',
            features: { invoicing: true },
            document_usage: {
                used: 100 - remaining,
                limit: 100,
                remaining,
                near_limit: nearLimit,
                resets_at: '2026-12-01T00:00:00+01:00',
            },
        },
        eligibleSeries: [
            {
                ...series,
                public_id: 'main',
                series_code: 'FT26',
                environment: 'production',
            },
            {
                ...series,
                public_id: 'test',
                series_code: 'FT26T',
                environment: 'homologation',
            },
        ],
    });
}

test('the editor warns before the cap and still allows production issuance', async () => {
    const editor = await invoiceEditorWithAllowance(1, true);
    assert.match(editor.html, /Perto do limite mensal/);
    assert.match(editor.html, /Resta 1 documento fiscal/);
    assert.equal(editor.canStartIssue.value, true);
});

test('a full production allowance leaves drafts and test issuance available without switching series', async () => {
    const editor = await invoiceEditorWithAllowance(0, false);
    assert.equal(editor.issueForm.series_public_id, 'main');
    assert.equal(editor.canStartIssue.value, false);
    assert.match(editor.html, /Pode guardar este documento como rascunho/);
    editor.issueForm.series_public_id = 'test';
    assert.equal(editor.canStartIssue.value, true);
});

const firstInvoiceSteps = (next = 'draft') => {
    const order = ['company', 'office', 'security', 'key', 'series'];

    return {
        production_ready: next === 'draft',
        next_step: next,
        items: order.map((key, i) => ({
            key,
            label: key,
            done: next === 'draft' || i < order.indexOf(next),
        })),
    };
};
const dashboard = {
    simplifiedVat: null,
    setupProgress: firstInvoiceSteps(),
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

test('Hoje shows one decorative sun or moon at the Luanda day boundaries, regardless of timestamp offset', async () => {
    for (const [now, icon] of [
        ['2026-11-07T04:59:59Z', 'moon'],
        ['2026-11-07T05:00:00Z', 'sun'],
        ['2026-11-07T17:59:59+01:00', 'sun'],
        ['2026-11-07T18:00:00+01:00', 'moon'],
        ['2026-11-07T19:00:00-04:00', 'moon'],
    ]) {
        const html = await render('pages/Dashboard', { ...dashboard, now });
        const heading = html.match(/<h1[^>]*>\s*Hoje[\s\S]*?<\/h1>/)?.[0] ?? '';
        assert.equal(heading.match(/<svg\b/g)?.length, 1);
        assert.ok(heading.includes('lucide-' + icon));
        const colour = icon === 'sun' ? 'amber' : 'blue';
        assert.ok(heading.includes('text-' + colour + '-600'));
        assert.ok(heading.includes('dark:text-' + colour + '-'));
        assert.match(heading, /aria-hidden="true"/);
    }
});

test('Hoje reserves space while sales load and gives the full row to tasks if there are no sales to show', async () => {
    const props = {
        ...dashboard,
        focus: { reason: 'latest' },
        documentOverview: {
            from: '2026-11-01',
            to: '2026-11-07',
            total: 0,
            issued: 0,
            cleared: 0,
            current: 0,
            overdue: 0,
            drafts: 0,
        },
    };
    const pending = await render('pages/Dashboard', props);
    assert.match(pending, /A carregar vendas/);
    assert.doesNotMatch(pending, /today-wide/);

    const empty = await render('pages/Dashboard', {
        ...props,
        recentSales: [],
    });
    assert.match(empty, /class="[^"]*today-wide/);
    assert.doesNotMatch(empty, /Vendas recentes|A carregar vendas/);
    assert.match(empty, /Ainda não há documentos de venda neste mês/);

    const populated = await render('pages/Dashboard', {
        ...props,
        recentSales: [
            {
                id: 'example',
                customer: 'Empresa exemplo',
                date: '2026-10-30',
                number: 'FT SEDE/1',
                balance: 'cleared',
                gross: 11240,
            },
        ],
    });
    assert.doesNotMatch(populated, /today-wide|A carregar vendas/);
    assert.match(populated, /href="\/documentos\?documento=example"/);
    assert.match(populated, /112,40 Kz/);
});

test('the dashboard shows remaining documents and a single warning as the limit approaches', async () => {
    const show = (used, limit, nearLimit, packsAvailable = true) =>
        render(
            'pages/Dashboard',
            {
                ...dashboard,
                subscriptionAccess: {
                    status: 'active',
                    features: { invoicing: true },
                    document_usage: {
                        used,
                        limit,
                        packs_available: packsAvailable,
                        remaining:
                            limit === null ? null : Math.max(0, limit - used),
                        near_limit: nearLimit,
                        resets_at: '2026-12-01T00:00:00+01:00',
                    },
                },
            },
            '/dashboard',
            390,
        );
    const normal = await show(89, 100, false);
    assert.match(normal, /11 documentos disponíveis/);
    assert.match(normal, /89 de 100 em produção/);
    assert.match(normal, /1 de dezembro/i);
    assert.match(normal, /aria-valuenow="89"/);
    assert.doesNotMatch(normal, /Perto do limite mensal/);

    const near = await show(450, 500, true);
    assert.equal(near.match(/Perto do limite mensal/g)?.length, 1);
    assert.match(near, /50 documentos disponíveis/);
    assert.match(near, /href="\/settings\/billing"/);
    assert.match(await show(99, 100, true), /1 documento disponível/);

    const full = await show(101, 100, false);
    assert.match(full, /Limite mensal atingido/);
    assert.match(full, /Comprar documentos/);
    assert.doesNotMatch(
        await show(100, 100, false, false),
        /Comprar documentos/,
    );
    assert.match(full, /href="\/settings\/billing#documentos-extra"/);
    assert.match(full, /Pode guardar rascunhos/);
    assert.match(full, /aria-valuenow="100"/);
    assert.doesNotMatch(full, /Perto do limite mensal|Atingiu o limite mensal/);

    const unlimited = await show(777, null, false);
    assert.match(unlimited, /Emissão ilimitada/);
    assert.match(unlimited, /777 documentos fiscais emitidos em produção/);
    assert.doesNotMatch(unlimited, /Perto do limite mensal|role="meter"/);
});

test('the dashboard links to the PDF once throughout setup and retires it when ready', async () => {
    const setupGuideUrl = '/guia-primeiros-passos.pdf';

    for (const configured of [false, true]) {
        const html = await render(
            'pages/Dashboard',
            {
                ...dashboard,
                companyReadiness: { ...dashboard.companyReadiness, configured },
                setupProgress: firstInvoiceSteps(
                    configured ? 'key' : 'company',
                ),
                agtReadiness: { ...dashboard.agtReadiness, verified: false },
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
            assert.match(html, /3 de 5 etapas concluídas/);
            assert.match(html, /Obter e verificar chave/);
            assert.doesNotMatch(html, /Ainda não emitiu nenhum documento/);
            assert.match(html, /Facturado hoje/);
            assert.match(html, /href="\/documents\/invoices\/create"/);
        } else {
            assert.match(html, /0 de 5 etapas concluídas/);
            assert.match(html, /Empresa e estabelecimento/);
            assert.doesNotMatch(html, /Precisa de si|Nada para decidir/);
            assert.match(
                html,
                /<section[^>]*aria-labelledby="setup-title"[^>]*>.*?Guia ilustrado.*?<\/section>/s,
            );
        }
    }

    const ready = await render('pages/Dashboard', dashboard);
    assert.ok(!ready.includes(setupGuideUrl));
    const series = await render('pages/Dashboard', {
        ...dashboard,
        setupProgress: firstInvoiceSteps('series'),
        setupGuideUrl,
    });
    assert.match(series, /Ver séries e assinatura/);
    assert.match(series, /4 de 5 etapas concluídas/);
    const established = await render('pages/Dashboard', {
        ...dashboard,
        focus: { reason: 'latest' },
        setupProgress: firstInvoiceSteps('key'),
        setupGuideUrl,
    });
    assert.doesNotMatch(established, /id="setup-title"/);
    assert.match(established, /Guia ilustrado/);
});

test('the first invoice panel can shrink on phones and wrap both actions', async () => {
    const html = await render('pages/Dashboard', dashboard);
    const heading = html.indexOf('Ainda não emitiu nenhum documento');
    assert.notEqual(heading, -1);

    const panel = html.slice(
        html.lastIndexOf('<section', heading),
        html.indexOf('</section>', heading),
    );
    const openingTag = panel.slice(0, panel.indexOf('>'));
    assert.match(openingTag, /min-w-0/);
    assert.doesNotMatch(openingTag, /flex-none|shrink-0/);
    assert.match(panel, /flex-wrap/);
    assert.match(panel, /href="\/documents\/invoices\/create"/);
    assert.match(panel, /href="\/imports"/);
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
    let screen;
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
        390,
        (state) => {
            screen = state;
        },
    );
    assert.match(html, /id="choose-documents"/);
    assert.ok(screen.hasPrintable.value);
    assert.equal(screen.selecting.value, false);
    screen.togglePicking();
    assert.ok(screen.choosingOnPhone.value);
    const printable = screen.props.documents.data[0];
    let prevented = 0;
    const event = {
        preventDefault() {
            prevented++;
        },
    };
    screen.onRowClick(event, printable);
    assert.deepEqual(screen.chosen.value, ['doc_1']);
    screen.onRowClick(event, {
        ...printable,
        public_id: 'draft',
        can_print: false,
    });
    screen.onRowClick({ ...event, metaKey: true }, printable);
    assert.deepEqual(screen.chosen.value, ['doc_1']);
    assert.equal(prevented, 1);
    const download = new URL(
        screen.downloadChosenUrl.value,
        'https://example.test',
    );
    assert.deepEqual([...download.searchParams.values()], ['doc_1']);
    screen.clearChoice();
    assert.equal(screen.selecting.value, false);
    assert.deepEqual(screen.chosen.value, []);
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
    assert.match(html, /<div class="overflow-x-auto">/);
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

test('the compact till keeps selection, barcode matches and stock when switching layouts', async () => {
    const item = {
        public_id: 'p1',
        name: 'Água mineral',
        code: 'A001',
        barcode: '78910012345',
        type: 'product',
        unit_price_minor: 15000,
        tax_percentage: '14',
        unit_of_measure: 'UN',
        tracks_stock: true,
        quantity_on_hand: '3',
    };
    const catalogue = {
        items: [
            item,
            {
                ...item,
                public_id: 's1',
                name: 'Instalação',
                code: 'S001',
                barcode: null,
                type: 'service',
                tracks_stock: false,
            },
        ],
        quantities: { p1: '2' },
        stock: { p1: '0' },
        currencyCode: 'AOA',
    };
    const list = await render(
        'components/pos/PosCatalogue',
        catalogue,
        '/ponto-de-venda',
        320,
        (setup) => {
            setup.toggleView();
            setup.query.value = item.barcode;
            assert.equal(setup.matches.value.length, 1);
            assert.equal(setup.matches.value[0].public_id, 'p1');
        },
    );
    assert.match(list, /Mostrar artigos em grelha/);
    assert.match(list, /Água mineral, 171,00 Kz, sem stock, 2 na venda/);
    assert.match(list, /data-picked="true"/);
    assert.doesNotMatch(list, /pos-tile-s1/);
    const grid = await render(
        'components/pos/PosCatalogue',
        catalogue,
        '/ponto-de-venda',
        1280,
    );
    assert.match(grid, /Mostrar artigos em lista/);
    assert.match(grid, /pos-tile-s1/);
    assert.match(grid, /Tipo de artigo/);
});

test('the redesigned payment choices keep the tender and ticket safeguards before a sale', async () => {
    await render(
        'components/pos/PosPaymentDialog',
        {
            open: false,
            sessionId: 'session',
            totalMinor: 11400,
            unitCount: 1,
            customer: { kind: 'final' },
            customerLabel: 'Consumidor final',
            lines: [],
            paymentMethods: [
                { value: 'NU', label: 'Numerário' },
                { value: 'CD', label: 'Cartão de débito' },
            ],
            currencyCode: 'AOA',
            invoiceReceiptAvailable: true,
            salesTicketSeriesAvailable: true,
            salesTicketBases: [{ value: 'service', label: 'Bilhete' }],
        },
        '/ponto-de-venda',
        390,
        (setup) => {
            setup.snapshot.value = {
                total: 11400,
                units: 1,
                customerLabel: 'Consumidor final',
            };
            setup.tenderedText.value = '113,99';
            assert.equal(setup.canConfirm.value, false);
            setup.chooseTender(20000);
            assert.equal(setup.changeMinor.value, 8600);
            assert.equal(setup.canConfirm.value, true);
            setup.chooseDocument('TV');
            assert.equal(setup.canConfirm.value, false);
            setup.tvBasis.value = 'service';
            assert.equal(setup.canConfirm.value, false);
            setup.tvConditionsConfirmed.value = true;
            assert.equal(setup.canConfirm.value, true);
            setup.chooseDocument('FR');
            assert.equal(setup.tvConditionsConfirmed.value, false);
            assert.equal(setup.tvBasis.value, null);
            setup.chooseMethod('CD');
            assert.equal(setup.isCash.value, false);
            assert.equal(setup.confirmLabel.value, 'Emitir factura-recibo');
        },
    );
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
    assert.match(
        html,
        /Rota de Callback.*em branco.*consulta directamente a AGT/,
    );
    assert.match(html, /Se o Portal exigir um endereço.*apoio/);
    assert.doesNotMatch(html, /https?:\/\/[^" <]*\/(?:callback|webhooks\/)/);
    assert.match(html, /href="https:\/\/portaldocontribuinte.minfin.gov.ao\/"/);
    assert.match(html, /rel="noopener noreferrer"/);
    assert.match(html, /placeholder="Cole a chave privada"/);
    assert.match(html, /Cole apenas a chave privada desta empresa/);
    assert.match(html, /A chave privada não é enviada ao servidor/);
    assert.match(html, /O navegador obtém automaticamente a chave pública/);
    assert.doesNotMatch(html, /id="public-key"|Cole a chave pública/);
    const retry = await render(
        'pages/Agt/TaxpayerKeys',
        {
            company,
            canCheckAgt: true,
            seriesYears: [2026],
            registration: {
                fingerprint: 'b'.repeat(64),
                proved_at: '2026-12-28T15:00:00Z',
                confirmed_at: null,
            },
        },
        '/agt/taxpayer-keys',
        375,
    );
    assert.match(retry, /chave pública já registada para esta empresa/);
    assert.match(retry, /Confirmo que a chave privada pertence ao NIF/);
    assert.doesNotMatch(
        retry,
        /id="public-key"|O navegador obtém automaticamente/,
    );
    assert.doesNotMatch(html, /Rever pedido de série FT/);
    const dialogGuide = await render('components/TaxpayerKeyGuide', {
        nif: company.nif,
    });
    assert.match(dialogGuide, /5000000019/);
    assert.doesNotMatch(dialogGuide, /Aderir à Facturação Electrónica/);
});

test('Caixa AGT allows local practice without a preselected fiscal decision and only on eligible received records', async () => {
    const company = 'company-one';
    const sample = await render(
        'components/InboxDecision',
        { company },
        '/',
        390,
    );
    assert.match(sample, /Simular com uma factura fictícia/);
    const row = purchaseRow(10, null, {
        status: 'N',
        summary: false,
        validation: 'V',
        acceptance: 'N',
        listingToken: 'private-simulation-token',
    });
    let decision;
    const visible = await render(
        'components/InboxDecision',
        { company, row },
        '/',
        390,
        (s) => {
            decision = s;
        },
    );
    assert.match(visible, /Simular decisão/);
    assert.doesNotMatch(
        visible.replace(/<script\b[^>]*>[\s\S]*?<\/script>/g, ''),
        /private-simulation-token|Aprovar|Enviar à AGT/,
    );
    assert.equal(decision.ready.value, false);
    decision.action.value = 'C';
    assert.equal(decision.ready.value, false);
    decision.vat.value = 'ND';
    assert.equal(decision.ready.value, true);

    for (const override of [
        { validation: null },
        { status: 'C' },
        { acceptance: 'R' },
        { acceptance: 'V' },
        { gross: 11 },
        { summary: true },
        { listingToken: undefined },
    ]) {
        const html = await render(
            'components/InboxDecision',
            { company, row: { ...row, ...override } },
            '/',
            390,
        );
        assert.doesNotMatch(html, /Simular decisão/);
    }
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

const receivedInbox = {
    company: 'workspace_1',
    companyName: 'Fábrica',
    nif: '5000000001',
    start: '2026-09-01',
    today: '2026-09-30',
    connected: true,
    receivedOnly: true,
    categories: [{ label: 'Serviços', value: 'services' }],
};

const purchaseRow = (number, expense, overrides = {}) => ({
    supplier: '5000000018',
    supplierName: 'Fornecedor & <Exemplo>',
    number: 'FT PORTO/' + number,
    type: 'FT',
    date: '2026-09-30',
    net: 10000,
    tax: 1400,
    gross: 11400,
    currency: 'AOA',
    expense: expense ?? {
        state: 'ready',
        token: 'private-test-token-' + number,
        newSupplier: true,
        supplierLabel: null,
    },
    ...overrides,
});

async function previewReceipts(rows, total = rows.length, count = 0) {
    let inbox;
    const html = await render(
        'pages/Agt/Inbox',
        receivedInbox,
        '/agt/inbox?recebidas=1',
        390,
        (state) => {
            inbox = state;
            state.receive({
                start: receivedInbox.start,
                end: receivedInbox.today,
                page: 0,
                lists: { RECEBIDAS: { rows, total, more: false } },
            });
            state.selected.value = state.selectable.value
                .slice(0, count)
                .map(({ key }) => key);
        },
    );

    return { html, inbox };
}

test('the inbox counts the rows that need review and offers import only on eligible received invoices', async () => {
    const { html, inbox } = await previewReceipts([
        purchaseRow(1),
        purchaseRow(2, { state: 'imported', id: 'purchase_2' }),
        purchaseRow(3, {
            state: 'conflict',
            id: 'purchase_3',
            reason: 'Valor diferente.',
        }),
        purchaseRow(4, {
            state: 'unavailable',
            reason: 'Sem dados suficientes.',
        }),
        purchaseRow(5),
        purchaseRow(5),
    ]);
    assert.doesNotMatch(html, /private-test-token|<select\b/);
    assert.deepEqual(html.match(/Importar despesa FT PORTO\/\d/g), [
        'Importar despesa FT PORTO/1',
    ]);
    assert.match(html, /despesas\?expense=purchase_2/);
    assert.match(html, /despesas\?expense=purchase_3/);
    assert.equal(inbox.issued.value, false);
    assert.match(html, /Facturas recebidas/);
    assert.doesNotMatch(html, /aria-label="Facturas consultadas"/);
    assert.match(html, /aria-label="Resumo da consulta"/);
    assert.deepEqual(
        inbox.stats.value.map((item) => item.filter),
        ['all', 'ready', 'imported', 'review'],
    );
    assert.equal(inbox.ready.value.length, 1);
    assert.equal(inbox.importedCount.value, 1);
    inbox.filter.value = 'review';
    assert.equal(inbox.visible.value.length, 3);
    assert.equal(
        inbox.visible.value.length,
        inbox.stats.value.find((row) => row.filter === 'review').count,
    );
    assert.equal(inbox.selectable.value.length, 0);
    inbox.filter.value = 'ready';
    assert.deepEqual(
        inbox.visible.value.map((row) => row.row.number),
        ['FT PORTO/1'],
    );
    inbox.filter.value = 'imported';
    assert.deepEqual(
        inbox.visible.value.map((row) => row.row.number),
        ['FT PORTO/2'],
    );
});

test('a pasted spreadsheet or an incomplete AGT listing cannot create import candidates', async () => {
    const { html, inbox } = await previewReceipts([purchaseRow(1)], 2);
    assert.doesNotMatch(html, /Importar despesa FT|private-test-token/);
    assert.ok(inbox.listing.value.error);
    assert.equal(inbox.selectable.value.length, 0);
    const empty = (await previewReceipts([])).inbox;
    empty.pasted.value = '5000000018;FT PORTO/9;2026-09-30;114,00';
    empty.comparePurchases();
    assert.equal(empty.imported.value.length, 1);
    assert.equal(empty.selectable.value.length, 0);
    empty.toggleAll();
    assert.equal(empty.checked.value.length, 0);
});

test('starting a batch replaces individual imports with add and remove controls and keeps the ten-document limit', async () => {
    const rows = Array.from({ length: 11 }, (_, i) => purchaseRow(i + 1));
    const { html } = await previewReceipts(rows, rows.length, 1);
    assert.match(html, /Retirar FT PORTO\/1 da selecção/);
    assert.match(html, /Juntar FT PORTO\/2 à selecção/);
    assert.doesNotMatch(html, /Importar despesa|private-test-token/);
    const { html: full } = await previewReceipts(rows, rows.length, 10);
    assert.match(
        full,
        /<button(?=[^>]+Juntar )(?=[^>]+\sdisabled(?:=|\s|>))[^>]*>/,
    );
    assert.doesNotMatch(
        full,
        /<button(?=[^>]+Retirar )(?=[^>]+\sdisabled(?:=|\s|>))[^>]*>/,
    );
    assert.equal(full.match(/Retirar FT PORTO\//g)?.length, 10);
    assert.equal(full.match(/Juntar FT PORTO\//g)?.length, 1);
    assert.match(full, /Rever selecção · 10/);
});

test('the review tray keeps invoices the buyer picked and never adds together different currencies', async () => {
    const { inbox } = await previewReceipts(
        Array.from({ length: 11 }, (_, i) => purchaseRow(i + 1)),
    );
    const last = inbox.selectable.value.at(-1);
    inbox.selected.value = [last.key];
    inbox.toggleAll();
    assert.equal(inbox.checked.value.length, 10);
    assert.ok(
        inbox.checked.value.some((entry) => entry.number === last.row.number),
    );
    assert.equal(inbox.selectedAmount.value.replace(/\s/g, ''), '1140Kz');
    const mixed = (
        await previewReceipts([
            purchaseRow(1),
            purchaseRow(2, undefined, { currency: 'USD' }),
        ])
    ).inbox;
    mixed.toggleAll();
    assert.equal(mixed.selectedAmount.value, '2 moedas');
});

test('the review tray carries selections across searches, flags hidden items, and excludes only a deliberate removal', async () => {
    const { inbox } = await previewReceipts([
        purchaseRow(1, undefined, { supplierName: 'Alfa' }),
        purchaseRow(2, undefined, {
            supplierName: 'Beta',
            supplier: '5000000019',
            currency: 'USD',
        }),
        purchaseRow(3, undefined, { supplierName: 'Alfa' }),
    ]);
    inbox.search.value = 'alfa';
    inbox.toggleAll();
    assert.equal(inbox.checked.value.length, 2);
    inbox.search.value = 'Beta';
    assert.equal(inbox.hiddenRows.value.length, 2);
    inbox.toggleAll();
    assert.equal(inbox.selectedAmount.value, '2 moedas');
    inbox.toggleAll();
    assert.deepEqual(
        inbox.checked.value.map((row) => row.supplierName),
        ['Alfa', 'Alfa'],
    );
    inbox.toggleAll();
    inbox.review(inbox.checked.value);
    assert.equal(inbox.hiddenInReview.value, 2);
    const remove = inbox.toReview.value.find(
        (row) => row.supplierName === 'Beta',
    );
    inbox.excludeFromReview(remove);
    assert.equal(inbox.checked.value.length, 2);
    assert.equal(inbox.toReview.value.length, 2);
    assert.ok(inbox.toReview.value.every((row) => row.supplierName === 'Alfa'));
    inbox.showAllReceipts();
    assert.equal(inbox.hiddenRows.value.length, 0);
    inbox.filter.value = 'imported';
    assert.equal(inbox.checked.value.length, 2);
    assert.equal(inbox.hiddenRows.value.length, 2);
    inbox.clearResults();
    assert.equal(inbox.checked.value.length, 0);
    assert.equal(inbox.selected.value.length, 0);
});
test('hidden selections count towards the batch cap, remain in the review and never survive a new query', async () => {
    const { inbox } = await previewReceipts(
        Array.from({ length: 15 }, (_, i) =>
            purchaseRow(i + 1, undefined, {
                supplierName: i < 8 ? 'Alfa' : 'Beta',
            }),
        ),
    );
    inbox.search.value = 'Alfa';
    inbox.toggleAll();
    inbox.search.value = 'Beta';
    assert.equal(inbox.selectionLabel.value, 'Seleccionar 2');
    inbox.toggleAll();
    assert.equal(inbox.checked.value.length, 10);
    assert.equal(inbox.hiddenRows.value.length, 8);
    inbox.filter.value = 'review';
    assert.equal(inbox.hiddenRows.value.length, 10);
    assert.equal(inbox.capacity.value, 0);
    inbox.toggleAll();
    assert.equal(inbox.selected.value.length, 10);
    inbox.receive({
        start: receivedInbox.start,
        end: receivedInbox.today,
        page: 0,
        lists: { RECEBIDAS: { rows: [purchaseRow(1)], total: 1, more: false } },
    });
    assert.equal(inbox.checked.value.length, 0);
    assert.equal(inbox.selected.value.length, 0);
});
test('a separate single import only removes its own invoice from a pending selection', async () => {
    const { inbox } = await previewReceipts([
        purchaseRow(1),
        purchaseRow(2),
        purchaseRow(3),
    ]);
    inbox.toggleAll();
    const [first, second, third] = inbox.checked.value;
    inbox.review([second]);
    inbox.importedExpenses([{ id: 'imported_2', created: true }]);
    assert.deepEqual(
        inbox.checked.value.map((row) => row.number),
        [first.number, third.number],
    );
    assert.equal(inbox.importedCount.value, 1);
    inbox.review([first]);
    inbox.excludeFromReview(first);
    assert.equal(inbox.toReview.value.length, 1);
    assert.equal(inbox.selected.value.length, 2);
});

test('the receipt counts one new supplier per NIF and refreshes the other invoices with its saved name and category', async () => {
    const { inbox } = await previewReceipts(
        [1, 2, 3].map((i) => purchaseRow(i, undefined, { supplierName: null })),
    );
    inbox.toggleAll();
    const [first, second, remaining] = inbox.checked.value;
    inbox.review([first, second]);
    const supplier = {
        id: 'supplier-1',
        name: 'Papelaria da Ilha',
        recentCategory: 'supplies',
        created: true,
    };
    inbox.importedExpenses([
        { id: 'first', created: true, supplier },
        {
            id: 'second',
            created: true,
            supplier: { ...supplier, created: false },
        },
    ]);
    assert.deepEqual(inbox.newSuppliers.value, [
        { id: supplier.id, label: supplier.name },
    ]);
    const receiptUrl = new URL(inbox.receiptUrl.value, 'https://example.test');
    assert.equal(receiptUrl.pathname, '/despesas');
    assert.deepEqual(
        [...receiptUrl.searchParams.entries()],
        [
            ['selection[]', 'first'],
            ['selection[]', 'second'],
        ],
    );
    assert.equal(first.supplierName, null);
    assert.equal(first.expense.supplierLabel, supplier.name);
    assert.equal(remaining.expense.newSupplier, false);
    assert.equal(remaining.expense.recentCategory, 'supplies');
    inbox.search.value = 'papelaria';
    assert.equal(inbox.visible.value.length, 3);
    inbox.review([remaining]);
    inbox.importedExpenses([
        {
            id: 'third',
            created: false,
            supplier: { ...supplier, created: false },
        },
    ]);
    assert.deepEqual(inbox.newSuppliers.value, []);
    assert.match(inbox.outcome.value, /já estava registada/);
    assert.equal(inbox.receiptUrl.value, '/despesas?expense=third');
    inbox.clearResults();
    assert.deepEqual(inbox.receiptIds.value, []);
});

test('one removal in the review keeps the remaining supplier groups in the same order', async () => {
    const { inbox } = await previewReceipts([
        purchaseRow(1),
        purchaseRow(2, undefined, { supplier: '5000000019' }),
        purchaseRow(3),
    ]);
    inbox.toggleAll();
    inbox.review(inbox.checked.value);
    const order = inbox.toReview.value.map((row) => row.supplier);
    const remove = inbox.toReview.value[0];
    inbox.excludeFromReview(remove);
    assert.deepEqual(
        inbox.toReview.value.map((row) => row.supplier),
        order.slice(1),
    );
    inbox.importedExpenses(
        inbox.toReview.value.map((row, i) => ({
            id: 'expense-' + i,
            created: true,
            supplier: {
                id: row.supplier,
                name: null,
                created: true,
                recentCategory: null,
            },
        })),
    );
    assert.equal(inbox.newSuppliers.value.length, 2);
    assert.equal(inbox.newSuppliers.value[0].label, 'NIF ' + order[0]);
    inbox.clearResults();
    assert.deepEqual(inbox.newSuppliers.value, []);
});

test('reviewing a batch caps selection and refreshes the supplier and receipt states without another query', async () => {
    const { inbox } = await previewReceipts(
        Array.from({ length: 11 }, (_, i) => purchaseRow(i + 1)),
    );
    inbox.toggleAll();
    assert.equal(inbox.checked.value.length, 10);
    inbox.toggleAll();
    assert.equal(inbox.checked.value.length, 0);
    inbox.toggleAll();
    inbox.review(inbox.checked.value);
    const reviewed = inbox.toReview.value;
    inbox.importedExpenses(
        reviewed.map((_, i) => ({ id: 'expense_' + i, created: i > 0 })),
    );
    assert.match(
        inbox.outcome.value,
        /9 despesas importadas.+restantes já estavam registadas/,
    );
    assert.equal(inbox.importedCount.value, 10);
    assert.equal(inbox.checked.value.length, 0);
    assert.equal(inbox.selectable.value.length, 1);
    assert.equal(inbox.ready.value[0].agt.expense.newSupplier, false);
    assert.ok(
        reviewed.every(
            (row) =>
                row.expense.state === 'imported' && !('token' in row.expense),
        ),
    );
    inbox.clearResults();
    assert.deepEqual(inbox.lists.value, {});
    assert.equal(inbox.outcome.value, '');
});

test('money keeps large totals precise and works across the dashboard and the expense register', async () => {
    const { displayMoney } = await server.ssrLoadModule(
        '/resources/js/lib/purchases.ts',
    );
    assert.equal(
        displayMoney('16000000000000003', 'AOA').replace(/\s/g, ' '),
        '160 000 000 000 000,03 Kz',
    );
    assert.equal(displayMoney(105000n, 'USD').replace(/\s/g, ' '), '1 050 USD');
    assert.equal(displayMoney(-5005, 'EUR'), '−50,05 EUR');
});
test('the expense review counts each new supplier once and keeps totals separated by currency', async () => {
    const rows = [
        purchaseRow(1),
        purchaseRow(2),
        purchaseRow(3, undefined, { currency: 'USD', supplier: '5000000019' }),
    ];
    let dialog;
    const html = await render(
        'components/ExpenseReview',
        { rows, categories: receivedInbox.categories },
        '/agt/inbox',
        390,
        (state) => {
            dialog = state;
        },
    );
    // Inertia serialises the fixture props in its test page script.
    assert.doesNotMatch(
        html.slice(html.indexOf('<div data-server-rendered')),
        /private-test-token/,
    );
    assert.equal(dialog.newSuppliers.value, 2);
    assert.deepEqual(dialog.totals.value, [
        ['AOA', 22800n],
        ['USD', 11400n],
    ]);
    assert.deepEqual(dialog.chosen.value, Array(3).fill('uncategorised'));
});

test('purchases link to the right supplier and expose no import actions for a viewer of the registers', async () => {
    const supplier = {
        id: 'sup_1',
        name: 'Fornecedor & <Exemplo>',
        nif: '5000000018',
    };
    const register = {
        total: 1,
        from: 1,
        to: 1,
        current_page: 1,
        last_page: 1,
        prev_page_url: null,
        next_page_url: null,
    };
    const totals = [
        {
            currency: 'AOA',
            gross: 11400,
            tax: 1400,
            categories: [{ category: 'services', gross: 11400 }],
        },
    ];
    const suppliers = await render(
        'pages/Purchases/Suppliers',
        {
            company: 'workspace_1',
            canAdd: false,
            suppliers: {
                ...register,
                data: [
                    { ...supplier, count: 1, lastDate: '2026-09-30', totals },
                ],
            },
            search: '',
            canImport: true,
        },
        '/fornecedores',
        390,
    );
    assert.match(suppliers, /despesas\?supplier=sup_1/);
    assert.match(suppliers, /Fornecedor &amp; &lt;Exemplo&gt;/);
    assert.match(suppliers, /recebidas=1/);
    assert.match(suppliers, /Ordenar fornecedores/);
    assert.match(suppliers, /Última factura/);
    const page = await render(
        'pages/Purchases/Expenses',
        {
            expenses: {
                ...register,
                data: [
                    {
                        ...purchaseRow(1),
                        expense: undefined,
                        id: 'exp_1',
                        supplier,
                        revision: 1,
                        category: 'services',
                        note: 'Nota de teste',
                    },
                ],
            },
            categories: receivedInbox.categories,
            today: receivedInbox.today,
            filters: { supplier: 'sup_1' },
            supplier,
            totals,
            canImport: false,
        },
        '/despesas',
        1440,
    );
    assert.match(page, /FT PORTO\/1/);
    assert.match(page, /Total deste fornecedor/);
    assert.match(page, /Serviços/);
    assert.doesNotMatch(page, /Importar da AGT|recebidas=1|<select\b/);
});

test('filtering a receipt keeps the selection and lets the buyer return to the whole register', async () => {
    const selection = ['expense-a', 'expense-b'];
    const renderSelection = async (filters) => {
        let state;
        const html = await render(
            'pages/Purchases/Expenses',
            {
                expenses: {
                    total: 0,
                    from: null,
                    to: null,
                    current_page: 1,
                    last_page: 1,
                    prev_page_url: null,
                    next_page_url: null,
                    data: [],
                },
                categories: receivedInbox.categories,
                today: receivedInbox.today,
                filters: { selection, ...filters },
                supplier: null,
                totals: [],
                canImport: true,
            },
            '/despesas',
            390,
            (value) => {
                state = value;
            },
        );

        return { state, html };
    };
    const { state, html } = await renderSelection({ search: 'FT' });
    assert.match(html, /Selecção da Caixa AGT/);
    assert.match(html, /Ver todas as despesas/);
    assert.match(html, /Limpar filtros/);
    assert.equal(state.hasFilters.value, true);
    const clear = new URL(state.clearUrl.value, 'https://example.test');
    assert.deepEqual([...clear.searchParams.values()], selection);
    const unavailable = await renderSelection({});
    assert.equal(unavailable.state.hasFilters.value, false);
    assert.match(unavailable.html, /não tem despesas disponíveis/);
    assert.doesNotMatch(
        unavailable.html,
        /A sua primeira despesa|Limpar filtros/,
    );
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

test('series setup preserves the selected branch and directs missing registrations to that exact office', async () => {
    const offices = [
        { id: 'sede', name: 'Sede', code: 'SEDE', number: null },
        { id: 'loja', name: 'Loja Sul', code: 'L2', number: '007' },
    ];
    const base = {
        companyName: 'Empresa Exemplo',
        productionSigning: null,
        taxpayerKeyState: 'connected',
        setupProgress: firstInvoiceSteps('series'),
    };
    const deviceApproval = {
        company: 'org',
        series: null,
        currentYear: 2026,
        live: false,
        offices,
        otherSeries: [],
        years: [],
    };
    const url = '/agt/connection';
    const missing = await render(
        'pages/Agt/Connection/Show',
        {
            ...base,
            deviceApproval: {
                ...deviceApproval,
                establishment: 'sede',
                choices: [],
            },
        },
        url,
        390,
    );
    assert.match(missing, /estabelecimentos\?editar=sede/);
    assert.match(missing, /Falta o número da agência/);
    assert.match(missing, /Completar estabelecimento/);
    assert.doesNotMatch(
        missing,
        /Rever pedido de série|href="#authorized-series"/,
    );
    const branch = await render(
        'pages/Agt/Connection/Show',
        {
            ...base,
            deviceApproval: {
                ...deviceApproval,
                establishment: 'loja',
                choices: [
                    { value: 'FT', label: 'Factura', years: [2026, 2027] },
                ],
            },
        },
        url,
        390,
    );
    assert.match(branch, /Loja Sul/);
    assert.match(branch, /Agência AGT.*?007/s);
    assert.match(branch, /Pedir a primeira série deste estabelecimento/);
    assert.match(branch, /Rever pedido de série FT · 2026/);
    assert.doesNotMatch(branch, /<select\b|editar=sede|Emissão com aprovação/);
    const setup = await render(
        'components/CompanySetupProgress',
        {
            onConnectionPage: true,
            progress: firstInvoiceSteps('key'),
            requestedOffice: 'loja',
        },
        url,
        390,
    );
    assert.match(setup, /taxpayer-keys\?estabelecimento=loja/);
    const available = await render(
        'components/CompanySetupProgress',
        {
            onConnectionPage: true,
            progress: {
                ...firstInvoiceSteps(),
                ready_establishment: 'loja',
                ready_type: 'FR',
            },
            office: offices[1],
        },
        url,
        390,
    );
    assert.match(available, /type=FR&amp;estabelecimento=loja/);
    assert.match(available, /Já pode facturar · Loja Sul/);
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
                    {
                        year: 2027,
                        code: 'FT27NEXT',
                        available: true,
                        type: 'NC',
                    },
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
    assert.match(html, /1 de Janeiro de 2027/);
    assert.doesNotMatch(html, /Preparar NC/);
    assert.match(html, /Preparar RG/);
    assert.doesNotMatch(html, /Preparar ND/);
    assert.match(html, /type=RG/);
    assert.doesNotMatch(html, /disponível apenas para FT/);
    assert.match(html, /Rever pedido de série FR · 2026/);
    assert.match(html, /FR · Factura\/Recibo/);
    assert.doesNotMatch(html, /<select\b/);
    const creditNote = await render('components/SeriesFields', {
        documentType: 'NC',
        year: 2027,
        types: [
            { value: 'FR', label: 'Factura/Recibo' },
            { value: 'NC', label: 'Nota de crédito' },
        ],
        years: [2027],
    });
    assert.match(creditNote, /NC · Nota de crédito/);
    assert.match(creditNote, /2027/);
    assert.equal(
        (creditNote.match(/aria-haspopup="listbox"/g) ?? []).length,
        2,
    );
    assert.doesNotMatch(creditNote, /<select\b/);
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
        has_logo: false,
        logo_updated_at: null,
        tax_identification_number: '',
        tax_regime: '',
        province_code: 'LUA',
        address_line: '',
    };
    let form;
    const rendered = await render(
        'pages/Onboarding',
        {
            company,
            companyContact: { company: null, phone: '' },
            profileReminderPending: true,
            invalidCompanyNif: false,
            nifLookupStatus: 'pending',
            taxpayerKeyState: null,
            canUpdate: true,
            canUpdateLogo: true,
            currentWorkspace: {
                ...shared.currentWorkspace,
                public_id: 'workspace_1',
            },
            documentSamples: [{ value: 'FT', label: 'Factura' }],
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
    const html = rendered.split('</script>').pop();
    assert.match(html, /<form[^>]+id="company-profile"[^>]+novalidate/);
    assert.match(html, /onboarding\/lembrete/);
    assert.match(html, /Cancelar lembrete/);
    assert.match(html, /<input[^>]+id="tax-id"[^>]+aria-invalid="false"/);
    assert.match(html, /NIF ou BI/);
    assert.match(html, /NIF por confirmar na AGT/);
    assert.match(html, /<input[^>]*name="contact_phone"[^>]*type="tel"/);
    assert.doesNotMatch(html, /<input[^>]*id="company-phone"[^>]*required/);
    assert.match(
        html,
        /for="cae"[^>]*>CAE principal[^<]*<span[^>]*>\(opcional\)/,
    );
    assert.doesNotMatch(html, /<input[^>]*id="cae"[^>]*required/);
    assert.match(
        html,
        /for="bank_account_number"[^>]*>Número da conta[^<]*<span[^>]*>\(opcional\)/,
    );
    assert.match(html, /Escolher o logótipo/);
    assert.match(html, /Pré-visualizar PDFs/);
    assert.doesNotMatch(html, /\/amostras\/FT.pdf/);
    assert.match(html, /numa factura e num recibo antes de guardar/);
    assert.doesNotMatch(html, /<iframe|<object type="application\/pdf"/);
    const cleared = [];
    form.companyForm.value = { clearErrors: (key) => cleared.push(key) };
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
    assert.deepEqual(cleared, ['tax_regime']);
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

test('the dashboard leads to the current purchase period before and after the first sale, and only flags outstanding classifications', async () => {
    const monthlyExpenses = {
        from: '2026-11-01',
        to: '2026-11-07',
        pending: 2,
        totals: [
            {
                currency: 'AOA',
                amount: '24000000000000003',
                count: 3,
                suppliers: 2,
            },
            { currency: 'EUR', amount: '11240', count: 1, suppliers: 1 },
        ],
    };

    for (const focus of [
        null,
        { reason: 'latest', document_no: 'FT ONE/1', agt_message: null },
    ]) {
        const html = await render(
            'pages/Dashboard',
            { ...dashboard, focus, monthlyExpenses },
            '/dashboard',
            375,
        );
        assert.equal((html.match(/Despesas de novembro/g) || []).length, 1);
        assert.match(html, /240\s000\s000\s000\s000,03 Kz/);
        assert.match(html, /112,40 EUR/);
        assert.match(html, /1 despesa · 1 fornecedor/);
        assert.match(html, /3 despesas · 2 fornecedores/);
        assert.match(html, /2 despesas por classificar/);
        assert.match(
            html,
            /href="\/despesas\?from=2026-11-01&amp;to=2026-11-07"/,
        );
        assert.match(
            html,
            /href="\/despesas\?from=2026-11-01&amp;to=2026-11-07&amp;category=uncategorised"/,
        );
    }

    const empty = await render('pages/Dashboard', {
        ...dashboard,
        monthlyExpenses: null,
    });
    assert.doesNotMatch(empty, /Despesas de novembro|A carregar despesas/);
    const complete = await render('pages/Dashboard', {
        ...dashboard,
        monthlyExpenses: { ...monthlyExpenses, pending: 0 },
    });
    assert.doesNotMatch(complete, /por classificar|category=uncategorised/);
});
test('the statement keeps amounts, dates and reminders readable at narrow widths with the same role and recent-send checks', async () => {
    const first = {
        customer_public_id: 's1',
        name: 'Mercearia do Cais',
        outstanding_minor: 100235,
        overdue_minor: 80500,
        buckets: { current: 19735, d61_90: 73800, d90_plus: 6700 },
        recently_reminded: false,
    };
    const collections = {
        customer_count: 6,
        customers: [
            first,
            {
                ...first,
                customer_public_id: 's2',
                name: 'Hotel',
                recently_reminded: true,
            },
            {
                ...first,
                customer_public_id: 's3',
                name: 'Clínica',
                overdue_minor: 0,
            },
            { ...first, customer_public_id: null, name: 'Loja' },
        ],
    };

    for (const canRemind of [true, false]) {
        const html = await render(
            'components/dashboard/CustomerStatement',
            { collections, currency: 'AOA', canRemind },
            '/dashboard',
            320,
        );
        assert.match(html, /4 de 6 clientes/);
        assert.match(html, /Cliente.*?saldo/s);
        assert.match(html, /1\s002,35 Kz/);
        assert.match(html, /805 Kz em atraso/);
        assert.match(html, /Mais de 60 dias/);
        assert.match(html, />805<\/td>/);
        assert.match(html, /href="\/customers\/s1"/);
        assert.equal(
            (html.match(/Preparar lembrete para/g) ?? []).length,
            canRemind ? 1 : 0,
        );

        if (canRemind) {
            assert.match(html, /Preparar lembrete para Mercearia do Cais/);
            assert.match(html, /Lembrete enviado/);
        }
    }

    const empty = await render('components/dashboard/CustomerStatement', {
        collections: null,
        currency: 'AOA',
        canRemind: false,
    });
    assert.match(empty, /Nenhum cliente em dívida/);
});

test('payment reminder drafts bypass cache, ignore stale responses and require a deliberate send or WhatsApp acknowledgement', async (t) => {
    const customer = { name: 'Mercearia do Cais', public_id: 'store-1' };
    const prepared = {
        customer_name: customer.name,
        to: 'contas@example.test',
        whatsapp_to: '244922000000',
        client_key: 'test-key',
        subject: 'Aviso de pagamento',
        body: 'O pagamento continua em aberto.',
        currency_code: 'AOA',
        total_minor: 70004,
        documents: [{ document_no: 'FT TEST/1', outstanding_minor: 70004 }],
    };
    const requests = [];
    const respond = (json) => ({ ok: true, json: async () => json });
    t.mock.method(
        globalThis,
        'fetch',
        (url, options) =>
            new Promise((resolve) => requests.push({ url, options, resolve })),
    );
    let dialog;
    await render(
        'components/ReminderDialog',
        { open: true, customer },
        '/dashboard',
        390,
        (state) => {
            dialog = state;
        },
    );
    assert.equal(requests[0].url, '/dividas/store-1/lembrete');
    assert.equal(requests[0].options.cache, 'no-store');
    assert.equal(requests[0].options.credentials, 'same-origin');
    requests[0].resolve(respond(prepared));
    await new Promise((resolve) => setImmediate(resolve));

    const old = new AbortController();
    const pending = dialog.load('store-1', old.signal);
    old.abort();
    const next = dialog.load('store-1', new AbortController().signal);
    requests.at(-1).resolve(respond(prepared));
    await next;
    requests.at(-2).resolve(
        respond({
            ...prepared,
            body: 'Rascunho antigo',
            client_key: 'old',
        }),
    );
    await pending;
    assert.equal(dialog.form.body, prepared.body);
    assert.equal(dialog.whatsAppForm.client_key, 'test-key');
    assert.equal(dialog.whatsAppLink.value, null);
    const email = t.mock.method(dialog.form, 'post', () => {});
    const whatsapp = t.mock.method(dialog.whatsAppForm, 'post', () => {});
    dialog.recordWhatsApp();
    assert.equal(whatsapp.mock.callCount(), 0);
    dialog.channel.value = 'whatsapp';
    assert.equal(
        dialog.whatsAppLink.value,
        'https://wa.me/244922000000?text=' + encodeURIComponent(prepared.body),
    );
    dialog.send();
    await dialog.askWhetherSent();
    dialog.send();
    assert.equal(email.mock.callCount(), 0);
    assert.equal(whatsapp.mock.callCount(), 0);
    dialog.recordWhatsApp();
    assert.equal(
        whatsapp.mock.calls[0].arguments[0],
        '/dividas/store-1/lembrete/whatsapp',
    );
    dialog.asksWhetherSent.value = false;
    dialog.channel.value = 'email';
    dialog.form.body = 'curto';
    dialog.send();
    assert.equal(email.mock.callCount(), 0);
    dialog.form.body = prepared.body;
    dialog.send();
    assert.equal(email.mock.calls[0].arguments[0], '/dividas/store-1/lembrete');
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

test('generic identifiers are explained before any company lookup', async () => {
    for (const number of [
        '999999999',
        '999.999.999',
        '9999999999',
        '0000000000',
    ]) {
        const html = await render(
            'components/TaxpayerLookup',
            { purpose: 'company', number, name: '' },
            '/onboarding',
            390,
        );
        assert.match(html, /Um número genérico não identifica a empresa/);
        assert.doesNotMatch(html, /Consultar NIF na AGT/);
    }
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
    const {
        mergeListing,
        compare,
        purchases,
        purchaseIdentity,
        correctionReasons,
    } = await server.ssrLoadModule('/resources/js/lib/agt-inbox.ts');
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
    assert.equal(
        purchaseIdentity(a),
        purchaseIdentity({ ...a, number: 'EXEM/0001' }),
    );
    assert.notEqual(purchaseIdentity(a), purchaseIdentity(b));
    assert.deepEqual(correctionReasons({ ...a, corrects: 'FT ABC/1' }), [
        'Corrige FT ABC/1',
    ]);
    assert.deepEqual(
        correctionReasons({
            ...a,
            status: 'A',
            history: { revision: 1, changes: ['Estado'] },
            references: ['NC PED/2'],
        }),
        [
            'Anulado',
            '1 nota associada',
            'Alterações desde a última consulta guardada',
        ],
    );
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
        {
            rows: [{ ...a, number: 'EXEM/001', expenseKey: a.number }],
            total: 11,
            more: false,
        },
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

test('the till offers a safe FR draft path when only device approval is available and never opens an unavailable register', async () => {
    const register = {
        public_id: 'till-a',
        name: 'Caixa central',
        is_active: true,
        establishment: { name: 'Luanda' },
        has_series: false,
        open_session: null,
    };
    const screen = (overrides = {}, canSell = true) =>
        render('components/pos/PosOpenShift', {
            registers: [{ ...register, ...overrides }],
            canSell,
            canManageRegisters: false,
            currencyCode: 'AOA',
        });
    const blocked = await screen();
    assert.match(blocked, /Sem série de venda/);
    assert.match(blocked, /assinar no dispositivo/);
    assert.match(blocked, /factura-recibo \(FR\) ou de talão de venda \(TV\)/);
    assert.match(blocked, /\/documents\/invoices\/create\?type=FR/);
    assert.doesNotMatch(
        blocked,
        /Abrir caixa|pos-opening-float|Ver ligação AGT/,
    );
    const busy = await screen({
        open_session: {
            opened_at: '2026-03-01T10:00:00Z',
            opened_by_name: 'Juliana',
        },
    });
    assert.match(busy, /Todas as caixas estão em uso/);
    assert.match(busy, /Juliana/);
    assert.doesNotMatch(busy, /pos-opening-float|Preparar factura-recibo/);
    const ready = await screen({ has_series: true });
    assert.match(ready, /Abrir caixa/);
    assert.match(ready, /pos-opening-float/);
    assert.doesNotMatch(ready, /Sem série de venda/);
    assert.doesNotMatch(
        await screen({}, false),
        /Abrir caixa|pos-opening-float|Preparar factura-recibo/,
    );
});

test('the AGT monitor keeps the filter and page on each delivery link and distinguishes an empty attention list', async () => {
    const row = {
        public_id: 'abc',
        status: 'valid',
        status_label: 'Validada',
        document_no: 'FT T/24',
        customer_name: 'Loja Sul',
        gross_total: '400.15',
        currency_code: 'AOA',
        created_at: '2026-03-01T10:00:00Z',
    };
    const props = {
        guardrails: {
            raw_payloads_exposed: false,
            maximum_visible_records: 25,
        },
        permissions: { refresh: true },
        summary: { total: 26, valid: 26, attention: 0, active: 0 },
        selected: null,
        deviceStatus: null,
        submissions: {
            data: [row],
            total: 26,
            current_page: 2,
            from: 26,
            to: 26,
            last_page: 2,
            prev_page_url: '/agt/submissions?page=1',
            next_page_url: null,
        },
        filters: { status: 'valid', search: 'Loja' },
    };
    const screen = await render(
        'pages/Agt/Submissions/Index',
        props,
        '/agt/submissions?page=2',
    );
    assert.match(screen, /data-nav-row/);
    assert.match(
        screen,
        /status=valid.*?search=Loja.*?page=2.*?submission=abc|search=Loja.*?status=valid.*?page=2.*?submission=abc/,
    );
    assert.match(screen, /Loja Sul/);
    assert.match(screen, /400,15 Kz/);
    assert.doesNotMatch(screen, /Actualizar estados/);
    const empty = await render('pages/Agt/Submissions/Index', {
        ...props,
        filters: { status: 'attention', search: '' },
        submissions: { ...props.submissions, data: [], total: 0, last_page: 1 },
    });
    assert.match(empty, /Nenhuma entrega por rever/);
    assert.match(empty, /Ver todas as entregas/);
    assert.doesNotMatch(empty, /data-nav-row/);
});

test('billing shows the assigned free period before checkout and respects management and payment status', async () => {
    const plan = {
        public_id: 'basic',
        name: 'Plano base',
        amount_minor: 1500000,
        currency_code: 'AOA',
        interval: 'monthly',
        interval_label: 'Mensal',
        months: 1,
        period_label: 'por mês',
        monthly_equivalent_minor: 1500000,
        saving_percentage: null,
    };
    const props = {
        auth: {
            ...shared.auth,
            user: { ...shared.auth.user, two_factor_enabled: true },
        },
        plans: [plan],
        documentPacks: [],
        packages: [
            {
                public_id: 'base',
                name: 'Plano base',
                summary: 'Uma empresa',
                features: ['Facturas'],
                trial_days: 0,
                is_featured: true,
                plans: [
                    plan,
                    {
                        ...plan,
                        public_id: 'annual',
                        interval: 'annual',
                        months: 12,
                        interval_label: 'Anual',
                        saving_percentage: 10,
                    },
                ],
            },
        ],
        canManage: true,
        subscription: null,
        activePayment: null,
        charges: [],
        gateway: { available: false },
        assignedCoupons: [{ code: 'DEMO-SAMPLE', days: 90 }],
    };
    const billing = (data) =>
        render('pages/Billing/Show', data, '/settings/billing', 1440);
    const screen = (await billing(props)).replace(/\s+/g, ' ');
    assert.match(screen, /Tem um código de 90 dias grátis\./);
    assert.match(screen, /Pagamentos temporariamente indisponíveis/);
    assert.match(screen, /role="radiogroup"/);
    assert.match(screen, /Mensal/);
    assert.match(screen, /Anual/);
    assert.match(screen, /15 000/);
    assert.match(screen, /Escolher plano/);
    assert.doesNotMatch(screen, /Tentar novamente/);
    const viewer = await billing({
        ...props,
        canManage: false,
        assignedCoupons: [],
        gateway: {
            available: true,
            provider: 'WiPay',
            method: 'Online',
            environment: 'sandbox',
        },
    });
    assert.match(viewer, /Só o dono ou um administrador/);
    assert.match(viewer, /Ambiente de testes/);
    assert.doesNotMatch(
        viewer,
        /Tem um código de |Pagamentos temporariamente indisponíveis/,
    );
});

test('billing separates trial, expired and active terms from prices for a new purchase', async () => {
    const plan = {
        public_id: 'basic-month',
        name: 'Essencial',
        interval: 'monthly',
        interval_label: 'Mensal',
        amount_minor: 450000,
        monthly_document_limit: 100,
        features: ['Facturação'],
        currency_code: 'AOA',
    };
    const planYear = {
        ...plan,
        public_id: 'basic-year',
        amount_minor: 4500000,
        interval: 'annual',
        interval_label: 'Anual',
    };
    const subscription = {
        status: 'active',
        status_label: 'Activa',
        plan: { ...planYear, amount_minor: 8765400 },
        period_started_at: '2026-01-03T00:00:00+01:00',
        period_ends_at: '2027-01-03T00:00:00+01:00',
    };
    const props = {
        canManage: true,
        auth: {
            ...shared.auth,
            user: { ...shared.auth.user, two_factor_enabled: true },
        },
        gateway: { available: false },
        plans: [plan, planYear],
        packages: [],
        activePayment: null,
        subscription,
        documentPacks: [],
        assignedCoupons: [],
        charges: [
            {
                public_id: 'zero-charge',
                plan_name: plan.name,
                status: 'paid',
                status_label: 'Paga',
                amount_minor: 0,
                currency_code: 'AOA',
                extra_documents: null,
                created_at: '2026-01-02T23:15:00Z',
                paid_at: '2026-01-02T23:15:00Z',
                coupon: {
                    code: 'CORTESIA',
                    list_amount_minor: 450000,
                    discount_minor: 450000,
                },
                reference: null,
                payment: null,
            },
        ],
    };
    let active;
    const show = async (data, inspect) =>
        (
            await render(
                'pages/Billing/Show',
                { ...props, ...data },
                '/settings/billing',
                390,
                inspect,
            )
        ).replace(/\s+/g, ' ');
    const current = await show(
        { subscriptionAccess: { status: 'active', features: {} } },
        (state) => {
            active = state;
        },
    );
    assert.match(current, /Plano actual/);
    assert.doesNotMatch(current, /87 654/);
    assert.match(current, /Grátis com código/);
    assert.match(current, /title="Grátis"/);
    assert.match(current, /CORTESIA/);
    assert.match(current, /0 Kz/);
    assert.match(current, /zero-charge/);
    assert.match(current, /Usar código/);
    assert.equal(active.canChoose(planYear), true);
    assert.equal(active.canChoose(plan), false);
    assert.equal(active.currentOffer.value.plan.public_id, 'basic-year');
    const trial = await show({
        subscription: null,
        subscriptionAccess: {
            status: 'trial',
            trial_ends_at: '2027-01-03T00:00:00+01:00',
            features: {},
        },
    });
    assert.match(trial, /Período de experiência/);
    assert.doesNotMatch(trial, /Plano actual|Última assinatura|Ver planos/);
    const expired = await show({
        subscription: {
            ...subscription,
            status: 'expired',
            status_label: 'Período expirado',
        },
        subscriptionAccess: { status: 'expired', features: {} },
    });
    assert.match(expired, /Última assinatura/);
    assert.match(expired, /Período expirado/);
    assert.doesNotMatch(
        expired,
        /Plano actual|Renovar este plano|Pagamento indisponível/,
    );
    const protectedScreen = await show({ auth: shared.auth });
    assert.match(protectedScreen, /Configurar segurança/);
    assert.doesNotMatch(protectedScreen, /class="quick-renew/);
});

test('billing only reads payment status and only announces a matching settled charge', async (t) => {
    const { router } = await server.ssrLoadModule('@inertiajs/vue3');
    const reloads = [];
    t.mock.method(router, 'reload', (options) => reloads.push(options));
    const payment = {
        public_id: 'payment_demo',
        amount_minor: 1750000,
        currency_code: 'AOA',
        status: 'pending',
        status_label: 'A aguardar confirmação',
        can_resume: true,
    };
    const props = {
        plans: [],
        packages: [],
        subscription: null,
        charges: [],
        activePayment: payment,
        documentPacks: [],
        gateway: { available: true, environment: 'production' },
        canManage: true,
        auth: {
            ...shared.auth,
            user: { ...shared.auth.user, two_factor_enabled: true },
        },
    };
    let state;
    await render(
        'pages/Billing/Show',
        props,
        '/settings/billing',
        375,
        (controls) => {
            state = controls;
        },
    );
    assert.equal(state.canStartCheckout.value, false);
    assert.match(state.checkoutBlockedReason.value, /pagamento em curso/);
    state.openCheckout(
        { public_id: 'another-plan', amount_minor: 1750000 },
        1,
        { currentTarget: null },
    );
    assert.equal(state.selectedPlan.value, null);
    const resumes = [];
    state.resumeForm.post = (...args) => resumes.push(args);
    state.checkPayment();
    state.checkPayment();
    state.resumePayment();
    assert.equal(reloads.length, 1);
    assert.ok(reloads[0].only.includes('activePayment'));
    assert.ok(reloads[0].only.includes('charges'));
    assert.equal(resumes.length, 0);
    reloads[0].onSuccess();
    reloads[0].onFinish();
    assert.match(state.paymentMessage.value, /consultado.*Luanda/);
    assert.equal(state.checkingPayment.value, false);
    state.checkPayment();
    reloads[1].onNetworkError();
    reloads[1].onFinish();
    assert.match(state.paymentMessage.value, /Não foi possível consultar/);
    assert.equal(resumes.length, 0);
    state.resumePayment();
    resumes[0][1].onHttpException({
        status: 423,
        data: { code: 'confirm_password' },
    });
    state.finish(true);
    assert.equal(resumes.length, 1);

    const settled = async (id, status, paymentStatus) =>
        render(
            'pages/Billing/Show',
            {
                ...props,
                activePayment: null,
                charges: [
                    {
                        ...payment,
                        public_id: 'charge_demo',
                        created_at: '2026-12-31T12:00:00Z',
                        plan_name: 'Avançado',
                        status,
                        payment: { ...payment, status: paymentStatus },
                    },
                ],
            },
            '/settings/billing',
            375,
            (controls) => {
                controls.lastPaymentId.value = id;
            },
        );
    assert.match(
        await settled('payment_demo', 'paid', 'paid'),
        /Pagamento confirmado/,
    );
    assert.doesNotMatch(
        await settled('payment_other', 'paid', 'paid'),
        /Pagamento confirmado/,
    );
    assert.doesNotMatch(
        await settled('payment_demo', 'pending', 'paid'),
        /Pagamento confirmado/,
    );
    const rejected = await settled('payment_demo', 'failed', 'rejected');
    assert.match(rejected, /Pagamento recusado pela WiPay/);
    assert.match(rejected, /Se houve débito, não volte a pagar/);
});

test('checkout identity sends only the password to Fortify and requires a successful confirmation', async (t) => {
    const { http } = await server.ssrLoadModule('@inertiajs/vue3');
    const calls = [];
    const results = [];
    let response;
    let state;
    const html = await render(
        'components/billing/CheckoutPassword',
        { onFinish: (confirmed) => results.push(confirmed) },
        '/settings/billing',
        360,
        (controls) => {
            state = controls;
        },
    );
    assert.match(html, /autocomplete="current-password"/);
    assert.doesNotMatch(html, /customer_phone|Continuar na WiPay|coupon_code/);
    const input = { value: '' };
    state.form.value = {
        reset: () => {
            input.value = '';
        },
        querySelector: () => ({ focus() {} }),
    };
    t.mock.method(globalThis, 'FormData', function () {
        return { get: (name) => (name === 'password' ? input.value : null) };
    });
    t.mock.method(http.getClient(), 'request', async (request) => {
        calls.push(request.url);
        assert.equal(input.value, '');
        assert.equal(request.method, 'post');
        assert.deepEqual(JSON.parse(request.data), { password: 'fictional' });

        return { ...response, headers: {} };
    });

    response = {
        status: 422,
        data: JSON.stringify({ errors: { password: ['Inválida'] } }),
    };
    input.value = 'fictional';
    await state.confirm();
    assert.equal(state.request.errors.password, 'Inválida');
    response = { status: 429, data: '{}' };
    input.value = 'fictional';
    await state.confirm();
    assert.match(state.request.errors.password, /Demasiadas tentativas/);
    assert.deepEqual(results, []);
    response = { status: 201, data: '""' };
    input.value = 'fictional';
    await Promise.all([state.confirm(), state.confirm()]);
    assert.deepEqual(results, [true]);
    assert.deepEqual(calls, Array(3).fill('/user/confirm-password'));
    assert.equal(state.request.data().password, '');
});

test('checkout keeps the company, plan period, quote and phone on password challenge without auto-submission', async () => {
    let state;
    const plan = {
        name: 'Avançado',
        public_id: 'advanced-annual',
        establishment_count: 2,
        price_revision: 'reviewed-annual',
        unit_amount_minor: 4500000,
        interval_label: 'Anual',
        amount_minor: 9000000,
        currency_code: 'AOA',
        monthly_document_limit: null,
    };
    await render(
        'components/billing/PlanCheckout',
        {
            currentWorkspace: {
                ...shared.currentWorkspace,
                public_id: 'company-a',
            },
            plan,
            level: 2,
            assignedCoupons: [],
            activePlan: plan,
            gateway: { available: true, maximum_amount_minor: 10000000 },
        },
        '/settings/billing',
        390,
        (controls) => {
            state = controls;
        },
    );
    const submissions = [];
    state.checkoutForm.post = (url, options) => {
        submissions.push({ url, options, data: state.checkoutForm.data() });
    };
    state.applied.value = {
        code: 'OFERTA',
        free_days: 0,
        amount_minor: 8100000,
        discount_minor: 900000,
        list_amount_minor: 9000000,
    };
    state.checkoutForm.customer_phone = '+244 900 000 000';
    state.submit();
    const { options } = submissions[0];
    assert.equal(options.headers['X-Billing-Confirmation'], 'inline');
    assert.equal(
        options.onHttpException({ status: 423, data: { code: 'other' } }),
        undefined,
    );
    assert.equal(state.required.value, false);
    const challenge = { status: 423, data: { code: 'confirm_password' } };
    assert.equal(options.onHttpException(challenge), false);
    assert.equal(state.required.value, true);
    state.submit();
    state.finish(false);
    assert.equal(state.verified.value, false);
    assert.equal(submissions.length, 1);
    state.submit();
    submissions[1].options.onHttpException(challenge);
    state.finish(true);
    assert.equal(state.verified.value, true);
    assert.equal(state.required.value, false);
    assert.equal(submissions.length, 2);
    assert.equal(state.amount.value, 8100000);
    state.submit();
    assert.equal(submissions.length, 3);
    assert.deepEqual(submissions[2].data, {
        workspace_public_id: 'company-a',
        plan_public_id: 'advanced-annual',
        price_revision: 'reviewed-annual',
        reviewed_amount_minor: 8100000,
        customer_phone: '900000000',
        coupon_code: 'OFERTA',
    });
    assert.deepEqual(submissions[0].data, submissions[2].data);
});

test('plan confirmation never pays on an unchecked code, invalid phone or a free period', async () => {
    const plan = {
        name: 'Negócio',
        public_id: 'negocio',
        interval_label: 'Mensal',
        amount_minor: 950000,
        currency_code: 'AOA',
        monthly_document_limit: 500,
    };
    const checkout = async (available, activePlan = null) => {
        let state;
        await render(
            'components/billing/PlanCheckout',
            {
                plan,
                level: 1,
                assignedCoupons: [],
                activePlan,
                gateway: { available, maximum_amount_minor: 10000000 },
            },
            '/settings/billing',
            390,
            (controls) => {
                state = controls;
            },
        );
        const submissions = [];
        state.checkoutForm.post = (url) =>
            submissions.push({
                url,
                phone: state.checkoutForm.customer_phone,
                code: state.checkoutForm.coupon_code,
            });

        return { state, submissions };
    };
    const freeQuote = {
        code: 'ACESSO',
        amount_minor: 0,
        free_days: 90,
        list_amount_minor: 950000,
        discount_minor: 950000,
    };
    const { state, submissions } = await checkout(true);
    state.submit();
    assert.match(state.checkoutForm.errors.customer_phone, /9 algarismos/);
    state.checkoutForm.customer_phone = '+244 900 000 000';
    state.couponRequest.coupon_code = 'ACESSO';
    state.couponRequest.submit = async () => freeQuote;
    state.submit();
    await Promise.resolve();
    assert.equal(submissions.length, 0);
    assert.equal(state.amount.value, 0);
    assert.equal(state.checkoutForm.customer_phone, '');
    state.submit();
    assert.deepEqual(submissions, [
        { url: '/settings/billing/coupon/redeem', phone: '', code: 'ACESSO' },
    ]);
    const paid = await checkout(true);
    assert.match(paid.state.timing.value, /quando a WiPay confirmar/);
    paid.state.checkoutForm.customer_phone = '+244 900 000 000';
    paid.state.couponRequest.submit = async () => ({
        ...freeQuote,
        code: 'OFERTA',
        free_days: 0,
        amount_minor: 760000,
        discount_minor: 190000,
    });
    await paid.state.applyCode('OFERTA');
    assert.equal(paid.state.amount.value, 760000);
    assert.equal(paid.submissions.length, 0);
    paid.state.submit();
    assert.deepEqual(paid.submissions, [
        {
            url: '/settings/billing/checkout',
            phone: '900000000',
            code: 'OFERTA',
        },
    ]);
    const blocked = await checkout(false);
    blocked.state.applied.value = {
        ...freeQuote,
        free_days: 0,
        amount_minor: 760000,
        discount_minor: 190000,
    };
    blocked.state.submit();
    assert.equal(blocked.submissions.length, 0);
    assert.match(blocked.state.blocked.value, /requer um pagamento/);
    const other = await checkout(true, {
        ...plan,
        public_id: 'negocio-annual',
        interval_label: 'Anual',
    });
    const renewal = await checkout(true, plan);
    assert.match(renewal.state.timing.value, /prolonga o período actual/);
    assert.match(other.state.timing.value, /Os dias restantes não passam/);
    other.state.applied.value = freeQuote;
    other.state.submit();
    assert.equal(other.submissions.length, 0);
    assert.match(other.state.blocked.value, /plano actual/);
});

test('decimal inputs show local prices and preserve exact typed values for validation', async () => {
    const { canonicalDecimal, parseScaled, displayDecimal } =
        await server.ssrLoadModule('/resources/js/lib/decimal.ts');

    for (const raw of [
        '9 800,50',
        '9\u00a0800,50',
        '9\u202f800,50',
        '9800.50',
    ]) {
        assert.equal(canonicalDecimal(raw), '9800.50');
        assert.equal(parseScaled(canonicalDecimal(raw), 2), 980050n);
    }

    assert.equal(displayDecimal('1.000', 3), '1');
    assert.equal(displayDecimal('0.0350', 4), '0,035');
    assert.equal(displayDecimal('5', 2, true), '5,00');
    assert.equal(
        displayDecimal('99999999999999999.99', 2, true).replace(/\s/g, ''),
        '99999999999999999,99',
    );

    for (const bad of ['1,999', '5E3', '4.3.2', 'abc', '', '00.32', '1,']) {
        assert.equal(parseScaled(canonicalDecimal(bad), 2), null);
        assert.equal(displayDecimal(bad, 2, true), bad);
    }

    const { default: DecimalInput } = await server.ssrLoadModule(
        '/resources/js/components/DecimalInput.vue',
    );
    const html = await renderToString(
        h(DecimalInput, {
            modelValue: '4999.20',
            fixed: true,
            scale: 2,
            'aria-label': 'Preço',
        }),
    );
    assert.match(html, /inputmode="decimal"/);
    assert.match(html, /aria-label="Preço"/);
    assert.match(html, /value="4\s999,20"/);
});

test('count controls expose range, labels and preserve malformed pastes for correction', async () => {
    const { countValue } = await server.ssrLoadModule(
        '/resources/js/lib/decimal.ts',
    );
    assert.equal(countValue('', 365), null);
    assert.equal(countValue('0', 365), 0);
    assert.equal(countValue('005', 365), 5);
    assert.equal(countValue('365', 365), 365);

    for (const input of ['366', '-1', '1,5', '1e2', '3 dias', '1.000']) {
        assert.equal(countValue(input, 365), input);
    }

    const { default: CountInput } = await server.ssrLoadModule(
        '/resources/js/components/CountInput.vue',
    );
    const html = await renderToString(
        h(CountInput, {
            modelValue: 365,
            label: 'prazo',
            max: 365,
            id: 'terms',
        }),
    );
    assert.match(html, /id="terms"/);
    assert.match(html, /role="spinbutton"/);
    assert.match(html, /aria-valuenow="365"/);
    assert.match(html, /aria-valuemax="365"/);
    assert.match(html, /aria-label="Diminuir prazo"/);
    assert.match(html, /<button[^>]+disabled[^>]+aria-label="Aumentar prazo"/);
});

test('SAF-T only offers the file reviewed and keeps a blocked file unavailable', async () => {
    const props = {
        today: '2027-01-03',
        hasTestDocuments: false,
        summary: {
            period: {
                environment: 'production',
                from: '2026-12-01',
                to: '2026-12-30',
                establishment: null,
                scope_label: 'Todas',
            },
            counts: {
                sales_invoices: 5,
                working_documents: 2,
                payments: 3,
                customers: 4,
                products: 2,
            },
            readiness: [
                {
                    key: 'producer',
                    label: 'Produtor',
                    detail: 'A confirmar',
                    ready: false,
                    blocking: false,
                },
            ],
            ready: false,
            exportable: true,
        },
        schema: { version: '1.01_01', namespace: '', scope: 'Facturação' },
        establishments: [
            { value: '', label: 'Todos' },
            { value: 'exemplo', label: 'Sede' },
        ],
    };
    let controls;
    const html = await render(
        'pages/Saft/Index',
        props,
        '/saft',
        1024,
        (state) => (controls = state),
    );
    assert.match(html, /Descarregar para conferência/);
    assert.doesNotMatch(html, /saft-environment/);
    assert.match(controls.downloadUrl.value, /environment=production/);
    controls.environment.value = 'homologation';
    assert.equal(controls.downloadUrl.value, null);
    controls.resetFilters();
    assert.equal(controls.environment.value, 'production');
    assert.match(html, /Pedir apoio/);
    const certified = await render(
        'pages/Saft/Index',
        {
            ...props,
            summary: {
                ...props.summary,
                ready: true,
                readiness: [
                    {
                        key: 'producer',
                        label: 'Produtor',
                        detail: 'VAP SOLUÇÕES, LDA · NIF 5001050788',
                        ready: true,
                        blocking: false,
                    },
                    {
                        key: 'validation',
                        label: 'Certificação de facturação electrónica',
                        detail: 'Certificado FE/419/AGT/2026. O campo 1.15 do XML contém 0.',
                        ready: true,
                        blocking: false,
                    },
                ],
            },
        },
        '/saft',
        390,
    );
    assert.match(certified, /Pronto para descarregar/);
    assert.match(certified, /NIF 5001050788/);
    assert.match(certified, /FE\/419\/AGT\/2026/);
    assert.match(certified, /campo 1\.15/);
    assert.match(certified, /Descarregar SAF-T \(AO\)/);
    assert.match(certified, /não envia (?:o ficheiro|dados) à AGT/i);
    assert.match(certified, /Tenho de entregar este ficheiro à AGT\?/);
    assert.match(certified, /já emite facturas electrónicas/);
    assert.match(certified, /Regime Geral ou Simplificado do IVA/);
    assert.match(certified, /dispensa a entrega do SAF-T de facturação/);
    assert.match(certified, /não substitui a comunicação electrónica/i);
    assert.match(certified, /href="\/agt\/submissions"/);
    assert.match(certified, /períodos anteriores à adesão/);
    assert.match(certified, /contabilidade e inventário/);
    assert.doesNotMatch(
        certified,
        /Pedir apoio|Com avisos|para entrega oficial|Pronto para submissão|testes de homologação|obrigação de submissão/,
    );
    assert.match(controls.downloadUrl.value, /from=2026-12-01&to=2026-12-30/);
    controls.setPeriod('2026-12-31', '2027-01-01');
    assert.match(controls.problem.value, /mesmo ano/);
    assert.equal(controls.downloadUrl.value, null);
    controls.setPeriod('2026-12-01', '2026-12-03');
    assert.equal(controls.problem.value, '');
    assert.equal(controls.downloadUrl.value, null);
    controls.resetFilters();
    controls.establishment.value = 'exemplo';
    assert.equal(controls.downloadUrl.value, null);
    controls.resetFilters();
    assert.match(controls.downloadUrl.value, /from=2026-12-01&to=2026-12-30/);
    const blocked = await render(
        'pages/Saft/Index',
        { ...props, summary: { ...props.summary, exportable: false } },
        '/saft',
    );
    assert.match(blocked, /Exportação bloqueada/);
    assert.doesNotMatch(blocked, /Descarregar para conferência|href="\/saft\//);
    const preview = await render(
        'pages/Saft/Index',
        {
            ...props,
            hasTestDocuments: true,
            summary: {
                ...props.summary,
                ready: true,
                period: { ...props.summary.period, environment: 'homologation', establishment: 'exemplo' },
            },
        },
        '/saft',
        390,
        (state) => (controls = state),
    );
    assert.match(preview, /saft-environment/);
    assert.match(preview, /Não utilize este ficheiro para entrega oficial/);
    assert.match(preview, /Descarregar ficheiro de testes/);
    assert.match(preview, /Nunca entregue o ficheiro de testes à AGT/);
    assert.doesNotMatch(preview, /dispensa a entrega|Regime Geral ou Simplificado/);
    assert.match(controls.downloadUrl.value, /environment=homologation/);
    assert.match(controls.downloadUrl.value, /establishment=exemplo/);
    controls.environment.value = 'production';
    assert.equal(controls.downloadUrl.value, null);
});

test('quick periods stay within the fiscal year and calculate February in a leap year', async () => {
    let periods;
    await render(
        'components/PeriodShortcuts',
        {
            today: '2028-03-01',
            start: '2028-02-01',
            end: '2028-02-29',
            fiscalYear: true,
        },
        '/saft',
        320,
        (state) => (periods = state.periods),
    );
    assert.deepEqual(
        periods.value.map(({ start, end }) => [start, end]),
        [
            ['2028-03-01', '2028-03-01'],
            ['2028-02-01', '2028-02-29'],
            ['2028-01-01', '2028-03-01'],
        ],
    );
    await render(
        'components/PeriodShortcuts',
        { today: '2027-01-04', start: null, end: null, fiscalYear: true },
        '/saft',
        320,
        (state) => (periods = state.periods),
    );
    assert.equal(periods.value.length, 2);
    assert.equal(periods.value[1].start, '2026-12-01');
});

test('analytics shares unboxed empty states, keeps real comparisons and offers a wider period once', async () => {
    const summary = {
        billed_minor: 0,
        credited_minor: 0,
        paid_minor: 0,
        outstanding_minor: 0,
        overdue_minor: 0,
        overdue_count: 0,
        document_count: 0,
        tax_minor: 0,
        net_minor: 0,
    };
    const period = {
        key: 'this_month',
        label: 'Este mês',
        comparison_label: 'Mês anterior',
        start: '2026-12-01',
        end: '2026-12-30',
    };
    const periods = [
        { value: 'this_month', label: 'Este mês' },
        { value: 'last_12_months', label: 'Últimos 12 meses' },
    ];
    const props = {
        summary,
        period,
        periods,
        previousSummary: summary,
        trend: [
            { label: '1', value: 0, comparison: 0 },
            { label: '2', value: 0, comparison: 0 },
        ],
        topCustomers: [],
        typeMix: [],
        currencyCode: 'AOA',
        operations: {
            submissions_total: 0,
            submissions_accepted: 0,
            submissions_pending: 0,
            submissions_failed: 0,
            acceptance_rate: null,
            median_seconds_to_settle: null,
            drafts_open: 0,
            active_customers: 0,
            tracked_items: 0,
            stock_value_minor: 0,
            stock_low_count: 0,
        },
    };

    for (const width of [375, 1280]) {
        const page = await render(
            'pages/Analytics/Index',
            props,
            '/analises',
            width,
        );
        assert.equal(page.match(/data-empty-state="panel"/g)?.length, 1);
        assert.equal(page.match(/data-empty-state="inline"/g)?.length, 3);
        assert.equal(page.match(/Ver os últimos 12 meses/g)?.length, 1);
        assert.match(page, /Nenhum documento emitido neste período/);
        assert.doesNotMatch(
            page,
            /Sem dados para este período|Ver tabela|data-empty-state="[^"]+"[^>]*(?:bg-|border-dashed)/,
        );
    }

    const widest = await render(
        'pages/Analytics/Index',
        { ...props, period: { ...period, key: 'last_12_months' } },
        '/analises',
        375,
    );
    assert.doesNotMatch(widest, /Ver os últimos 12 meses/);
    const comparison = await render(
        'pages/Analytics/Index',
        {
            ...props,
            previousSummary: {
                ...summary,
                document_count: 1,
                billed_minor: 500,
            },
            trend: [{ label: '1', value: 0, comparison: 500 }, props.trend[1]],
        },
        '/analises',
        1280,
    );
    assert.match(comparison, /Ver tabela/);
    assert.doesNotMatch(comparison, /Nenhum documento emitido neste período/);
});

test('shared page, panel and inline states have readable titles and decorative artwork without a grey or dashed box', async () => {
    for (const size of ['page', 'panel', 'inline']) {
        const html = await render('components/EmptyState', {
            size,
            title: 'Sem documentos guardados',
            description: 'Experimente outro período.',
        });
        assert.ok(html.includes('data-empty-state="' + size + '"'));
        assert.match(html, /Sem documentos guardados/);
        assert.match(html, /Experimente outro período/);
        assert.match(html, /aria-hidden="true"/);
        assert.doesNotMatch(
            html,
            /border-dashed|bg-\[var\(--ui-(wash|well)\)\]/,
        );
        assert.equal(html.includes('empty-papers'), size !== 'inline');
    }
});

test('empty registers have an illustrated next step and filter misses stay compact', async () => {
    const { default: EmptyState } = await server.ssrLoadModule(
        '/resources/js/components/EmptyState.vue',
    );
    const { Plus } = await server.ssrLoadModule('@lucide/vue');

    for (const illustration of [
        'calendar',
        'truck',
        'book',
        'box',
        'receipt',
        'bell',
        undefined,
    ]) {
        const html = await renderToString(
            h(
                EmptyState,
                {
                    illustration,
                    icon: Plus,
                    title: 'Ainda vazio',
                    description: 'Experimente outro filtro.',
                },
                () => h('button', 'Ver tudo'),
            ),
        );
        assert.equal(html.includes('register-art'), !!illustration);
        assert.match(html, /Ainda vazio/);
        assert.match(html, /Ver tudo/);
        assert.match(html, /aria-hidden="true"/);
    }
});

test('security prioritises the missing second factor or registered device and gives notifications and sessions their own address', async () => {
    const props = {
        workSessionPreference: {
            minutes: 90,
            min_minutes: 15,
            max_minutes: 240,
            enabled: true,
        },
        passkeys: [],
        socialConnections: { google: false },
        notificationTopics: [
            {
                value: 'vat',
                label: 'Regime de IVA',
                description: 'Verificar o regime',
                database: true,
                mail: false,
            },
        ],
        sessions: [
            {
                id: 'one',
                browser: 'Chrome',
                platform: 'iOS',
                ip_address: null,
                last_active_at: null,
                is_current: true,
            },
        ],
        issuingVerification: { required: true, can_change: false },
        twoFactor: {
            enabled: false,
            confirmed: false,
            required_for_role: true,
        },
    };
    const screen = (url = '', current = props) =>
        render(
            'pages/Settings/Security',
            current,
            '/settings/security' + url,
            1440,
        );
    const first = await screen();
    assert.match(first, /Activar MFA/);
    assert.doesNotMatch(first, /Continuar na Ligação AGT/);
    const setupProps = {
        ...props,
        currentWorkspace: {
            ...shared.currentWorkspace,
            legal_entity: { status: 'configured', agt: { verified: false } },
        },
        twoFactor: { enabled: true, confirmed: true, required_for_role: true },
    };
    const afterMfa = await screen('', setupProps);
    assert.match(afterMfa, /Continuar na Ligação AGT/);

    for (const override of [
        {
            currentWorkspace: {
                ...setupProps.currentWorkspace,
                role: 'accountant',
            },
        },
        {
            currentWorkspace: {
                ...setupProps.currentWorkspace,
                legal_entity: { status: 'configured', agt: { verified: true } },
            },
        },
        { twoFactor: { ...props.twoFactor, confirmed: false } },
    ]) {
        assert.doesNotMatch(
            await screen('', { ...setupProps, ...override }),
            /Continuar na Ligação AGT/,
        );
    }

    assert.ok(first.indexOf('Activar MFA') < first.indexOf('id="passkeys"'));
    assert.doesNotMatch(first, /Regime de IVA na aplicação|Sessões abertas/);
    assert.match(first, /href="\/settings\/security\?area=notificacoes"/);
    const ready = await screen('?area=other', {
        ...props,
        twoFactor: { enabled: true, confirmed: true, required_for_role: true },
    });
    assert.ok(
        ready.indexOf('id="passkeys"') <
            ready.indexOf('Mostrar códigos de recuperação'),
    );
    const devices = await screen('?area=sessoes');
    assert.match(devices, /1 hora e 30 min/);
    assert.match(devices, /Este dispositivo/);
    assert.doesNotMatch(devices, /Activar MFA|Guardar preferências/);
    const notifications = await screen('?area=notificacoes');
    assert.match(notifications, /Regime de IVA na aplicação/);
    assert.match(notifications, /Regime de IVA por email/);
    assert.match(notifications, /Guardar preferências/);
    assert.doesNotMatch(
        notifications,
        /id="passkeys"|Activar MFA|Sessões abertas/,
    );
});

test('the guide shows the full next chapter, an accessible search and direct purchase help', async () => {
    const chapters = Array.from({ length: 6 }, (_, i) => ({
        id: i === 5 ? 'caixa-agt' : 'part-' + i,
        category: 'Primeiros passos',
        title: 'Este título continua até ao capítulo ' + i,
        summary: 'Resumo do capítulo ' + i,
        minutes: 3,
        steps: [],
        checklist: [],
        tip: '',
        question: '',
        answer: '',
        related: [],
    }));
    const html = await render(
        'pages/Help/Guide',
        {
            guide: {
                edition: '1',
                quick_start: '/primeiros.pdf',
                updated_at: '2026',
                title: 'Guia de utilização',
                subtitle: 'Guia',
                chapters,
                categories: { 'Primeiros passos': 'Como começar' },
                popular: [{ label: 'Importar despesas', chapter: 'caixa-agt' }],
            },
            selectedChapter: null,
            progressKey: 'guide-test',
        },
        '/ajuda/guia',
        1440,
    );
    assert.match(html, /Procurar no guia/);
    assert.match(html, /href="\/ajuda\/guia\?chapter=caixa-agt"/);
    assert.match(html, /Importar despesas/);
    assert.match(html, /Resumo do capítulo 5/);
    assert.match(html, /18 min/);
    assert.match(html, /aria-valuenow="0"/);
    assert.doesNotMatch(html, /truncate[^>]*>[^<]*Começar/);
});
test('theme previews keep their accessible names and light is selected by default', async () => {
    const html = await render('components/AppearancePicker');
    assert.equal((html.match(/aria-pressed="true"/g) ?? []).length, 1);
    assert.match(html, /aria-pressed="true"[^]*?Claro/);
    assert.doesNotMatch(html, /stroke-dasharray=/);
    assert.match(html, /<rect x="160" y="62" width="17"/);
    assert.match(html, /Escuro/);
    assert.match(html, /Sistema/);
});

test('the guide enlarges the illustration shown at each screen width', async () => {
    const chapter = {
        id: 'planos',
        title: 'Escolher e activar um plano',
        category: 'Primeiros passos',
        url: '/settings/billing',
        summary: 'Confirme o total antes de activar.',
        minutes: 4,
        steps: [],
        checklist: [],
        tip: '',
        question: '',
        answer: '',
        related: [],
        screenshots: [
            {
                src: '/brand/guide-activation.png',
                width: 1624,
                height: 760,
                mobile: {
                    src: '/brand/guide-phone-activation.png',
                    width: 1070,
                    height: 1180,
                },
                title: 'Confirmar a activação',
                caption: 'Confira a duração.',
                alt: 'Total de 0 Kz',
                instruction: 'Confirme a oferta.',
            },
        ],
    };
    const renderGuide = (width) =>
        render(
            'pages/Help/Guide',
            {
                guide: {
                    edition: '1',
                    asset_revision: '2',
                    quick_start: '/primeiros.pdf',
                    updated_at: '2026',
                    title: 'Guia de utilização',
                    subtitle: 'Guia',
                    chapters: [chapter],
                    categories: { 'Primeiros passos': 'Configurar a empresa' },
                    popular: [],
                },
                selectedChapter: chapter.id,
                progressKey: 'guide-test',
            },
            '/ajuda/guia?chapter=planos',
            width,
        );
    const html = await renderGuide();
    assert.match(html, /href="\/settings\/billing"/);
    assert.match(html, /href="\/brand\/guide-activation\.png\?v=2"/);
    assert.match(
        html,
        /<source media="\(max-width: 40rem\)" srcset="\/brand\/guide-phone-activation\.png\?v=2" width="1070" height="1180"/,
    );
    assert.match(
        html,
        /<img src="\/brand\/guide-activation\.png\?v=2" width="1624" height="760" alt="Total de 0 Kz"/,
    );

    for (const width of [390, 640]) {
        const mobile = await renderGuide(width);
        assert.match(
            mobile,
            /href="\/brand\/guide-phone-activation\.png\?v=2"/,
        );
        assert.doesNotMatch(
            mobile,
            /href="\/brand\/guide-activation\.png\?v=2"/,
        );
    }

    assert.match(
        await renderGuide(641),
        /href="\/brand\/guide-activation\.png\?v=2"/,
    );

    delete chapter.screenshots[0].mobile;
    const shared = await renderGuide(390);
    assert.match(shared, /href="\/brand\/guide-activation\.png\?v=2"/);
    assert.doesNotMatch(shared, /guide-phone-activation/);
});

test('purchase guidance only offers links available to that member', async () => {
    const chapter = {
        id: 'caixa-agt',
        title: 'Compras',
        summary: 'Como importar',
        category: 'Compras',
        url: '/agt/inbox',
        minutes: 3,
        steps: [],
        checklist: [],
        tip: '',
        question: '',
        answer: '',
        related: [],
    };
    const screen = async (role) => {
        const html = await render(
            'pages/Help/Guide',
            {
                guide: {
                    edition: '1',
                    quick_start: '/primeiros.pdf',
                    updated_at: '2026',
                    title: 'Guia',
                    subtitle: 'Guia',
                    chapters: [chapter],
                    categories: { Compras: 'Facturas' },
                    popular: [],
                },
                selectedChapter: 'caixa-agt',
                progressKey: 'demo',
                auth: {
                    ...shared.auth,
                    workspaces: [{ ...shared.auth.workspaces[0], role }],
                },
            },
            '/ajuda/guia?chapter=caixa-agt',
            1366,
        );

        return html.slice(html.indexOf('<article'), html.indexOf('</article>'));
    };
    const owner = await screen('owner');
    assert.match(owner, /href="\/agt\/inbox"/);
    const accountant = await screen('accountant');
    assert.match(accountant, /href="\/despesas"/);
    assert.match(accountant, /href="\/fornecedores"/);
    assert.doesNotMatch(accountant, /href="\/agt\/inbox"/);
    assert.doesNotMatch(
        await screen('operator'),
        /href="\/(agt\/inbox|despesas|fornecedores)"/,
    );
});

test('spreadsheet selection previews the matching source and separates AGT receipts from files', async () => {
    const props = {
        company: { legal_name: 'Kianda', tax_identification_number: null },
        selected: null,
        types: [
            {
                label: 'Clientes',
                value: 'customers',
                template_url: '/template.csv',
            },
        ],
        sources: [
            { label: 'Excel', value: 'excel' },
            { label: 'CSV', value: 'csv' },
            { label: 'Outra', value: 'other_application' },
        ],
        imports: [],
        permissions: { create: true },
        guardrails: {
            maximum_file_size_mb: 25,
            maximum_rows: 10000,
            accepted_extensions: ['.xlsx', '.xls', '.csv'],
            source_files_private: true,
            source_deleted_after_commit: true,
            mfa_enabled: true,
            saft_available: false,
        },
    };
    let setup;
    const html = await render(
        'pages/Imports/Index',
        props,
        '/imports',
        1240,
        (value) => {
            setup = value;
        },
    );
    assert.match(html, /href="\/agt\/inbox\?recebidas=1"/);
    assert.match(html, /Arraste o ficheiro/);
    const choose = (name) =>
        setup.chooseFile({
            target: {
                files: [new File(['sample'], name, { type: 'text/csv' })],
            },
        });
    choose('Pessoas.CSV');
    assert.equal(setup.uploadForm.source, 'csv');
    assert.equal(setup.fileIssue.value, '');
    choose('Produtos.xlsx');
    assert.equal(setup.uploadForm.source, 'excel');
    choose('Registo.pdf');
    assert.match(setup.fileIssue.value, /Escolha/);
    setup.uploadForm.source = 'other_application';
    choose('Pessoas.csv');
    assert.equal(setup.uploadForm.source, 'other_application');
    setup.chooseFile({ target: { files: [new File([], 'vazio.csv')] } });
    assert.match(setup.fileIssue.value, /vazio/);
    setup.removeFile();
    assert.equal(setup.fileIssue.value, '');
    assert.equal(setup.uploadForm.file, null);
    const accountant = await render(
        'pages/Imports/Index',
        {
            ...props,
            auth: {
                ...shared.auth,
                workspaces: [
                    { ...shared.auth.workspaces[0], role: 'accountant' },
                ],
            },
        },
        '/imports',
        1240,
    );
    assert.doesNotMatch(accountant, /recebidas=1/);
});

test('closing a register dialog protects its edits and a new record never reuses saved values', async () => {
    let editor;
    await render(
        'pages/Establishments/Index',
        { establishments: [], provinces: [], canManage: true,
            siteBilling: { ...shared.siteBilling, active: 0, can_activate: true } },
        '/estabelecimentos',
        1200,
        (state) => {
            editor = state;
        },
    );
    editor.openCreate();
    const empty = editor.form.data();
    editor.form.code = 'FIL1';
    editor.form.name = 'Filial';
    editor.form.address_line = 'Rua do Comércio';
    editor.form.province_code = 'LDA';
    editor.form.defaults();
    editor.dialogOpen.value = false;
    editor.openCreate();
    assert.deepEqual(editor.form.data(), empty);
    assert.equal(editor.form.isDirty, false);
    editor.form.processing = true;
    await editor.closeDialog();
    assert.equal(editor.dialogOpen.value, true);
    editor.form.processing = false;
    await editor.closeDialog();
    assert.equal(editor.dialogOpen.value, false);
    editor.openEdit({ ...empty, name: 'Sede', is_head_office: true });
    assert.equal(editor.form.name, 'Sede');
    assert.equal(editor.form.isDirty, false);
    editor.form.name = 'Sede provisória';
    editor.form.isDirty = true;
    const keep = editor.closeDialog();
    assert.equal(
        editor.confirmation.pending.value.cancelLabel,
        'Continuar a editar',
    );
    editor.confirmation.answer(false);
    await keep;
    assert.equal(editor.dialogOpen.value, true);
    assert.equal(editor.form.name, 'Sede provisória');
    const discard = editor.closeDialog();
    editor.confirmation.answer(true);
    await discard;
    assert.equal(editor.dialogOpen.value, false);
    editor.openCreate();
    assert.deepEqual(editor.form.data(), empty);
});

test('a fresh recurring profile never inherits a saved automatic issue setting, dates or lines', async () => {
    let editor;
    await render(
        'pages/Recurring/Index',
        {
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
            profiles: [],
            customers: [{ value: 'c1', label: 'Casa Sol' }],
            establishments: [{ value: 'e1', label: 'Loja' }],
            catalogueItems: [],
            frequencies: [],
            documentTypes: [],
            currencyCode: 'AOA',
        },
        '/avencas',
        1100,
        (state) => {
            editor = state;
        },
    );
    editor.openCreate();
    const empty = JSON.parse(JSON.stringify(editor.form.data()));
    Object.assign(editor.form, {
        name: 'Água',
        notes: 'Exemplo',
        auto_issue: true,
        starts_on: '2026-09-10',
        ends_on: '2026-10-10',
        customer_public_id: 'c2',
    });
    editor.form.lines[0].product_description = 'Assinatura';
    editor.form.defaults();
    editor.form.setError('name', 'Verifique o nome.');
    editor.dialogOpen.value = false;
    editor.openCreate();
    assert.equal(editor.form.auto_issue, false);
    assert.equal(editor.form.customer_public_id, 'c1');
    assert.equal(editor.form.lines[0].product_description, '');
    assert.deepEqual(editor.form.data(), empty);
    assert.equal(editor.form.hasErrors, false);
});

test('each establishment and register has one named actions menu and the empty registers give one first action', async () => {
    const office = {
        public_id: 'e-1',
        code: 'SEDE',
        name: 'Sede',
        address_line: 'Rua Nova, Luanda',
        municipality: 'Luanda',
        province_label: 'Luanda',
        province_code: 'LDA',
        is_head_office: true,
        is_active: true,
        series_count: 0,
        document_count: 0,
        stock_count: 0,
        can_delete: false,
    };
    const places = await render(
        'pages/Establishments/Index',
        {
            establishments: [office],
            provinces: [],
            canManage: true,
            canManageAgt: true,
        },
        '/estabelecimentos',
        1200,
    );
    assert.match(places, /Acções de Sede/);
    assert.match(places, /0 documentos emitidos/);
    assert.match(places, /Ver séries e pedidos/);
    assert.match(places, /estabelecimento=e-1/);
    const regular = await render(
        'pages/Establishments/Index',
        {
            establishments: [office],
            provinces: [],
            canManage: true,
            canManageAgt: false,
        },
        '/estabelecimentos',
        1200,
    );
    assert.doesNotMatch(regular, /Ver séries e pedidos|estabelecimento=e-1/);
    assert.doesNotMatch(places, /Luanda · Luanda|Sincronize as séries/);
    const tills = await render(
        'pages/Pos/Registers/Index',
        {
            registers: [
                {
                    public_id: 'r-1',
                    name: 'Balcão',
                    establishment: office,
                    is_active: true,
                    sessions_count: 0,
                    open_session: null,
                },
            ],
            establishments: [office],
            canManage: true,
        },
        '/ponto-de-venda/caixas',
        1200,
    );
    assert.match(tills, /Acções de Balcão/);
    const shifts = await render(
        'pages/Pos/Sessions/Index',
        {
            sessions: { data: [], links: [], total: 0, from: null, to: null },
            currencyCode: 'AOA',
            canManage: true,
        },
        '/ponto-de-venda/turnos',
        1200,
    );
    assert.match(shifts, /Ainda não há turnos/);
    const lists = await render(
        'pages/PriceLists/Index',
        { lists: [], selected: null, currencyCode: 'AOA', canManage: true },
        '/tabelas-de-precos',
        1200,
    );
    assert.match(lists, /Criar a primeira tabela/);
    assert.doesNotMatch(lists, /Nova tabela/);
});

async function priceEditor(count = 3, canManage = true, tables = 1) {
    const list = {
        public_id: 'table-1',
        name: 'Revenda',
        description: 'Preço acordado em lote',
        is_default: true,
        is_active: true,
        item_count: 1,
        customer_count: 0,
    };
    const rows = Array.from({ length: count }, (_, i) => ({
        catalogue_item: 'item-' + i,
        code: 'COD-' + i,
        name: i === 0 ? 'Café em grão' : i === 1 ? 'Café moído' : 'Arroz ' + i,
        unit_of_measure: 'UN',
        list_price_minor: i === 0 ? 105 : i === 1 ? 10000 : 3210,
        unit_price: i === 0 ? '1.05' : '',
        note: i === 0 ? 'Acordo vigente' : null,
    }));
    let editor;
    const html = await render(
        'pages/PriceLists/Index',
        {
            lists: Array.from({ length: tables }, (_, index) => ({
                ...list,
                public_id: 'table-' + (index + 1),
                name: index ? 'Revenda ' + (index + 1) : list.name,
            })),
            selected: { ...list, rows, customers: [] },
            currencyCode: 'AOA',
            canManage,
        },
        '/tabelas-de-precos',
        1440,
        (setup) => {
            editor = setup;
        },
    );

    return { html, editor };
}

test('list prices preview a local discount on matching articles with exact rounding and reversible edits', async () => {
    const { html, editor } = await priceEditor();
    assert.match(html, /Desconto sobre o catálogo/);
    assert.match(html, /Preço de Café em grão nesta tabela/);
    assert.equal(editor.hasChanges.value, false);
    editor.query.value = 'cafe';
    assert.equal(editor.visible.value.length, 2);

    for (const invalid of ['0', '101', '0.001', '1e2', '-10', '10,555']) {
        editor.bulkDiscount.value = invalid;
        editor.applyBulkDiscount();
        assert.equal(editor.hasChanges.value, false);
    }

    editor.bulkDiscount.value = '10,0';
    editor.applyBulkDiscount();
    assert.equal(editor.draft.value['item-0'], '0.95');
    assert.equal(editor.draft.value['item-1'], '90.00');
    assert.equal(editor.draft.value['item-2'], '');
    assert.equal(editor.changed.value.length, 2);
    editor.editPrice('item-1', '55.50');
    editor.undoDiscount();
    assert.equal(editor.draft.value['item-0'], '1.05');
    assert.equal(editor.draft.value['item-1'], '55.50');
    assert.equal(editor.changed.value.length, 1);
    editor.editPrice('item-1', '');
    assert.equal(editor.hasChanges.value, false);
    editor.editPrice('item-0', '');
    assert.equal(editor.canSave.value, true);
    assert.equal(editor.changed.value[0].catalogue_item, 'item-0');
    editor.editPrice('item-1', '0.00');
    assert.equal(editor.changed.value.length, 2);
    editor.editPrice('item-1', '111.555');
    assert.equal(editor.invalidRows.value.length, 1);
    assert.equal(editor.canSave.value, false);
    editor.editPrice('item-1', '1000000000.01');
    assert.equal(editor.canSave.value, false);
    editor.editPrice('item-1', '1000000000');
    assert.equal(editor.canSave.value, true);
});

test('large price lists change just the visible rows and never silently exceed the server batch limit', async () => {
    const { html, editor } = await priceEditor(512);
    assert.equal(editor.visible.value.length, 50);
    assert.equal(editor.matches.value.length, 512);
    assert.match(html, /Mostrar mais 50/);
    assert.doesNotMatch(html, /Preço de Arroz 511/);
    editor.bulkDiscount.value = '10.50';
    editor.applyBulkDiscount();
    assert.equal(editor.changed.value.length, 50);
    assert.equal(editor.draft.value['item-1'], '89.50');
    assert.equal(editor.draft.value['item-501'], '');
    editor.shown.value = 512;
    editor.bulkDiscount.value = '11.00';
    assert.equal(editor.canApply.value, false);
    editor.applyBulkDiscount();
    assert.equal(editor.changed.value.length, 50);
    editor.query.value = 'Arroz 511';
    editor.applyBulkDiscount();
    assert.equal(editor.changed.value.length, 51);
    assert.equal(editor.canSave.value, true);
});

test('a read-only price list has no discount, deletion or editable price controls', async () => {
    const { html, editor } = await priceEditor(3, false);
    assert.match(html, /1,05\s*Kz/);
    assert.doesNotMatch(
        html,
        /Desconto sobre o catálogo|Preço de Café em grão nesta tabela|Guardar preços|Remover tabela/,
    );
    editor.bulkDiscount.value = '10';
    assert.equal(editor.canApply.value, false);
    assert.equal(editor.canSave.value, false);
});

test('an invoice opened from a customer profile starts clean with the same terms and agreed prices as manual selection', async () => {
    const editor = await invoiceEditor({ initialCustomerId: 'customer-1' });
    assert.equal(editor.form.customer_public_id, 'customer-1');
    assert.equal(editor.form.customer.name, 'Cliente guardado');
    assert.equal(editor.form.customer.tax_identification_number, '5000000001');
    assert.equal(editor.form.due_date, '2026-11-07');
    assert.equal(editor.form.isDirty, false);
    editor.applyCatalogueItem(editor.form.lines[0], 'article-1');
    assert.equal(editor.form.lines[0].unit_price, '4123.45');
});

test('the client profile groups open amounts, separates the statement and offers an empty invoice only for active clients with permission', async () => {
    const props = {
        canUpdateFollowUp: true,
        customer: {
            public_id: 'customer-a',
            name: 'Papelaria Teste',
            tax_identification_number: '5000000000',
            country_code: 'AO',
            is_active: true,
            email: 'teste@cliente.test',
            created_at: '2026-10-12T08:30:00Z',
            address_line: null,
            phone: null,
            payment_terms_days: 0,
            credit_limit_minor: null,
            price_list: null,
            auto_send_documents: false,
        },
        agreedPrices: [],
        catalogueOptions: [],
        followUp: {
            revision: 1,
            next_contact_on: null,
            promised_payment_on: null,
            note: null,
            completed: false,
            next_action_on: null,
            is_due: false,
            updated_at: null,
            updated_by: null,
        },
        statement: [],
        trend: [],
        typeMix: [],
        currencyCode: 'AOA',
        summary: {
            billed_minor: 50000,
            credited_minor: 0,
            paid_minor: 20000,
            outstanding_minor: 30000,
            overdue_minor: 30000,
            overdue_count: 1,
            document_count: 1,
            average_days_to_settle: 0,
        },
        documents: {
            total: 1,
            data: [
                {
                    public_id: 'doc-a',
                    document_no: 'FT ABC/1',
                    document_type: 'FT',
                    document_type_label: 'Factura',
                    document_date: '2026-12-01',
                    due_date: '2026-12-02',
                    status: 'valid',
                    status_label: 'Válida',
                    gross_total_minor: 50000,
                    paid_minor: 20000,
                    outstanding_minor: 30000,
                    is_billable: true,
                    is_credit: false,
                    overdue: true,
                    currency_code: 'AOA',
                    can_send: true,
                    sent_at: null,
                    send_count: 0,
                    opened_at: null,
                },
            ],
            links: [],
            from: 1,
            to: 1,
        },
    };
    let state;
    await render(
        'pages/Customers/Show',
        props,
        '/customers/customer-a',
        375,
        (setup) => {
            state = setup;
        },
    );
    state.priceForm.unit_price = '100.499';
    assert.match(state.priceError.value, /duas casas/);
    state.priceForm.unit_price = '0';
    assert.ok(!state.priceError.value);
    const screen = (custom) =>
        render(
            'pages/Customers/Show',
            { ...props, ...custom },
            '/customers/customer-a',
            375,
        );
    const html = await screen({});
    assert.match(html, /invoices\/create\?cliente=customer-a/);
    assert.match(html, /documento=doc-a/);
    assert.match(html, /Enviar FT ABC\/1/);
    assert.match(html, /Ver seguimento/);
    assert.match(html, /Conta corrente/);
    assert.match(html, /Prazo médio inferior a um dia/);
    assert.match(html, /follow-up-heading/);
    assert.doesNotMatch(
        html,
        /overflow-x-auto overscroll-x-contain[^>]*><table/,
    );
    const hidden = await screen({
        customer: { ...props.customer, is_active: false, email: null },
    });
    assert.doesNotMatch(hidden, /invoices\/create\?cliente=|Enviar FT ABC/);
    const viewer = await screen({
        canUpdateFollowUp: false,
        auth: {
            ...shared.auth,
            workspaces: [{ ...shared.auth.workspaces[0], role: 'viewer' }],
        },
    });
    assert.doesNotMatch(
        viewer,
        /invoices\/create\?cliente=|Guardar seguimento/,
    );
});

test('keyboard shortcuts reach the price list tabs and the picker for longer sets', async () => {
    const { html: few } = await priceEditor(1, true, 3);
    const { html: many } = await priceEditor(1, true, 7);
    assert.equal(few.match(/data-nav-row/g).length, 3);
    assert.match(
        few,
        /<button[^>]*data-nav-row[^>]*aria-current="true"[^>]*>Revenda/,
    );
    assert.match(
        many,
        /<button[^>]*aria-label="Tabela de preços"[^>]*data-nav-row/,
    );
});

const transactionColumns = Object.fromEntries(
    [
        'document_no',
        'document_date',
        'document_type',
        'currency_code',
        'customer_name',
        'received',
        'payment_method',
        'payment_date',
    ].map((key) => [
        key,
        {
            label: key,
            format: key.endsWith('date')
                ? 'date'
                : key === 'received'
                  ? 'money'
                  : 'text',
            width: 20,
        },
    ]),
);
const reportFilters = {
    from: '2026-09-01',
    to: '2026-09-30',
    columns: Object.keys(transactionColumns).slice(0, 5),
    include_payments: '0',
    include_lines: '1',
};
async function reportEditor() {
    let editor;
    const html = await render(
        'pages/Analytics/Export',
        {
            today: '2026-12-29',
            filters: reportFilters,
            columns: transactionColumns,
            companyName: 'Fictícia',
            preferencesKey: 'demo',
            types: [{ label: 'Factura', value: 'FT' }],
            statuses: [{ label: 'Emitida', value: 'issued' }],
            establishments: [{ label: 'Sede', value: 'main' }],
            paymentMethods: [{ label: 'Numerário', value: 'NU' }],
            maxDocuments: 5000,
            exports: [],
        },
        '/relatorios/exportar',
        1366,
        (setup) => {
            editor = setup;
        },
    );

    return { html, editor };
}

test('the spreadsheet follows the chosen dates, filters, required columns, sheet selection and local templates', async () => {
    const { html, editor: ed } = await reportEditor();
    assert.match(html, /Colunas e folhas/);
    assert.match(html, /Pré-visualizar/);
    assert.doesNotMatch(html, /<select\b|type="date"/);
    assert.equal(ed.form.from, '2026-09-01');
    assert.equal(ed.sheetCount.value, 4);
    assert.equal(ed.exportPayload().include_payments, 0);
    assert.equal(ed.exportPayload().include_lines, 1);
    ed.removeColumn('document_no');
    ed.removeColumn('document_date');
    ed.removeColumn('currency_code');
    ed.addColumn('document_type');
    ed.addColumn('constructor');
    assert.deepEqual(ed.form.columns, reportFilters.columns);
    ed.moveColumn(0, -1);
    ed.moveColumn(0, 1);
    assert.equal(ed.form.columns[0], 'document_date');
    assert.equal(reportFilters.columns[0], 'document_no');
    ed.removeColumn('customer_name');
    ed.addColumn('payment_method');
    assert.deepEqual(ed.form.columns.slice(-2), [
        'currency_code',
        'payment_method',
    ]);
    ed.form.establishment = 'main';
    ed.form.currency = 'AO';
    ed.form.statuses = ['issued'];
    ed.form.payment_method = 'NU';
    assert.equal(ed.incomplete.value, true);
    ed.form.currency = 'AOA';
    assert.equal(ed.incomplete.value, false);
    assert.equal(ed.extraSummary.value, 'Sede · Numerário · AOA · Emitida');
    ed.preset('complete');
    assert.equal(ed.sheetCount.value, 5);
    assert.deepEqual(ed.form.columns, Object.keys(transactionColumns));
    ed.preset('sales');
    assert.equal(ed.sheetCount.value, 3);
    assert.equal(ed.form.types.includes('RG'), false);
    ed.preset('payments');
    assert.equal(ed.sheetCount.value, 4);
    assert.equal(ed.form.columns.length, 7);
    assert.deepEqual(ed.form.types, ['FR', 'TV', 'RG']);
    assert.equal(ed.form.establishment, 'main');
    ed.chooseDates('2026-01-02', '2026-01-01');
    assert.equal(ed.incomplete.value, true);
    ed.chooseDates('2026-02-29', '2026-05-01');
    assert.equal(ed.incomplete.value, true);
    ed.resetFilters();
    assert.equal(ed.form.to, '2026-09-30');
    assert.equal(ed.form.columns.length, 7);
    assert.equal(ed.incomplete.value, false);
    assert.equal(ed.extraFilters.value, 0);
    assert.equal(ed.selection.value, 'Todos os tipos');
    ed.form.title = ' ';
    assert.equal(ed.incomplete.value, true);
    ed.result.value = { count: 5001, rows: [] };
    assert.equal(ed.tooMany.value, true);
});

test('the preview gives phones the same selected cells as the table and keeps dates local', async () => {
    const props = {
        columns: transactionColumns,
        selected: [
            'document_no',
            'document_date',
            'received',
            'currency_code',
            'payment_date',
        ],
        result: {
            count: 25,
            rows: [
                {
                    document_no: 'FT DEMO/01',
                    document_date: '2026-08-31',
                    received: 32.75,
                    currency_code: 'AOA',
                    customer_name: 'omit me',
                    payment_date: null,
                },
                {
                    document_no: 'FT DEMO/02',
                    document_date: '2026-08-27',
                    received: 1,
                    currency_code: 'AOA',
                    payment_date: null,
                },
            ],
        },
    };
    const phone = await render(
        'components/TransactionReportPreview',
        props,
        '/relatorios/exportar',
        360,
    );
    const web = await render(
        'components/TransactionReportPreview',
        props,
        '/relatorios/exportar',
        1440,
    );

    for (const html of [phone, web]) {
        assert.match(html, /Primeiros 2 de 25 documentos/);
        assert.match(html, /FT DEMO\/01/);
        assert.match(html, /31 ago 2026/);
        assert.match(html, /32,75/);
        assert.doesNotMatch(
            html.split('</script>').pop(),
            /omit me|2026-08-31/,
        );
    }

    assert.match(phone, /Documento 1 de 2/);
    assert.match(phone, /Ver em tabela/);
    assert.doesNotMatch(phone.split('</script>').pop(), /FT DEMO\/02/);
    assert.match(web, /<table/);
    assert.match(web, /FT DEMO\/02/);
});
const staffChecks = [
    { key: 'schema', label: 'Contrato AGT' },
    { key: 'establishment', label: 'Estabelecimento' },
    { key: 'credentials', label: 'Credenciais' },
    { key: 'mfa', label: 'Conta protegida' },
].map((o) => ({ ...o, done: true, detail: '' }));
const staffProps = {
    setupProgress: {
        environment: 'homologation',
        ready_for_draft: true,
        production_ready: false,
        next_step: 'draft',
        items: [
            {
                key: 'company',
                label: 'Dados da empresa',
                detail: '',
                done: true,
            },
            {
                key: 'security',
                label: 'Autenticação em dois passos',
                detail: '',
                done: true,
            },
        ],
    },
    associationAvailable: false,
    legalEntity: {
        legal_name: 'Ambiente de testes, Lda.',
        tax_identification_number: '5000059827',
        establishment_name: 'Sede',
    },
    connection: {
        public_id: 'TEST',
        environment: 'homologation',
        environment_label: 'Homologação',
        endpoint_host: 'teste.example',
        schema_version: '2.0',
        status: 'verified',
        status_label: 'Verificada',
        has_basic_credentials: true,
        credential_identity: 'a***',
        product_id: 'Facturac',
        product_version: '1',
        software_validation_number: '9999',
        establishment_number: 'SEDE',
        software_key_reference: 'test-software',
        software_key_fingerprint: 'demo-1234',
        taxpayer_key_reference: 'test-user',
        taxpayer_key_fingerprint: 'demo-5678',
        configured_at: '2026-12-29T01:00:00Z',
        verified_at: '2026-12-29T02:00:00Z',
    },
    readiness: { complete: true, items: staffChecks },
    checks: [
        {
            public_id: 'TEST-CHK',
            operation_label: 'Consultar séries',
            status: 'failed',
            status_label: 'Falhou',
            http_status: 401,
            result_code: 'A12',
            error_codes: ['INVALID_USER'],
            safe_message: 'O pedido foi recusado.',
            duration_ms: 201,
            request_fingerprint: 'DEMO-1234',
            started_at: '2026-12-29T02:00:00Z',
        },
    ],
    series: [
        {
            public_id: 'TEST-SER',
            series_code: 'FTDEMO2026',
            series_year: 2026,
            document_type: 'FT',
            document_type_label: 'Factura',
            status: 'U',
            status_label: 'Em uso',
            contingency: 'N',
            contingency_label: 'Normal',
            invoicing_method: 'FE',
            next_number: 1200,
            last_authorized_number: 120099,
            remaining_numbers: 118900,
            synchronized_at: '2026-12-29T02:00:00Z',
        },
    ],
    seriesRequest: {
        document_types: [
            { value: 'FT', label: 'Factura' },
            { value: 'FR', label: 'Factura/Recibo' },
        ],
        years: [2026, 2027],
        default_document_type: 'FT',
    },
    permissions: {
        manage: true,
        manual_setup: true,
        test: true,
        request_series: true,
        sync_series: true,
    },
    guardrails: {
        production_enabled: true,
        mfa_enabled: true,
        private_keys_in_database: false,
    },
};
test('staff have a separate diagnostics area with the complete testing controls and no customer upsell', async () => {
    const auth = {
        ...shared.auth,
        user: { ...shared.auth.user, is_support_staff: true },
    };
    const trial = {
        status: 'trial',
        trial_ends_at: '2026-12-30T00:00:00Z',
        features: {},
    };
    const html = (
        await render(
            'pages/Support/Agt',
            { ...staffProps, auth, subscriptionAccess: trial },
            '/support/agt',
            1360,
        )
    )
        .split('</script>')
        .pop();
    assert.match(html, /Verificação local/);
    assert.match(html, /Não altere a palavra-passe do Portal/);
    assert.match(html, /Histórico de verificações/);
    assert.match(html, /DEMO-1234/);
    assert.match(html, /FTDEMO2026/);
    assert.match(html, /Pedir série de testes/);
    assert.match(html, /Importar séries autorizadas/);
    assert.match(html, /name="basic_auth_password"/);
    assert.doesNotMatch(
        html,
        /Ver planos|Acesso da assinatura|Contactos de apoio/,
    );
    const restricted = (
        await render(
            'pages/Support/Agt',
            {
                ...staffProps,
                auth,
                guardrails: { ...staffProps.guardrails, mfa_enabled: false },
                permissions: { ...staffProps.permissions, manual_setup: false },
            },
            '/support/agt',
            360,
        )
    )
        .split('</script>')
        .pop();
    assert.doesNotMatch(
        restricted,
        /name="basic_auth_password"|Pedir série de testes|Importar séries autorizadas|Verificar ligação AGT/,
    );
    assert.match(restricted, /Activar MFA/);
    const customer = (
        await render(
            'components/SubscriptionNotice',
            { subscriptionAccess: trial },
            '/dashboard',
            1360,
        )
    )
        .split('</script>')
        .pop();
    assert.match(customer, /Acesso da assinatura/);
    assert.match(customer, /Experiência gratuita/);
    assert.match(customer, /30.*2026/);
    assert.match(customer, /Ver planos/);
});

test('applying a supplier suggestion is optional and cannot replace classifications or affect another supplier', async () => {
    const existing = {
        state: 'ready',
        token: 'fake',
        newSupplier: false,
        supplierLabel: 'Fábrica',
        recentCategory: 'services',
    };
    const rows = [
        purchaseRow(1, existing),
        purchaseRow(2, existing),
        purchaseRow(
            3,
            { ...existing, recentCategory: 'unknown' },
            { supplier: '5000000017' },
        ),
        purchaseRow(
            4,
            { ...existing, newSupplier: true },
            { supplier: '5000000021' },
        ),
    ];
    let dialog;
    await render(
        'components/ExpenseReview',
        { rows, categories: receivedInbox.categories },
        '/agt/inbox',
        390,
        (setup) => {
            dialog = setup;
        },
    );
    const [first, other, fresh] = dialog.groups.value;
    assert.equal(first.suggestion.value, 'services');
    assert.equal(other.suggestion, null);
    assert.equal(fresh.suggestion, null);
    assert.deepEqual(dialog.chosen.value, Array(4).fill('uncategorised'));
    dialog.chosen.value[0] = 'rent';
    dialog.usePreviousCategory(first);
    dialog.usePreviousCategory(other);
    assert.deepEqual(dialog.chosen.value, [
        'rent',
        'services',
        'uncategorised',
        'uncategorised',
    ]);
    assert.equal(dialog.hasUnclassified(first), false);
});
test('expense review keeps the supplier when clearing a period and moves between the visible purchases', async () => {
    const supplier = { id: 'sup_2', name: 'Livraria', nif: '5000000022' };
    const rows = [1, 2].map((n) => ({
        ...purchaseRow(n),
        id: 'exp_' + n,
        supplier,
        expense: undefined,
        category: 'services',
        note: null,
        revision: n,
    }));
    let state;
    const html = await render(
        'pages/Purchases/Expenses',
        {
            expenses: {
                data: rows,
                total: 2,
                from: 1,
                to: 2,
                current_page: 1,
                last_page: 1,
                prev_page_url: null,
                next_page_url: null,
            },
            filters: {
                supplier: supplier.id,
                from: '2026-09-01',
                to: '2026-09-30',
            },
            today: '2026-09-30',
            supplier,
            totals: [],
            categories: receivedInbox.categories,
            canImport: true,
        },
        '/despesas',
        1220,
        (setup) => {
            state = setup;
        },
    );
    assert.match(html, /Copiar NIF do fornecedor/);
    assert.match(html, /Períodos rápidos/);
    const filters = html
        .split('aria-label="Filtros de despesas"')
        .at(-1)
        .split('aria-controls="expense-period"')[0];
    assert.match(html, /aria-label="Compras do fornecedor"/);
    assert.match(html, /href="\/compras\/precos\?supplier=sup_2"/);
    assert.match(filters, /Filtrar pagamentos/);
    assert.match(filters, /Filtrar por categoria/);
    assert.match(filters, />Pagamentos<\/span>/);
    assert.match(filters, />Categorias<\/span>/);
    assert.equal(state.clearUrl.value, '/despesas?supplier=sup_2');
    assert.doesNotMatch(state.allSuppliersUrl.value, /sup_2/);
    assert.match(state.allSuppliersUrl.value, /from=2026-09-01/);
    state.openExpense(rows[0]);
    assert.equal(state.position.value, 0);
    await state.adjacent(-1);
    assert.equal(state.position.value, 0);
    await state.adjacent(1);
    assert.equal(state.position.value, 1);
    assert.equal(state.form.revision, 2);
    await state.adjacent(1);
    assert.equal(state.position.value, 1);

    state.form.note = 'Não perder';
    const keep = state.adjacent(-1);
    assert.equal(
        state.expenseConfirm.pending.value.confirmLabel,
        'Descartar alterações',
    );
    state.expenseConfirm.answer(false);
    await keep;
    assert.equal(state.position.value, 1);
    assert.equal(state.form.note, 'Não perder');
    assert.equal(state.detailsOpen.value, true);

    const change = state.adjacent(-1);
    state.expenseConfirm.answer(true);
    await change;
    assert.equal(state.detailsOpen.value, true);
    assert.equal(state.position.value, 0);
    assert.equal(state.form.note, '');
    assert.equal(state.form.revision, 1);
    state.togglePeriod();
    state.quickPeriod('2026-08-01', '2026-08-31');
    assert.equal(state.range.to, '2026-08-31');
    state.togglePeriod();
    state.togglePeriod();
    assert.equal(state.range.to, '2026-09-30');
});

test('nested confirmations resolve only the action in their own dialog', async () => {
    const { usePendingConfirm, createConfirmScope } =
        await server.ssrLoadModule('/resources/js/lib/confirm.ts');
    const page = usePendingConfirm();
    const dialog = createConfirmScope();
    const question = {
        title: 'Retirar o cupão?',
        message: 'Teste',
        confirmLabel: 'Retirar cupão',
    };
    const global = page.confirmAction(question);
    const first = dialog.confirmAction(question);
    const second = dialog.confirmAction({ ...question, title: 'Descartar?' });
    assert.equal(await first, false);
    assert.equal(page.pending.value.title, 'Retirar o cupão?');
    assert.equal(dialog.pending.value.title, 'Descartar?');
    dialog.answer(true);
    assert.equal(await second, true);
    assert.equal(dialog.pending.value, null);
    assert.equal(page.pending.value.title, 'Retirar o cupão?');
    page.answer(false);
    assert.equal(await global, false);
    assert.equal(page.pending.value, null);
});

test('the purchase breakdown exposes category amounts and tiny nonzero shares without a false 100%', async () => {
    const { chartShare } = await server.ssrLoadModule(
        '/resources/js/lib/chart-axis.ts',
    );
    assert.equal(chartShare('0', '0'), '0%');
    assert.equal(chartShare('50', '50'), '100%');
    assert.equal(chartShare('1', '8'), '12,5%');
    assert.equal(chartShare('1', '6'), '16,7%');
    assert.equal(chartShare('9', '10'), '90%');
    assert.equal(
        chartShare('90071992547409930', '90071992547409931'),
        '>99,9%',
    );
    assert.equal(chartShare('1', '90071992547409931'), '<0,1%');

    const html = (
        await render(
            'components/ExpenseBreakdown',
            {
                filtered: true,
                active: '',
                total: {
                    currency: 'AOA',
                    gross: '2000001',
                    tax: '22100',
                    categories: [
                        { category: 'services', gross: '2000000' },
                        { category: 'bank', gross: '1' },
                    ],
                },
                categories: [
                    { value: 'services', label: 'Serviços' },
                    { value: 'bank', label: 'Despesas bancárias' },
                ],
            },
            '/despesas',
            360,
        )
    )
        .split('</script>')
        .pop();
    assert.match(html, /0,01 Kz/);
    assert.match(html, /&lt;0,1%/);
    assert.match(html, /&gt;99,9%/);
    assert.match(html, /Total da selecção/);
    assert.match(html, /Impostos · 221 Kz/);
    assert.doesNotMatch(html, /\b100%|NaN|IVA/);
});

test('received invoices distinguish FT and FR with the same bare number and match the typed references in a spreadsheet', async () => {
    const rows = ['FT', 'FR'].map((type, i) =>
        purchaseRow(i + 1, undefined, {
            number: 'PORTO/0007',
            type,
            expenseKey: type + ' PORTO/7',
        }),
    );
    const { inbox, html } = await previewReceipts(rows);
    assert.equal(inbox.ready.value.length, 2);
    assert.match(html, /Seleccionar FT PORTO\/0007/);
    assert.match(html, /Seleccionar FR PORTO\/0007/);
    inbox.toggleAll();
    assert.deepEqual(inbox.checked.value.map((row) => row.type).sort(), [
        'FR',
        'FT',
    ]);
    inbox.search.value = 'fr porto/0007';
    assert.equal(inbox.visible.value.length, 1);
    assert.equal(inbox.visible.value[0].row.type, 'FR');
    inbox.search.value = '';
    inbox.pasted.value =
        '5000000018;FT PORTO/07;2026-09-30;114,00\n5000000018;FR PORTO/7;2026-09-30;114,00';
    inbox.comparePurchases();
    assert.equal(inbox.matched.value, 2);
    assert.equal(inbox.visible.value.length, 2);
    inbox.pasted.value =
        '5000000018;FT PORTO/7;2026-09-30;114,00\n5000000018;FT PORTO/007;2026-09-30;114,00';
    inbox.comparePurchases();
    assert.equal(
        inbox.visible.value.find((m) => m.row.type === 'FT').label,
        'Duplicado',
    );
    assert.equal(
        inbox.visible.value.find((m) => m.row.type === 'FR').label,
        'Só na AGT',
    );

    inbox.review(rows);
    inbox.selected.value = ['one', 'two'];
    inbox.reopenQuery();
    assert.equal(inbox.changingQuery.value, true);
    assert.deepEqual(inbox.selected.value, []);
    assert.deepEqual(inbox.toReview.value, []);
    assert.equal(inbox.end.value, receivedInbox.today);
    assert.equal(inbox.start.value, receivedInbox.start);
    assert.equal(inbox.direction.value, 'RECEBIDAS');
    assert.equal(inbox.imported.value.length, 2);
});

test('device review separates a read-only lookup and each series intent without showing signing material', async () => {
    const common = {
        company: 'Empresa do Mar',
        nif: '5011111111',
        proof_input: 'never-render-proof',
        signing_input: 'never-render-signature',
        nonce: 'never-render-challenge',
        passkey: {
            credential: 'never-render-credential',
            fingerprint: 'never-render-fingerprint',
            rp: 'never-render-host',
        },
    };
    async function summary(data) {
        const html = (
            await render(
                'components/DeviceReviewSummary',
                { review: { ...common, ...data } },
                '/agt/inbox',
                320,
            )
        )
            .split('</script>')
            .pop();
        assert.match(html, /Empresa do Mar/);
        assert.match(html, /NIF 5011111111/);
        assert.doesNotMatch(html, /never-render|emissão é definitiva|<button/);

        return html;
    }
    const query = {
        purpose: 'inbox',
        direction: 'RECEBIDAS',
        start: '2026-09-01',
        end: '2026-09-30',
        page: 2,
    };
    const inbox = await summary(query);
    assert.match(inbox, /Recebidas/);
    assert.match(inbox, /NIF dos fornecedores/);
    assert.match(inbox, /não emite, confirma, rejeita nem altera documentos/);
    assert.match(inbox, /Página<\/dt><dd[^>]*>3<\/dd>/);
    assert.doesNotMatch(
        await summary({ ...query, direction: 'EMITIDAS' }),
        /NIF dos fornecedores/,
    );
    const series = {
        purpose: 'series',
        document_label: 'Nota de crédito',
        document_type: 'NC',
        year: 2027,
        office: 'LUANDA',
    };
    const fresh = await summary({ ...series, migration: true });

    for (const text of [
        'Nota de crédito',
        'NC',
        'LUANDA',
        '2027',
        'Mudança de programa',
        'não emite documentos',
    ]) {
        assert.ok(fresh.includes(text), text);
    }

    const retry = await summary({ ...series, resume: 'series-confirmation' });
    assert.match(retry, /sem pedir outra série/);
    assert.doesNotMatch(retry, /pedir uma série normal|Mudança de programa/);
    const status = await summary({
        purpose: 'status',
        number: 'FT C/301',
        request: 'pedido-01',
    });
    assert.match(status, /pedido-01/);
    assert.match(status, /FT C\/301/);
    assert.match(status, /apenas verifica o estado/);
});

test('each document review states the consequences and preserves amounts, references and settlements', async () => {
    for (const type of ['FT', 'FR', 'TV', 'GF', 'RG', 'NC', 'ND']) {
        const review = {
            company: 'Empresa do Mar',
            nif: '5011111111',
            customer: 'Papelaria do Sol',
            customer_nif: '5011223344',
            country: 'AO',
            document_type: type,
            document_label: type,
            office: 'SEDE',
            number: type + ' DEMO/37',
            date: '2026-10-12',
            net: 10001,
            tax: 1400,
            gross: 11401,
            ...(['NC', 'ND'].includes(type)
                ? { reference: 'FT DEMO/2', reason: 'Ajuste de preço' }
                : {}),
            ...(['FR', 'TV', 'RG'].includes(type)
                ? { payment: { method: 'Numerário', date: '2026-10-12' } }
                : {}),
            ...(type === 'RG'
                ? {
                      settlements: [
                          { number: 'FT DEMO/20', amount: 9000 },
                          { number: 'FT DEMO/21', amount: 2401 },
                      ],
                  }
                : {}),
        };

        for (const purpose of ['simulation', 'issue']) {
            const screen = (
                await render(
                    'components/DeviceReviewSummary',
                    { review: { ...review, purpose } },
                    '/documents/invoices/create',
                    390,
                )
            )
                .split('</script>')
                .pop();

            for (const word of [
                type + ' DEMO/37',
                'Papelaria do Sol',
                '5011223344',
                'SEDE',
                '100,01 Kz',
                '14,00 Kz',
                '114,01 Kz',
            ]) {
                assert.ok(screen.includes(word), word);
            }

            if (purpose === 'simulation') {
                assert.match(
                    screen,
                    /não reserva um número e não contacta a AGT/,
                );
                assert.doesNotMatch(screen, /emissão é definitiva/);
            } else {
                assert.match(screen, /emissão é definitiva/);
                assert.doesNotMatch(screen, /prova de assinatura/);
            }

            if (review.reference) {
                assert.match(screen, /FT DEMO\/2.*Ajuste de preço/);
            }

            if (review.payment) {
                assert.match(screen, /Numerário/);
            }

            if (review.settlements) {
                assert.match(
                    screen,
                    /FT DEMO\/20.*90,00 Kz.*FT DEMO\/21.*24,01 Kz/,
                );
            }
        }
    }
});

test('the AGT inbox separates period, local QR and history access from real signing and shows correction alerts', async () => {
    const props = {
        company: 'demo',
        nif: '5000000001',
        companyName: 'Fábrica',
        connected: true,
        today: '2026-12-29',
        start: '2026-12-01',
    };
    const home = await render('pages/Agt/Inbox', props, '/agt/inbox', 375);
    assert.match(home, /QR ou número/);
    assert.match(home, /Histórico/);
    const lookup = await render(
        'components/InboxLookup',
        props,
        '/agt/inbox',
        375,
    );

    for (const text of [
        'Abrir câmara',
        'Ler imagem',
        'NIF do emitente',
        'Número completo',
        'Consultar documento',
    ]) {
        assert.ok(lookup.includes(text));
    }

    assert.doesNotMatch(
        lookup,
        /Aprovar e emitir|Aprovar e pedir série|video |Aprovar consulta/,
    );
    const row = {
        ...purchaseRow(3),
        references: ['NC TESTE/123'],
        listingToken: 'private-period-token',
        history: {
            revision: 1,
            changes: ['Notas associadas'],
            token: 'private-token',
        },
    };
    const { html, inbox } = await previewReceipts([row]);
    assert.match(html, /Consultar detalhe/);
    assert.match(html, /Guardar nova versão/);
    assert.match(html, /Alterações desde a última consulta guardada/);
    assert.doesNotMatch(html, /private-token|private-period-token/);
    inbox.filter.value = 'corrections';
    assert.equal(inbox.visible.value.length, 1);
    assert.equal(
        inbox.stats.value.find((stat) => stat.filter === 'review').count,
        1,
    );
});

test('fresh AGT detail deselects the canonical receipt without changing a different supplier or issuing', async () => {
    const row = purchaseRow(1);
    const other = { ...row, supplier: '5000000017' };
    const { inbox } = await previewReceipts(
        [
            {
                ...row,
                lines: [{ description: 'Produto', taxes: [] }],
                itemSuggestions: { token: 'old', count: 1 },
            },
            other,
        ],
        2,
        2,
    );
    assert.equal(inbox.selected.value.length, 2);
    inbox.refreshDetail({
        direction: 'RECEBIDAS',
        row: {
            ...row,
            number: 'PORTO/0001',
            status: 'A',
            expense: { state: 'unavailable', reason: 'Anulada' },
        },
    });
    assert.equal(inbox.checked.value.length, 1);
    assert.equal(inbox.checked.value[0].supplier, other.supplier);
    assert.equal(inbox.lists.value.RECEBIDAS.rows[0].number, 'FT PORTO/1');
    assert.equal(inbox.lists.value.RECEBIDAS.rows[0].status, 'A');
    assert.equal(inbox.lists.value.RECEBIDAS.rows[0].expense.token, undefined);
    assert.equal(
        inbox.lists.value.RECEBIDAS.rows[0].itemSuggestions,
        undefined,
    );
    assert.equal(inbox.lists.value.RECEBIDAS.rows[0].lines, undefined);
});

test('the detail approval summary distinguishes the issuer from the signed-in taxpayer', async () => {
    const html = await render(
        'components/DeviceReviewSummary',
        {
            review: {
                purpose: 'detail',
                issuer: '5000000018',
                company: 'Fábrica',
                nif: '5000000001',
                number: 'FT TESTE/5',
                direction: 'RECEBIDAS',
            },
        },
        '/agt/inbox',
        375,
    );

    for (const text of [
        '5000000018',
        '5000000001',
        'FT TESTE/5',
        'não emite, confirma, rejeita nem altera documentos',
    ]) {
        assert.ok(html.includes(text));
    }

    assert.doesNotMatch(html, /emissão é definitiva/);
});

test('only an unavailable AGT detail can show the previous period summary', async () => {
    for (const purpose of ['detail', 'inbox', 'issue', 'series']) {
        let approval;
        await render(
            'components/DeviceApproval',
            { purpose, context: { company: 'demo' } },
            '/agt/inbox',
            375,
            (state) => {
                approval = state;
            },
        );
        approval.onError({
            approval: 'Sem linhas',
            detail: 'unavailable',
            format: 'document:empty',
        });
        assert.equal(approval.detailUnavailable.value, purpose === 'detail');
        assert.equal(
            approval.detailFormat.value,
            purpose === 'detail' ? 'document:empty' : '',
        );
        assert.equal(approval.result.value, null);
        approval.onError({ approval: 'Identidade inválida' });
        assert.equal(approval.detailUnavailable.value, false);
        assert.equal(approval.detailFormat.value, '');
    }
});

test('the representative sees the exact AGT number when the listing separates the document type', async () => {
    const html = await render(
        'components/DeviceReviewSummary',
        {
            review: {
                purpose: 'detail',
                issuer: '5000000018',
                company: 'Fábrica',
                nif: '5000000001',
                number: 'GF GFTEST/008',
                direction: 'RECEBIDAS',
                listing: { documentNo: 'GFTEST/008' },
                listingDigest: 'private-digest',
            },
        },
        '/agt/inbox',
        375,
    );
    const screen = html.slice(
        html.lastIndexOf('</script>') + '</script>'.length,
    );
    assert.match(screen, /GF GFTEST\/008/);
    assert.match(screen, /Referência na AGT/);
    assert.equal(screen.match(/GFTEST\/008/g)?.length, 2);
    assert.doesNotMatch(screen, /private-digest/);
});

test('AGT verification opens on demand and keeps the separate signed-in consultation link free of identifiers', async () => {
    const row = {
        supplier: '5000000018',
        type: 'GF',
        number: 'GFDEMO/008',
        listingToken: 'private-proof',
    };

    for (const entry of [
        row,
        { ...row, number: 'GF GFDEMO/008' },
        undefined,
        { ...row, supplier: '9999999999' },
        { ...row, number: 'FT GFDEMO/008' },
        { ...row, number: 'GF GFDEMO/008?redirect=private' },
    ]) {
        const allowed = entry === row || entry?.number === 'GF GFDEMO/008';
        let instance;
        const html = await render(
            'components/InboxVerification',
            { row: entry },
            '/agt/inbox',
            375,
            (state) => {
                instance = state;
            },
        );
        const screen = html.split('</script>').pop().replace(/\s+/g, ' ');
        assert.equal(screen.includes('Abrir documento na AGT'), allowed);
        assert.match(screen, /Portal do Contribuinte/);
        assert.match(
            screen,
            /href="https:\/\/quiosqueagt\.minfin\.gov\.ao\/facturacao-eletronica\/consulta"/,
        );
        assert.match(screen, /rel="noopener noreferrer"/);
        assert.match(screen, /referrerpolicy="no-referrer"/);
        assert.doesNotMatch(
            screen,
            /consultar-fe|private-proof|5000000018|GFDEMO|detalhes\/documento/,
        );

        if (allowed) {
            assert.match(screen, /validade/);
            assert.match(screen, /NIF do emitente e o número/);
        }

        const calls = [];
        globalThis.window = { open: (...args) => calls.push(args) };

        try {
            instance.openDocument();
        } finally {
            delete globalThis.window;
        }

        assert.deepEqual(
            calls,
            allowed
                ? [
                      [
                          'https://quiosqueagt.minfin.gov.ao/facturacao-eletronica/consultar-fe?emissor=5000000018&document=GF%20GFDEMO%2F008',
                          '_blank',
                          'noopener,noreferrer',
                      ],
                  ]
                : [],
        );
    }
});

test('verified line items use the same escaped descriptions and tax amounts in both inbox views', async () => {
    const html = await render('components/InboxLines', {
        row: {
            currency: 'AOA',
            lines: [
                {
                    description: 'Manutenção & <sensor>',
                    quantity: '2.5',
                    unit: 'un',
                    price: '40',
                    net: 10000,
                    taxes: [{ type: 'IVA', rate: '14', amount: 1400 }],
                },
            ],
        },
    });
    assert.match(html, /Manutenção &amp; &lt;sensor&gt;/);
    assert.match(html, /2,5/);
    assert.match(html, /14%/);
    assert.match(html, /100 Kz/);
    assert.match(html, /14 Kz/);
});
test('purchase account shows only scoped journal entries and keeps unchecked and paid states distinct', async () => {
    const props = {
        company: 'org-a',
        today: '2026-09-10',
        expense: {
            number: 'FT EX/7',
            type: 'FT',
            date: '2026-09-04',
            currency: 'AOA',
            id: 'exp-a',
            gross: 11400,
            paid: 0,
            open: null,
            due: null,
            reminder: null,
            revision: 1,
            supplier: {
                name: 'Oficina & Oficina',
                nif: '5000000001',
                id: 'sup-a',
            },
            category: 'Serviços',
        },
        payments: [],
        attachments: [],
    };
    const page = await render(
        'pages/Purchases/Payable',
        props,
        '/despesas/exp-a/conta',
        390,
    );
    assert.match(page, /Por conferir/);
    assert.match(page, /Registar pagamento/);
    assert.match(page, /fornecedores\/sup-a\/extracto/);
    const paid = await render(
        'pages/Purchases/Payable',
        {
            ...props,
            expense: { ...props.expense, paid: 11400, open: 0 },
            payments: [
                {
                    id: 'payment-a',
                    amount: 11400,
                    date: '2026-09-08',
                    reference: 'Operação <13>',
                },
            ],
            attachments: [
                {
                    id: 'attachment-a',
                    payment: 'payment-a',
                    date: '2026-09-08',
                    bytes: 12000,
                    extension: 'pdf',
                },
            ],
        },
        '/despesas/exp-a/conta',
        1040,
    );
    assert.match(paid, /Liquidada/);
    assert.doesNotMatch(paid, /Registar pagamento/);
    assert.match(paid, /Operação &lt;13&gt;/);
    assert.match(paid, /despesas\/exp-a\/conta\/anexos\/attachment-a/);
    const today = await render('components/dashboard/UpcomingPayables', {
        summary: {
            count: 1,
            from: '2026-09-10',
            to: '2026-10-10',
            totals: [{ currency: 'AOA', open: '7400' }],
            items: [
                {
                    id: 'exp-a',
                    currency: 'AOA',
                    open: 7400,
                    due: '2026-09-08',
                    supplier: 'Oficina',
                    number: 'FT EX/7',
                },
            ],
        },
    });
    assert.match(today, /74 Kz/);
    assert.match(today, /Venceu/);
    assert.match(today, /payment=open/);
});

test('monthly review keeps production data currency specific, and private attachments and SAF-T opt in', async () => {
    const report = {
        company: 'a',
        companyName: 'Fictícia',
        month: '2026-09',
        latest: '2026-10',
        to: '2026-09-30',
        from: '2026-09-01',
        current: false,
        previous: '2026-08',
        next: '2026-10',
        regime: 'Regime geral',
        counts: { proofs: 3 },
        history: { unreadable: 0 },
        revision: 1,
        fingerprint: 'd'.repeat(64),
        checks: [
            {
                key: 'received',
                manual: true,
                done: false,
                title: 'Conferir compras',
                detail: 'Verifique os resumos.',
            },
        ],
        totals: ['AOA', 'EUR'].map((currency, i) => ({
            currency,
            sales: i ? '6100' : '20200',
            expenses: '5000',
            paid: '0',
            receipts: '0',
            receivable: '4000',
            payable: '3000',
            vat: '1400',
            purchaseTax: '100',
        })),
    };
    let setup;
    const html = await render(
        'pages/Analytics/MonthEnd',
        { report, canConsult: false },
        '/fecho-mensal',
        390,
        (s) => {
            setup = s;
        },
    );
    assert.match(html, /202 Kz/);
    assert.doesNotMatch(html, /61 EUR|agt\/inbox\?recebidas/);
    assert.match(html, /0 de 1 concluídos/);
    assert.match(setup.file('zip'), /proofs=0&saft=0/);
    setup.selected.value = 'EUR';
    assert.equal(setup.total.value.sales, '6100');
    setup.flip(report.checks[0]);
    assert.equal(setup.dirty.value, true);
    assert.equal(setup.progress.value, 1);
    setup.proofs.value = true;
    assert.match(setup.file('zip'), /proofs=1&saft=0/);
});

test('bank reconciliation keeps ties undecided, escapes customer text and separates matching from payments', async () => {
    const row = {
        id: 'mov-1',
        account: 'Conta A',
        date: '2026-09-10',
        reference: '',
        description: 'Transferência <Ana>',
        currency: 'AOA',
        amount: 11400,
        category: null,
        revision: 1,
        options: ['FT EX/1', 'FT EX/2'].map((n) => ({
            label: n,
            target: n,
            classification: 'document',
            date: '2026-09-09',
            reason: 'Mesmo valor',
        })),
    };
    const props = {
        company: 'a',
        currency: 'AOA',
        latest: '2026-11',
        accounts: [{ label: 'Conta A', currency: 'AOA', value: 'a' }],
        filters: {
            status: 'pending',
            month: '2026-09',
            account: 'a',
            batch: null,
        },
        pending: 1,
        total: 1,
        categories: {
            fee: 'Comissão bancária',
            transfer: 'Transferência',
            other: 'Outro',
        },
        movements: { data: [row], total: 1, current_page: 1, last_page: 1 },
    };
    let setup;
    const html = await render(
        'pages/Purchases/Reconciliation',
        props,
        '/reconciliacao',
        390,
        (s) => {
            setup = s;
        },
    );
    assert.match(html, /Transferência &lt;Ana&gt;/);
    assert.match(html, /2 opções/);
    assert.match(html, /\+114 Kz/);
    assert.doesNotMatch(html, /Emitir recibo|Registar pagamento/);
    setup.review(row);
    assert.equal(setup.canSubmit.value, false);
    assert.equal(
        setup.options.value.some((c) => c.classification === 'fee'),
        false,
    );
    setup.selection.value = 'other';
    assert.equal(setup.canSubmit.value, false);
    setup.form.note = 'Acerto';
    assert.equal(setup.canSubmit.value, true);
    setup.review({ ...row, amount: -100, options: [] });
    assert.equal(
        setup.options.value.some((c) => c.classification === 'fee'),
        true,
    );
    assert.equal(setup.form.confirmed, false);
    const empty = await render(
        'pages/Purchases/Reconciliation',
        {
            ...props,
            accounts: [],
            movements: { data: [] },
            total: 0,
            pending: 0,
        },
        '/reconciliacao',
        1024,
    );
    assert.match(empty, /Comece pelo extracto do banco/);
});

test('customer portal keeps secrets out of the landing page and only offers sharing to authorized managers', async () => {
    const page = await render(
        'pages/Customers/Portal',
        { grant: null },
        '/portal',
        390,
    );
    assert.match(page, /Portal do Cliente/);
    assert.doesNotMatch(
        page,
        /Nome do cliente|portal_token|portal_code|href="\/customers/,
    );
    const shared = {
        company: 'org',
        companyName: 'Fictícia',
        enabled: true,
        hasBank: true,
        customer: {
            id: 'cl02',
            name: 'Navegar & Filhos',
            nif: '5000000000',
            active: true,
        },
        submissions: {
            last_page: 1,
            data: [
                {
                    id: 'xx',
                    client: 'cl02',
                    type: 'correction',
                    date: '10/12/2026 10:00',
                    title: 'Pedido de correcção',
                    reference: 'FT EX/12',
                    message: '<b>Nome incorrecto</b>',
                },
            ],
        },
        pending: 1,
        all: false,
        grant: null,
    };
    let setup;
    const owner = await render(
        'pages/Customers/ManagePortal',
        { ...shared, canManage: true },
        '/customers/cl02/portal',
        1024,
        (s) => {
            setup = s;
        },
    );
    const requests = await render(
        'pages/Customers/ManagePortal',
        { ...shared, customer: null, canManage: true, all: true },
        '/clientes/portal?all=1',
        1440,
    );

    for (const html of [requests, owner]) {
        assert.match(
            html,
            /aria-current="location"[^>]*>Portal do Cliente<\/span>/,
        );
        const sidebar = html.match(
            /<aside\b[^>]*aria-label="Barra lateral"[^>]*>.*?<\/aside>/s,
        )?.[0];
        const selected = sidebar?.match(/<a\b[^>]*aria-current="page"[^>]*>/g);
        assert.deepEqual(
            selected?.map((link) => link.match(/href="([^"]+)"/)?.[1]),
            ['/customers'],
        );
        assert.match(html, /href="\/ajuda\/guia\?chapter=portal-cliente"/);
    }

    assert.match(owner, /Criar acesso/);
    assert.match(owner, /&lt;b&gt;Nome incorrecto&lt;\/b&gt;/);
    assert.equal(setup.replies.value, false);
    assert.equal(setup.bank.value, false);
    assert.equal(setup.address.value, '');
    assert.equal(setup.days.value, 7);
    const bookkeeper = await render(
        'pages/Customers/ManagePortal',
        {
            ...shared,
            canManage: false,
            grant: { valid: true, id: 'grant1', expires: '10/12/2026 11:00' },
        },
        '/customers/cl02/portal',
        390,
    );
    assert.match(bookkeeper, /Conferir/);
    assert.doesNotMatch(
        bookkeeper,
        /Revogar acesso|Criar acesso|Substituir acesso|Copiar código/,
    );
});

test('only the portal entry consumes the private fragment and it can be read once', async () => {
    const { capturePortalLink, takePortalLink } = await server.ssrLoadModule(
        '/resources/js/lib/portal-link.ts',
    );
    const changed = [];
    const history = {
        replaceState: (...args) => {
            changed.push(args);
        },
    };
    const token = 'a'.repeat(64);
    capturePortalLink({ pathname: '/customers', hash: '#' + token }, history);
    assert.deepEqual(changed, []);
    assert.equal(takePortalLink(), '');
    capturePortalLink({ pathname: '/portal', hash: '#' + token }, history);
    assert.deepEqual(changed, [[null, '', '/portal']]);
    assert.equal(takePortalLink(), token);
    assert.equal(takePortalLink(), '');
    capturePortalLink({ pathname: '/portal', hash: '#invalid' }, history);
    assert.equal(takePortalLink(), '');
});

test('supplier costs retain precision, compare like currencies, and round packages only after subtracting available stock', async () => {
    const {
        compareSources,
        toPurchase,
        quantity,
        variation,
        price,
        baseQuantity,
        toMilli,
    } = await server.ssrLoadModule('/resources/js/lib/supply.ts');
    assert.equal(toMilli('2,075'), 2075n);
    assert.equal(toMilli('0,0001'), null);
    assert.equal(baseQuantity(1001n, 1500n), null);
    assert.equal(baseQuantity(2500n, 2000n), 5000n);
    assert.equal(baseQuantity(100000000000n, 2000n), null);
    assert.equal(quantity(9500, 3), '9,5');
    assert.equal(quantity(3, 0), '3');
    assert.equal(quantity(-1, 3), '−0,001');
    assert.equal(toPurchase('20', { units: '7000', scale: 3 }), 13000n);
    assert.equal(toPurchase('20', { units: '225', scale: 1 }), 0n);
    assert.equal(toPurchase('20', { units: '70001', scale: 4 }), 13000n);
    assert.equal(toPurchase('2,5'), 2500n);
    assert.equal(toPurchase(''), null);
    const one = { net: '1620000', base: '15000' };
    assert.equal(variation(one, { net: 1800000, base: 15000 }), '−10%');
    assert.equal(variation(one, { net: 540000, base: 5000 }), 'Sem variação');
    assert.equal(variation(one, null), null);
    assert.equal(
        variation(
            { net: 99999999999, base: 10000000000 },
            { net: 99999999998, base: 10000000000 },
        ),
        'Subiu menos de 0,1%',
    );
    assert.equal(
        price(
            { net: '900719925474099100', base: '9007199254740991000' },
            'AOA',
        ),
        '1 Kz',
    );
    assert.equal(price({ net: '1', base: '5000' }, 'AOA'), '< 0,01 Kz');
    const offer = (
        id,
        pack,
        net,
        base,
        date = '2026-10-01',
        currency = 'AOA',
    ) => ({ id, pack, currency, last: { net, base, date } });
    const all = [
        offer('case', 10000, 2000000, 20000),
        offer('pack', 5000, 1620000, 15000),
        offer('old', 5000, 450000, 5000, '2026-09-30'),
        offer('next', 5000, 420000, 5000, '2026-12-30'),
        offer('foreign', 5000, 3500, 5000, undefined, 'USD'),
    ];
    const compared = (need) =>
        compareSources(all, 'AOA', need, '2026-10-01', '2026-12-29');
    const result = compared(13000n);
    assert.equal(result.length, 4);
    assert.deepEqual(
        result.map((x) => x.recent),
        [true, true, false, false],
    );
    assert.deepEqual(result[0].budget, {
        packages: 3n,
        base: 15000n,
        total: 1620000n,
    });
    assert.equal(result[1].budget.total - result[0].budget.total, 380000n);
    assert.equal(compared(10000n)[0].source.id, 'case');
    assert.equal(compared(null)[0].budget, null);
    assert.equal(
        compareSources(
            [offer('hour', 1000, 1200000, 2000)],
            'AOA',
            1250n,
            '2026-10-01',
            '2026-12-29',
        )[0].budget.total,
        750000n,
    );
});

test('the purchase index, expense links, and stock planner expose only confirmed history and keep the quote local', async () => {
    const supplier = {
        id: 'sup1',
        name: 'Papelaria Exemplo',
        nif: '5000000018',
    };
    const item = {
        id: 'a1',
        type: 'product',
        name: 'Papel A4',
        unit: 'RESMA',
        catalogue: {
            code: 'PAP',
            active: true,
            tracked: true,
            hasThreshold: true,
        },
    };
    const last = {
        net: 2000000,
        base: 20000,
        currency: 'AOA',
        expense: 'e1',
        date: '2026-12-10',
        supplier: supplier.name,
    };
    const places = [{ id: 'p1', name: 'Loja Sul' }];
    const page = (data) => ({ last_page: 1, data, total: data.length });
    const list = await render(
        'pages/Purchases/Prices',
        {
            search: '',
            filter: 'all',
            place: null,
            supplier: null,
            places,
            rows: page([
                { ...item, low: 1, suppliers: 2, invoices: 3, last: [last] },
            ]),
        },
        '/compras/precos',
        390,
    );
    assert.match(list, /Papel A4/);
    assert.match(list, /2 fornecedores/);
    assert.match(list, /href="\/compras\/precos\/a1"/);
    const expense = {
        id: 'e1',
        number: 'FT EX/12',
        type: 'FT',
        date: last.date,
        net: 2500000,
        remaining: 500000,
        currency: 'AOA',
        supplier,
        revision: 2,
    };
    const line = {
        id: 'l1',
        item: 'a1',
        name: item.name,
        type: 'product',
        unit: 'RESMA',
        source: 'manual',
        position: 1,
        quantity: 2000,
        pack: 10000,
        net: 2000000,
        base: 20000,
        receive: 'c1',
        received: null,
        place: null,
        blocked: null,
    };
    const expensePage = await render(
        'pages/Purchases/Items',
        {
            company: 'org',
            expense,
            places,
            options: [],
            lines: [line],
            suggestions: [
                {
                    position: 2,
                    description: '<b>Tinteiro</b>',
                    quantity: 1000,
                    net: 500000,
                    unit: 'UN',
                    code: '',
                    match: null,
                },
            ],
        },
        '/despesas/e1/artigos',
        390,
    );
    assert.match(expensePage, /Dar entrada/);
    assert.match(expensePage, /Rever linha/);
    assert.match(expensePage, /&lt;b&gt;Tinteiro/);
    assert.doesNotMatch(expensePage.split('</script>').pop(), /<b>Tinteiro/);
    let planner;
    const source = {
        ...supplier,
        pack: 10000,
        currency: 'AOA',
        net: '2000000',
        base: '20000',
        count: 1,
        last,
        previous: null,
    };
    const result = await render(
        'pages/Purchases/Compare',
        {
            company: 'org',
            item,
            place: 'p1',
            currency: 'AOA',
            today: '2026-12-29',
            recentFrom: '2026-10-01',
            levels: [
                {
                    ...places[0],
                    units: '7000',
                    threshold: '10000',
                    scale: 3,
                    low: true,
                },
            ],
            history: page([]),
            options: null,
            offers: [
                source,
                {
                    ...source,
                    id: 's2',
                    name: 'Outro exemplo',
                    last: { ...last, net: 1620000, base: 15000 },
                    pack: 5000,
                },
            ],
        },
        '/compras/precos/a1',
        390,
        (s) => {
            planner = s;
        },
    );
    assert.match(result, /Abaixo do mínimo/);
    assert.match(result, /Menor custo/);
    assert.equal(planner.gain.value, 380000n);
    planner.requestQuote(planner.rows.value[0]);
    assert.match(planner.message.value, /3 embalagens de 5 RESMA/);
    assert.doesNotMatch(
        planner.message.value,
        /Papelaria Exemplo|Kz|Loja Sul|5000000018/,
    );
    planner.target.value = '7';
    assert.equal(planner.needed.value, 0n);
    assert.equal(planner.best.value, null);
});

test('saving invoice suggestions is a separate choice and oversize batches never silently include a subset', async () => {
    const hint = { token: 'opaque-secret', count: 2 };
    async function open(hints) {
        const rows = hints.map((itemSuggestions, i) =>
            purchaseRow(
                i + 1,
                {
                    state: 'ready',
                    token: 'fake',
                    supplierLabel: null,
                    newSupplier: false,
                },
                { itemSuggestions },
            ),
        );
        let dialog;
        await render(
            'components/ExpenseReview',
            { rows, categories: receivedInbox.categories },
            '/agt/inbox',
            390,
            (state) => {
                dialog = state;
            },
        );

        return dialog;
    }
    const dialog = await open([hint, undefined]);
    assert.equal(dialog.lineCount.value, 2);
    assert.equal(dialog.includeLines.value, false);
    assert.equal(dialog.canIncludeLines.value, true);
    const large = { count: 160, token: 'a'.repeat(38500) };
    assert.equal((await open([large, large])).canIncludeLines.value, false);
    const row = purchaseRow(
        3,
        { state: 'imported', id: 'ex1' },
        { itemSuggestions: hint },
    );
    const offer = await render(
        'components/InboxItems',
        { company: 'org', row },
        '/agt/inbox',
        390,
    );
    assert.match(offer, /Guardar linhas para rever/);
    assert.doesNotMatch(offer.split('</script>').pop(), /opaque-secret/);
    row.expense.linesSaved = true;
    const saved = await render(
        'components/InboxItems',
        { company: 'org', row },
        '/agt/inbox',
        390,
    );
    assert.match(saved, /Rever artigos/);
    assert.doesNotMatch(
        saved.split('</script>').pop(),
        /Guardar linhas|opaque-secret/,
    );
    row.expense.state = 'conflict';
    const blocked = await render(
        'components/InboxItems',
        { company: 'org', row },
        '/agt/inbox',
        390,
    );
    assert.doesNotMatch(blocked, /Rever artigos|Guardar linhas/);
});

test('local lines stay bound to the reviewed row and never enter an unconfirmed request', async () => {
    const rows = [purchaseRow(1), purchaseRow(2)];
    let review;
    await render(
        'components/ExpenseReview',
        { rows, categories: receivedInbox.categories },
        '/agt/inbox',
        390,
        (state) => {
            review = state;
        },
    );
    const capture = {
        source: 'pdf',
        confirmed: true,
        lines: [
            {
                name: 'Papel',
                type: 'product',
                unit: 'UN',
                quantity: '2',
                net_minor: 10000,
            },
        ],
    };
    review.setCapture(rows[1], 'pending');
    assert.match(review.captureBlock.value, /Confirme/);
    assert.equal('capture' in review.payload().items[1], false);
    review.setCapture(rows[1], capture);
    assert.deepEqual(review.payload().items[1].capture, capture);
    assert.equal(review.payload().items[0].capture, undefined);
    assert.equal(review.captureBlock.value, '');
    review.setCapture(rows[0], {
        ...capture,
        lines: Array(100).fill(capture.lines[0]),
    });
    assert.match(review.captureBlock.value, /100 linhas/);
    review.setCapture(rows[0], null);
    assert.equal(review.captureBlock.value, '');
    const html = await render('components/InvoiceCapture', {
        row: rows[0],
        net: 10000,
        disabled: false,
        currency: 'AOA',
    });
    assert.match(
        html,
        /accept="image\/\*"[^>]+capture="environment"[^>]+hidden/,
    );
    assert.equal(html.match(/<input[^>]+type="file"[^>]+hidden/g)?.length, 2);
    assert.match(html, /application\/pdf/);
    assert.doesNotMatch(
        html.replace(/<script\b[^>]*>[\s\S]*?<\/script>/gi, ''),
        /private-test-token/,
    );
});

test('the inbox image reader uses the shared picker without showing another file button', async () => {
    const html = await render('components/InboxScanner');
    assert.match(html, /Ler imagem/);
    assert.match(
        html,
        /<input[^>]+type="file"[^>]+accept="image\/png,image\/jpeg,image\/webp,image\/heic,image\/heif"[^>]+hidden/,
    );
    assert.doesNotMatch(
        html,
        /Escolher ficheiro|Nenhum ficheiro escolhido|capture="environment"/,
    );
});

test('agents are opt-in, only managers see the link and only available permissions supply examples', async () => {
    const nav = await render('components/AccountSettingsNav', {
        currentWorkspace: { ...shared.currentWorkspace, role: 'operator' },
    });
    assert.doesNotMatch(nav, /settings\/agents/);
    const profile = {
        company: { name: 'Oficina', nif: '5000000018' },
        server: 'https://demo.test/mcp',
        enabled: true,
        options: [
            {
                value: 'outstanding_invoices',
                label: 'Por receber',
                mode: 'read',
            },
        ],
        pending: [],
        connections: [],
        activity: [],
    };
    const screen = await render(
        'pages/Settings/Agents',
        profile,
        '/settings/agents',
        390,
    );
    assert.match(screen, /href="\/settings\/agents"/);
    assert.match(screen, /https:\/\/demo.test\/mcp/);
    assert.match(screen, /Quais são as facturas em atraso/);
    assert.doesNotMatch(screen, /Quanto facturámos/);
    assert.match(screen, /Nenhum agente tem acesso/);
    assert.match(screen, /https:\/\/chatgpt.com\/plugins/);
    const suspended = await render(
        'pages/Settings/Agents',
        {
            ...profile,
            enabled: false,
            connections: [
                {
                    id: 'connection',
                    application: 'Claude',
                    mine: true,
                    active: false,
                    abilities: [
                        {
                            value: 'outstanding_invoices',
                            label: 'Por receber',
                            removes: ['outstanding_invoices'],
                        },
                    ],
                    expires: '2027-01-02T09:00:00Z',
                    used: null,
                },
            ],
        },
        '/settings/agents',
        320,
    );
    assert.match(suspended, /Suspensa/);
    assert.match(suspended, /Revogar acesso/);
    assert.doesNotMatch(suspended, /https:\/\/demo.test\/mcp/);
});

test('authorization starts empty and separates quote dependencies, direct drafts and callback trust', async () => {
    let consent;
    const permissions = [
        'find_customers',
        'find_catalogue_items',
        'prepare_quote',
        'create_quote_draft',
    ].map((value, index) => ({
        value,
        label: value,
        detail: 'informação',
        mode: ['read', 'read', 'review', 'draft'][index],
    }));
    const screen = await render(
        'pages/Settings/AgentConsent',
        {
            challenge: 'x'.repeat(48),
            application: 'agent.test',
            destination: 'https://agent.test/callback',
            recognised: false,
            company: { name: 'Oficina', nif: '5000000018' },
            options: permissions,
        },
        '/oauth/authorize',
        390,
        (state) => {
            consent = state;
        },
    );
    assert.match(screen, /Recusar/);
    assert.match(screen, /não verificou esta aplicação/);
    assert.match(screen, /Nenhuma permissão seleccionada/);
    assert.equal(consent.ready.value, false);
    consent.form.abilities = ['prepare_quote'];
    assert.equal(consent.needsQuoteAccess.value, true);
    consent.addQuoteAccess();
    assert.equal(consent.ready.value, false);
    consent.form.trust_callback = true;
    assert.equal(consent.ready.value, true);
    consent.form.abilities.push('create_quote_draft');
    assert.equal(consent.ready.value, false);
    consent.form.allow_drafts = true;
    assert.equal(consent.ready.value, true);
    consent.form.abilities = ['find_catalogue_items', 'create_quote_draft'];
    assert.equal(consent.ready.value, false);
});

test('a human reviews a quote or customer on a separate screen before either decision', async () => {
    const task = {
        id: 'T',
        application: 'Claude',
        expires: '2027-01-02T09:00:00Z',
        ability: 'prepare_quote',
        review: {
            customer_name: 'Livraria',
            customer_tax_identification_number: '5000000094',
            currency_code: 'AOA',
            days: 15,
            lines: [
                {
                    description: 'Papel A4',
                    quantity: '2.00',
                    unit_of_measure: 'UN',
                    tax_percentage: '14.00',
                    discount_percentage: '0.00',
                    gross_minor: 11400,
                },
            ],
            net_total_minor: 10000,
            tax_total_minor: 1400,
            gross_total_minor: 11400,
        },
    };
    const url = '/settings/agents/tasks/T';
    const quote = await render('pages/Settings/AgentTask', { task }, url, 375);

    for (const text of [
        'Papel A4',
        '114 Kz',
        '14 Kz',
        'Livraria',
        'Guardar rascunho',
        'Recusar',
    ]) {
        assert.ok(quote.includes(text));
    }

    const customer = await render(
        'pages/Settings/AgentTask',
        {
            task: {
                ...task,
                ability: 'prepare_customer',
                review: {
                    name: '<script>Cliente</script>',
                    tax_identification_number: '5000000094',
                    country_code: 'AO',
                },
            },
        },
        url,
        1400,
    );
    assert.match(customer, /Criar cliente/);
    assert.match(customer, /5000000094/);
    assert.match(customer, /&lt;script&gt;Cliente/);
    assert.doesNotMatch(customer, /<dd[^>]*>\s*<script>Cliente/);
});

test('staff WiPay review separates manual credits, signed confirmations and conflicts', async () => {
    const auth = {
        ...shared.auth,
        user: {
            ...shared.auth.user,
            is_support_staff: true,
            can_manage_wipay: true,
        },
    };
    const payment = {
        reference: '01jjdmbm9d4t47x9cpvzc1dj9v',
        company: 'Empresa do Sul',
        description: 'Negócio · Mensal',
        isPack: false,
        phoneEnding: '1204',
        amountMinor: 1750000,
        requestedAt: '2026-12-30T23:59:28+01:00',
        reconciliation: null,
    };
    const audit = {
        order: '8927150',
        transactionId: '498bf6df-8791-4636-9021-0efea896eac9',
        reviewedAt: '2026-12-31T12:15:00+01:00',
        processedAt: '2026-12-31T00:00:00+01:00',
        reviewer: 'Gestor de teste',
        confirmed: false,
        conflict: false,
    };
    const page = async (rows, extra = {}) => {
        const html = await render(
            'pages/Support/WiPayReconciliations',
            {
                auth,
                view: 'pending',
                counts: { pending: 1, history: 3, conflicts: 1 },
                search: '',
                canReconcile: true,
                payments: { data: rows, current_page: 1, last_page: 1 },
                ...extra,
            },
            '/support/wipay/reconciliacoes',
            390,
        );
        return html.split('</script>').pop();
    };
    const pending = await page([payment]);
    assert.match(pending, /Rever pagamento/);
    assert.match(pending, /•••• 1204/);
    assert.match(pending, /17.500.Kz/);
    assert.doesNotMatch(pending, /Guardar credenciais|Confirmar reconciliação/);
    assert.doesNotMatch(
        await page([payment], { canReconcile: false }),
        /Rever pagamento/,
    );
    assert.match(await page([]), /Sem pagamentos por reconciliar/);
    for (const [changes, text] of [
        [{}, /Aplicado manualmente/],
        [{ confirmed: true }, /Confirmado pela WiPay/],
        [{ conflict: true, confirmed: true }, /Divergência WiPay/],
    ]) {
        const html = await page(
            [{ ...payment, reconciliation: { ...audit, ...changes } }],
            { view: 'history' },
        );
        assert.match(html, text);
        assert.match(html, /Ordem 8927150/);
        assert.match(html, /Gestor de teste/);
        assert.doesNotMatch(html, /Rever pagamento|•••• 1204/);
    }
});
test('only an authorised manager sees the priced activation and new records default to inactive when full', async () => {
    const siteBilling = { ...shared.siteBilling, can_purchase: true };
    const props = {
        siteBilling,
        establishments: [{
            public_id: 'site-2', code: 'SUL', name: 'Loja do Sul', municipality: 'Luanda', province_label: 'Luanda',
            address_line: 'Rua 9', is_active: false, is_head_office: false, pending_series: false,
            can_delete: true, document_count: 0, stock_count: 0, series_count: 0,
        }],
        provinces: [], canManage: true, canBill: true,
    };
    let form;
    const owner = await render('pages/Establishments/Index', props, '/estabelecimentos', 390, (state) => { form = state; });
    assert.match(owner, /href="\/settings\/billing\?estabelecimento=site-2"/);
    assert.match(owner, /Ver preço e activar/);
    form.openCreate();
    assert.equal(form.form.is_active, false);
    assert.equal(form.needsPlace.value, true);
    for (const changes of [{ canBill: false }, { siteBilling: { ...siteBilling, pending: true } }]) {
        const hidden = await render('pages/Establishments/Index', { ...props, ...changes }, '/estabelecimentos', 1280);
        assert.doesNotMatch(hidden, /Ver preço e activar|estabelecimento=site-2/);
    }
    let prepaid;
    const available = await render('pages/Establishments/Index', {
        ...props, siteBilling: { ...siteBilling, covered: 2, can_activate: true, can_purchase: false },
    }, '/estabelecimentos', 390, (state) => { prepaid = state; });
    assert.match(available, /Activar sem custo adicional/);
    assert.doesNotMatch(available, /Ver preço e activar/);
    prepaid.openEdit(props.establishments[0], true);
    assert.equal(prepaid.form.is_active, true);
    assert.equal(prepaid.activating.value, true);
    prepaid.form.is_active = false;
    assert.equal(prepaid.activating.value, false);
    assert.equal(prepaid.dialogOpen.value, true);
});

test('a site review distinguishes payment today from renewal and keeps the phone after password confirmation', async () => {
    const offer = {
        establishment_public_id: 'site-2', code: 'SUL', name: 'Loja do Sul', plan: 'Avançado', interval: 'Mensal',
        establishment_count: 2, unit_amount_minor: 1750000, amount_minor: 875055, renewal_unit_amount_minor: 1750000,
        renewal_amount_minor: 3500000, starts_at: '2027-04-16T00:00:00+01:00', ends_at: '2027-05-01T00:00:00+01:00',
        expires_at: '2027-04-16T00:15:00+01:00', revision: 'site-review', breakdown: [], monthly_document_limit: null,
    };
    const identity = {
        auth: { ...shared.auth, user: { ...shared.auth.user, two_factor_enabled: true } },
        currentWorkspace: { ...shared.currentWorkspace, public_id: 'company-a' },
    };
    let control;
    const html = await render('components/billing/EstablishmentCheckout', {
        ...identity, offer, gatewayAvailable: true,
    }, '/settings/billing?estabelecimento=site-2', 390, (state) => { control = state; });
    assert.match(html, /Activar Loja do Sul/);
    assert.match(html, /Valor a pagar agora.*?8\s750,55\sKz/s);
    assert.match(html, /Próxima renovação.*?35\s000\sKz/s);
    assert.match(html, /2 estabelecimentos × 17\s500\sKz/);
    assert.match(html, /Documentos fiscais ilimitados/);
    const limited = await render('components/billing/EstablishmentCheckout', {
        ...identity, offer: { ...offer, monthly_document_limit: 200 }, gatewayAvailable: true,
    });
    assert.match(limited, /200 documentos fiscais por mês/);
    const calls = [];
    control.form.post = (url, options) => calls.push({url, options, payload: control.form.data()});
    control.pay();
    assert.equal(calls.length, 0);
    control.form.customer_phone = '+244 900 000 000';
    control.pay();
    assert.equal(calls[0].url, '/settings/billing/establishments');
    assert.equal(calls[0].options.onHttpException({status: 423, data: {code: 'confirm_password'}}), false);
    control.pay();
    control.finish(true);
    assert.equal(calls.length, 1);
    control.pay();
    assert.equal(calls.length, 2);
    assert.deepEqual(calls[1].payload, {
        customer_phone: '900000000', workspace_public_id: 'company-a',
        establishment_public_id: 'site-2', establishment_revision: 'site-review',
    });
    control.expired.value = true;
    control.pay();
    assert.equal(calls.length, 2);
    const readOnly = await render('components/billing/EstablishmentCheckout', { offer, gatewayAvailable: true });
    assert.match(readOnly, /Activar a verificação em dois passos/);
    assert.doesNotMatch(readOnly, /Continuar para a WiPay/);
    const page = await render('pages/Billing/Show', {
        ...identity, siteActivation: offer, plans: [], packages: [], subscription: null,
        activePayment: null, documentPacks: [], charges: [], canManage: true,
        gateway: { available: true, environment: 'production' },
    }, '/settings/billing?estabelecimento=site-2', 1280);
    assert.match(page, /Continuar para a WiPay/);
    assert.doesNotMatch(page, /Mudar ou renovar|Escolher plano|Comprar documentos extra/);
});
test('an owner can manage a site team but only eligible representatives can appear as approvers', async () => {
    const props = {
        workspace: { id: 'room', name: 'Empresa de teste' },
        company: 'legal-1',
        canInvite: true,
        selectedSite: null,
        sites: [
            { id: 'head', name: 'Sede', code: 'SEDE', active: true, head: true, version: 0, restricted: false, members: [] },
            { id: 'shop', name: 'Loja do Sul', code: 'SUL', active: true, head: false, version: 2, restricted: true, members: ['b', 'c'] },
            { id: 'warehouse', name: 'Armazém', code: 'CENTRO', active: true, head: false, version: 4, restricted: true, members: ['c'] },
        ],
        members: [
            { id: 'a', name: 'Ana Costa', email: 'ana@example.test', is_me: true, removable: false, eligible: true, role: 'Proprietário' },
            { id: 'b', name: 'Rita Luz', email: 'rita@example.test', is_me: false, removable: true, eligible: true, role: 'Administrador' },
            { id: 'c', name: 'Rui Dias', email: 'rui@example.test', is_me: false, removable: true, eligible: false, role: 'Administrador' },
        ],
        invitations: [{ id: 'new', email: 'novo@example.test', expires: '31/12/2026 12:00' }],
    };
    let team;
    const owner = await render('pages/Establishments/Representatives', props, '/estabelecimentos/representantes', 390, (state) => { team = state; });
    assert.match(owner, /Convidar administrador/);
    assert.match(owner, /Cancelar convite de novo@example.test/);
    assert.match(owner, /Sem representante disponível/);
    assert.match(owner, /Revogar acesso de Rita Luz/);
    assert.doesNotMatch(owner, /Revogar acesso de Ana Costa/);
    assert.match(owner, /guias de transporte/);
    team.edit(props.sites[1]);
    assert.deepEqual([...team.selection.members], ['b']);
    assert.equal(team.selection.version, 2);
    assert.equal(team.excludesMe.value, true);
    team.edit(props.sites[0]);
    assert.equal(team.selection.mode, 'company');
    assert.equal(team.selection.members.length, 0);
    assert.equal(team.excludesMe.value, false);
    const administrator = await render('pages/Establishments/Representatives', {
        ...props, canInvite: false, invitations: [],
        members: props.members.map((row) => ({ ...row, removable: false })),
    }, '/estabelecimentos/representantes', 1280);
    assert.match(administrator, /Gerir representantes de Loja do Sul/);
    assert.doesNotMatch(administrator, /Convidar administrador|Cancelar convite|Revogar acesso/);
});

test('registration and interrupted onboarding offer invitation review without creating a duplicate workspace', async () => {
    const id = '01KDYCDMVWAXDPNZ2P681QAX51';
    const register = await render('pages/Auth/Register', { invitation: id, googleEnabled: false }, '/register', 390);
    assert.match(register, /name="invitation"/);
    assert.doesNotMatch(register, /name="workspace_name"/);
    const resume = await render('pages/WorkspaceSetup', { invitations: [{ id, company: 'Oficina' }] }, '/workspace/setup', 390);
    assert.match(resume, /Rever convite/);
    assert.match(resume, new RegExp('/convites/' + id));
    assert.doesNotMatch(resume, /name="workspace_name"/);
    const generic = await render('pages/WorkspaceSetup', { invitations: [] }, '/workspace/setup', 390);
    assert.match(generic, /name="workspace_name"/);
    assert.doesNotMatch(generic, /Rever convite/);
    const switchCompany = await render('pages/CompanySetupHandoff', {
        company: { public_id: 'workspace_1', name: 'Oficina' },
        section: 'representatives', establishment: 'office',
    }, '/company-setup/workspace_1', 390);
    assert.match(switchCompany, /name="section" value="representatives"/);
    assert.match(switchCompany, /name="estabelecimento" value="office"/);
});

test('administrators only see an acceptance action after confirmation and never for an unavailable invitation', async () => {
    const invitation = { id: '01KDYCDMVWAXDPNZ2P681QAX51', company: 'Oficina', expires: '15/01/2027 17:20' };
    const screen = (enabled, confirmed, entry = invitation) =>
        render('pages/Auth/Invitation', { invitation: entry, twoFactor: { enabled, confirmed } }, '/convites/' + invitation.id, 390);
    const begin = await screen(false, false);
    assert.match(begin, /Activar autenticação em dois passos/);
    assert.doesNotMatch(begin, /Aceitar e entrar|name="code"/);
    const confirm = await screen(true, false);
    assert.match(confirm, /name="code"/);
    assert.doesNotMatch(confirm, /Aceitar e entrar/);
    const ready = await screen(true, true);
    assert.match(ready, /Aceitar e entrar na empresa/);
    assert.match(ready, new RegExp('/convites/' + invitation.id + '/aceitar'));
    const expired = await screen(true, true, null);
    assert.match(expired, /Convite indisponível/);
    assert.doesNotMatch(expired, /Aceitar e entrar|Oficina|name="code"/);
});
