import assert from 'node:assert/strict';
import { after, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { createInertiaApp } from '@inertiajs/vue3';
import {
    InvalidDomainError,
    NotSupportedError,
    PasskeyError,
    PasskeyExistsError,
    UserCancelledError,
} from '@laravel/passkeys';
import vue from '@vitejs/plugin-vue';
import { renderToString } from '@vue/server-renderer';
import { createServer } from 'vite';
import { createSSRApp, h } from 'vue';

const server = await createServer({
    configFile: false,
    cacheDir: 'node_modules/.vite-tests/auth-ui',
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

test('passkey prompts explain the next step in Portuguese without exposing provider messages', async () => {
    const { passkeyMessage } = await server.ssrLoadModule(
        '/resources/js/lib/passkey-message.ts',
    );
    const cancelled = new UserCancelledError();
    assert.match(
        passkeyMessage(cancelled, 'login'),
        /cancelada.*palavra-passe/,
    );
    assert.match(passkeyMessage(cancelled, 'register'), /Criação cancelada/);
    assert.match(
        passkeyMessage(new PasskeyExistsError(), 'register'),
        /Já existe uma chave/,
    );
    assert.match(
        passkeyMessage(new NotSupportedError(), 'login'),
        /navegador.*palavra-passe/,
    );
    assert.match(
        passkeyMessage(new NotSupportedError(), 'register'),
        /navegador compatível/,
    );

    for (const action of ['login', 'register']) {
        const domain = passkeyMessage(
            new InvalidDomainError('example.invalid'),
            action,
        );
        assert.match(domain, /endereço/);
        assert.doesNotMatch(domain, /example.invalid|localhost/);
        const message = passkeyMessage(
            new PasskeyError('Invalid response 419'),
            action,
        );
        assert.match(message, /^Não foi possível/);
        assert.doesNotMatch(message, /Invalid response|419/);
    }
});

const screens = [
    ['Login', ['email', 'password', 'remember']],
    [
        'Register',
        [
            'name',
            'workspace_name',
            'email',
            'password',
            'password_confirmation',
        ],
    ],
    ['ForgotPassword', ['email']],
    ['ResetPassword', ['email', 'password', 'password_confirmation', 'token']],
    ['ConfirmPassword', ['password']],
    ['TwoFactorChallenge', ['code']],
    ['VerifyEmail', []],
];

for (const [name, fields] of screens) {
    test(`the ${name} screen renders its form and legal navigation in the shared layout`, async () => {
        const { default: Screen } = await server.ssrLoadModule(
            `/resources/js/pages/Auth/${name}.vue`,
        );
        const response = await createInertiaApp({
            page: {
                component: name,
                props: {
                    errors: {},
                    flash: {},
                    auth: {
                        user: { name: 'Demo', email: 'demo@example.test' },
                    },
                    legal: {
                        links: [
                            { slug: 'termos', label: 'Termos e Condições' },
                        ],
                    },
                    canResetPassword: true,
                    googleEnabled: false,
                    email: 'demo@example.test',
                    token: 'test-reset-token',
                },
                url: `/auth/${name}`,
                version: 'test',
                clearHistory: false,
                encryptHistory: false,
            },
            resolve: () => Screen,
            setup: ({ App, props, plugin }) =>
                createSSRApp({ render: () => h(App, props) }).use(plugin),
            render: renderToString,
        });

        assert.equal((response.body.match(/<h1\b/g) ?? []).length, 1);
        assert.match(response.body, /<form\b[^>]*method="post"/i);
        assert.match(response.body, /href="\/termos"/);
        assert.match(response.body, /Saltar para o conteúdo/);
        assert.match(response.body, /Empresa de demonstração/);
        assert.match(response.body, /baia-1440\.webp 1440w/);
        assert.match(response.body, /baia-noite-1440\.webp 1440w/);
        assert.match(
            response.body,
            /aria-controls="access-example" aria-expanded="false"/,
        );
        assert.doesNotMatch(
            response.body,
            /Sem cartão|Sessão protegida e auditável/,
        );

        for (const field of fields) {
            assert.ok(
                response.body.includes(`name="${field}"`),
                `Missing field: ${field}`,
            );
        }

        assert.doesNotMatch(response.body, /Software certificado/);

        if (['Login', 'ConfirmPassword', 'ResetPassword'].includes(name)) {
            assert.match(response.body, /aria-controls="password"/);
            assert.match(response.body, /type="password"/);
            assert.match(
                response.body,
                /autocomplete="(?:current|new)-password"/,
            );
            assert.match(response.body, /data-auth-autofocus/);

            if (name === 'ResetPassword') {
                assert.match(
                    response.body,
                    /aria-controls="password-confirmation"/,
                );
                assert.equal(
                    (response.body.match(/type="password"/g) ?? []).length,
                    2,
                );
            }
        }

        if (name === 'Register') {
            const form = response.body;
            const hint = form.indexOf('id="password-hint"');
            const confirmation = form.indexOf('id="password-confirmation"');

            assert.ok(hint > 0 && hint < confirmation);
            assert.match(
                form,
                /aria-controls="password password-confirmation"/,
            );
            assert.match(form, /aria-describedby="password-hint"/);
            assert.match(
                form,
                /name="password_confirmation"[^>]+enterkeyhint="done"/,
            );
            assert.equal(
                (form.match(/autocomplete="new-password"/g) ?? []).length,
                2,
            );
            assert.equal((form.match(/autocorrect="off"/g) ?? []).length, 2);
            assert.match(form, /name="name"[^>]+data-auth-autofocus/);
        }

        if (name === 'TwoFactorChallenge') {
            // One box per digit, one hidden field carrying the whole code, and
            // only the first box offered to the phone's code autofill.
            assert.equal(
                (response.body.match(/aria-label="Dígito \d de 6"/g) ?? [])
                    .length,
                6,
            );
            assert.match(response.body, /type="hidden" name="code"/);
            assert.equal(
                (response.body.match(/autocomplete="one-time-code"/g) ?? [])
                    .length,
                1,
            );
        }

        if (name === 'ConfirmPassword') {
            assert.match(response.body, /href="\/dashboard"[^]*?Voltar à app/);
        }
    });
}

test('the public entry page renders without unresolved components', async () => {
    const { default: Landing } = await server.ssrLoadModule(
        '/resources/js/pages/Landing.vue',
    );
    const warnings = [];
    const response = await createInertiaApp({
        page: {
            component: 'Landing',
            props: {
                errors: {},
                auth: { user: null },
                plans: [],
                packages: [],
                trialDays: 14,
                provinceCount: 21,
                contact: { support_email: null, company: null },
                footer: { whatsapp: null, networks: [], payments: [] },
                legal: { links: [] },
            },
            url: '/',
            version: 'test',
            clearHistory: false,
            encryptHistory: false,
        },
        resolve: () => Landing,
        setup: ({ App, props, plugin }) => {
            const app = createSSRApp({ render: () => h(App, props) }).use(
                plugin,
            );
            app.config.warnHandler = (message) => warnings.push(message);

            return app;
        },
        render: renderToString,
    });

    assert.match(response.body, /Comece grátis/);
    assert.match(response.body, /href="\/partilhar"/);
    assert.doesNotMatch(response.body, /aria-label="Meios de pagamento"/);
    assert.match(
        response.body,
        /Emita facturas electrónicas, acompanhe os pagamentos/,
    );
    assert.doesNotMatch(
        response.body,
        /sem cartão|Emita facturas electrónicas em Angola/i,
    );
    assert.deepEqual(warnings, []);
});
