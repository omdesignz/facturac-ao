import assert from 'node:assert/strict';
import { test, after } from 'node:test';
import { fileURLToPath } from 'node:url';
import vue from '@vitejs/plugin-vue';
import { renderToString } from '@vue/server-renderer';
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
const { default: StaffProgress } = await server.ssrLoadModule(
    '/resources/js/components/HomologationProgress.vue',
);

const { default: Progress } = await server.ssrLoadModule(
    '/resources/js/components/CompanySetupProgress.vue',
);

for (const [step, anchor] of [
    ['association', 'taxpayer-association'],
    ['verification', 'connection-check'],
    ['series', 'authorized-series'],
]) {
    test(`the ${step} action opens its exact section from another page`, async () => {
        const html = await renderToString(
            createSSRApp({
                render: () =>
                    h(StaffProgress, {
                        progress: {
                            ready_for_draft: false,
                            environment: 'homologation',
                            production_ready: false,
                            next_step: step,
                            items: [],
                        },
                    }),
            }),
        );
        assert.ok(html.includes(`href="/support/agt#${anchor}"`));
        assert.ok(html.includes('Homologação'));
    });
}

for (const [next, state, label, href] of [
    ['company', null, 'Completar dados da empresa', '#company-profile'],
    ['office', null, 'Completar dados da empresa', '#company-profile'],
    ['security', 'new', 'Activar dois factores', '/settings/security'],
    ['key', 'new', 'Obter e verificar chave', '/agt/taxpayer-keys'],
    ['key', 'proved', 'Verificar com a AGT', '/agt/taxpayer-keys'],
    ['series', 'confirmed', 'Escolher ano da série', '/agt/taxpayer-keys'],
    ['series', 'connected', 'Ver séries e assinatura', '/agt/connection'],
    ['billing', 'connected', 'Ver planos e códigos', '/settings/billing'],
    [
        'draft',
        'connected',
        'Preparar factura',
        '/documents/invoices/create?type=FT',
    ],
    ['permission', null, 'Aprovação do representante', null],
    ['unavailable', 'connected', 'Emissão temporariamente indisponível', null],
]) {
    test(
        'customer setup shows only the safe next production action for ' +
            next +
            ' ' +
            state,
        async () => {
            const ready = next === 'draft';
            const items = [
                'company',
                'office',
                'security',
                'key',
                'series',
            ].map((key) => ({ key, label: key, done: ready }));
            const html = await renderToString(
                createSSRApp(Progress, {
                    onCompanyPage: true,
                    progress: {
                        next_step: next,
                        production_ready: ready,
                        items,
                    },
                    taxpayerKeyState: state,
                }),
            );
            assert.ok(html.includes(label));
            assert.match(html, /aria-label="Progresso de configuração"/);

            if (items.some((item) => item.key === next)) {
                assert.match(html, /aria-current="step"/);
            }

            assert.doesNotMatch(
                html,
                /homologa|ambiente de testes|apoio Facturac|API do produtor|support\/agt|method="post"/i,
            );

            if (href) {
                assert.ok(html.includes('href="' + href + '"'));
            } else {
                assert.doesNotMatch(html, /href=/);
            }

            if (ready) {
                assert.match(html, /5 de 5 etapas concluídas/);
            } else {
                assert.doesNotMatch(
                    html,
                    /pronta para facturar|Preparar factura/,
                );
            }
        },
    );
}
