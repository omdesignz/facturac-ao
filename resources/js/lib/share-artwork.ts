export const publicLink = 'https://facturac.ao/';
export const featured = [
    {
        id: 'negocio',
        name: 'Negócio',
        alt: 'Facturação na palma da mão. Uma empresária consulta o telemóvel no seu café.',
        caption:
            'Emita facturas electrónicas pelo telemóvel ou pelo computador com o facturac.',
        asset: '/brand/studio-negocio.webp',
    },
    {
        id: 'empresa',
        name: 'Empresa',
        alt: 'Uma empresa. Várias lojas. Uma só conta. Fachada curva de um edifício ao entardecer.',
        caption:
            'A sua empresa tem mais de um estabelecimento? No facturac, pode gerir as séries de cada local e acompanhar a facturação numa só conta.',
        asset: '/brand/studio-empresa.webp',
    },
    {
        id: 'hoje',
        name: 'Hoje',
        alt: 'As vendas do dia, à vista. A vista móvel do facturac com dados de demonstração.',
        caption:
            'Veja quanto facturou, quanto tem a receber e o que está em atraso. Tudo no ecrã Hoje do facturac.',
        asset: '/images/landing/iphone-today.webp',
    },
    {
        id: 'oficio',
        name: 'Ofício',
        alt: 'Facturação à medida do seu negócio. As mãos de um alfaiate cortam um tecido verde.',
        caption:
            'Do primeiro orçamento à factura, acompanhe cada trabalho no facturac.',
        asset: '/brand/studio-oficio.webp',
    },
    {
        id: 'pagamentos',
        name: 'Pagamentos',
        alt: 'Meios de pagamento dos planos do facturac. Telemóvel ao balcão e marcas de pagamento da WiPay em Angola.',
        caption:
            'Escolha o plano do facturac e consulte na WiPay as opções disponíveis para o seu pagamento em Angola.',
        asset: '/brand/studio-pagamentos.webp',
    },
    {
        id: 'angola',
        name: 'Angola',
        alt: 'Facturação electrónica em Angola. Composição tipográfica a dourado sobre preto.',
        caption:
            'Conhece alguém com um negócio em Angola? Partilhe o facturac, software de facturação electrónica.',
        asset: '',
    },
] as const;

export const features = [
    {
        id: 'caixa-agt',
        name: 'Caixa AGT',
        alt: 'Da Caixa AGT às despesas. Revisão de duas facturas de demonstração antes da importação.',
        caption:
            'Consulte as facturas recebidas na Caixa AGT, confira os dados e escolha quais quer importar como despesas.',
        asset: '/brand/guide-phone-expense-review.png',
    },
    {
        id: 'stock',
        name: 'Stock',
        alt: 'O que repor e a quem comprar. Um comerciante confere a cerâmica na sua loja.',
        caption:
            'Receba alertas de stock baixo e compare os preços que pagou a cada fornecedor antes de voltar a comprar.',
        asset: '/brand/studio-stock.webp',
    },
    {
        id: 'balcao',
        name: 'Balcão',
        alt: 'Vendas ao balcão. Ponto de venda do facturac com dados de demonstração.',
        caption:
            'Escolha os artigos, registe o pagamento e confira o troco no ponto de venda do facturac.',
        asset: '/images/landing/till-1440.webp',
    },
    {
        id: 'documentos',
        name: 'Documentos',
        alt: 'Sete tipos de documento. Factura, factura/recibo, talão de venda, factura genérica, recibo, nota de crédito e nota de débito.',
        caption:
            'Da factura ao recibo, emita sete tipos de documento no facturac. Cada tipo requer uma série própria autorizada pela AGT.',
        asset: '',
    },
    {
        id: 'cobrancas',
        name: 'Cobranças',
        alt: 'Quem ainda não pagou? Consulta de saldos e valores vencidos no telemóvel com dados de demonstração.',
        caption:
            'Saiba quanto tem a receber e quais as facturas em atraso. Organize os lembretes de cobrança por cliente.',
        asset: '/images/landing/android-debts.webp',
    },
    {
        id: 'gestao',
        name: 'Gestão',
        alt: 'Facturas e cobranças, lado a lado. Painel do facturac com dados de demonstração.',
        caption:
            'Consulte as vendas e saiba quais são as facturas por cobrar com o facturac.',
        asset: '/images/landing/today-1440.webp',
    },
] as const;

export const formats = [
    { name: 'Quadrado', ratio: '1:1', width: 1080, height: 1080 },
    { name: 'Vertical', ratio: '4:5', width: 1080, height: 1350 },
    { name: 'Story', ratio: '9:16', width: 1080, height: 1920 },
    { name: 'Paisagem', ratio: '1,91:1', width: 1200, height: 630 },
] as const;

export type Artwork = (typeof featured)[number] | (typeof features)[number];
export type ShareFormat = (typeof formats)[number];
type Context = CanvasRenderingContext2D;

async function image(src: string) {
    const asset = new Image();
    asset.src = src;
    await asset.decode();

    return asset;
}

export async function loadArtwork(
    templates: readonly Artwork[],
    payments: readonly { url: string }[],
) {
    const photos = new Map<string, HTMLImageElement>();
    const [light, dark, methods] = await Promise.all([
        image('/brand/facturac-ao.svg'),
        image('/brand/facturac-ao-dark.svg'),
        templates.some((t) => t.id === 'pagamentos')
            ? Promise.all(payments.map((p) => image(p.url))).catch(() => [])
            : [],
        document.fonts.load('500 92px Inter', 'Facturação electrónica'),
        document.fonts.load('400 28px Inter', 'Angola'),
        ...templates
            .filter((t) => t.asset)
            .map(async (template) => {
                try {
                    photos.set(template.id, await image(template.asset));
                } catch {
                    /* Other designs remain available offline. */
                }
            }),
    ]);

    return { light, dark, photos, methods };
}

function cover(
    ctx: Context,
    asset: HTMLImageElement,
    x: number,
    y: number,
    width: number,
    height: number,
    alignX = 0.5,
    alignY = 0.5,
) {
    const scale = Math.max(
        width / asset.naturalWidth,
        height / asset.naturalHeight,
    );
    const w = width / scale,
        h = height / scale;
    ctx.drawImage(
        asset,
        (asset.naturalWidth - w) * alignX,
        (asset.naturalHeight - h) * alignY,
        w,
        h,
        x,
        y,
        width,
        height,
    );
}

function text(
    ctx: Context,
    lines: string[],
    x: number,
    y: number,
    size: number,
    limit: number,
    colour: string,
    style: 'title' | 'body' | 'serif' = 'title',
) {
    const body = style === 'body';
    ctx.fillStyle = colour;
    const font =
        style === 'serif'
            ? 'Georgia, "Times New Roman", serif'
            : 'Inter, sans-serif';
    function setFont(px: number) {
        ctx.font = (style === 'title' ? '500 ' : '400 ') + px + 'px ' + font;

        if ('letterSpacing' in ctx) {
            ctx.letterSpacing = -px * (body ? 0.015 : 0.048) + 'px';
        }
    }
    setFont(size);
    const longest = Math.max(
        ...lines.map((line) => ctx.measureText(line).width),
    );

    if (longest > limit) {
        size *= limit / longest;
        setFont(size);
    }

    lines.forEach((line, i) =>
        ctx.fillText(line, x, y + i * size * (body ? 1.32 : 1.04)),
    );
}

function wordmark(
    ctx: Context,
    logo: HTMLImageElement,
    x: number,
    y: number,
    width: number,
) {
    ctx.drawImage(logo, x, y, width, (width * 80.4) / 524);
}

function screen(
    ctx: Context,
    asset: HTMLImageElement,
    x: number,
    y: number,
    width: number,
    mobile: boolean,
) {
    const scale = width / asset.naturalWidth;
    const height = asset.naturalHeight * scale;
    const r = width * (mobile ? 0.095 : 0.017);
    const depth = mobile ? width * 0.03 : width * 0.006;
    ctx.save();
    const shadowScale = ctx.getTransform().a;
    ctx.shadowColor = '#080a143d';
    ctx.shadowBlur = 65 * shadowScale;
    ctx.shadowOffsetY = 30 * shadowScale;

    function frame(inset: number, colour: string) {
        ctx.fillStyle = colour;
        ctx.beginPath();
        ctx.roundRect(
            x - inset,
            y - inset,
            width + inset * 2,
            height + inset * 2,
            r + inset,
        );
        ctx.fill();
    }
    frame(depth, mobile ? '#7b7975' : '#ffffff');
    ctx.shadowColor = 'transparent';

    if (mobile) {
        frame(depth * 0.88, '#252526');
        frame(depth * 0.74, '#07070a');
    }

    frame(0, '#fff');
    ctx.clip();
    ctx.drawImage(asset, x, y, width, height);
    ctx.restore();
}

function business(
    ctx: Context,
    photo: HTMLImageElement,
    logo: HTMLImageElement,
    w: number,
    h: number,
) {
    const story = h === 1920;
    const landscape = w === 1200;
    const ivory = '#fffaf1';

    if (story) {
        cover(ctx, photo, 0, 0, w, 1350);
        const shade = ctx.createLinearGradient(0, 1120, 0, 1350);
        shade.addColorStop(0, '#20120c00');
        shade.addColorStop(1, '#20120c');
        ctx.fillStyle = shade;
        ctx.fillRect(0, 1120, w, 230);
        ctx.fillStyle = '#20120c';
        ctx.fillRect(0, 1350, w, h - 1350);
        wordmark(ctx, logo, 76, 210, 302);
        text(
            ctx,
            ['Facturação na', 'palma da mão.'],
            72,
            1440,
            108,
            930,
            ivory,
        );
        text(
            ctx,
            ['Emita facturas electrónicas pelo telemóvel.'],
            76,
            1655,
            34,
            930,
            '#ebd3b9',
            'body',
        );

        return;
    }

    if (landscape) {
        cover(ctx, photo, 535, 0, 665, h, 1, 0.41);
        const shade = ctx.createLinearGradient(535, 0, 781, 0);
        shade.addColorStop(0, '#21130e');
        shade.addColorStop(1, '#21130e00');
        ctx.fillStyle = shade;
        ctx.fillRect(535, 0, 246, h);
        ctx.fillStyle = '#21130e';
        ctx.fillRect(0, 0, 535, h);
    } else {
        cover(ctx, photo, 0, 0, w, h, 0.5, 0.5);
    }

    wordmark(
        ctx,
        logo,
        landscape ? 64 : 74,
        landscape ? 60 : 77,
        landscape ? 252 : 273,
    );
    text(
        ctx,
        ['Facturação', 'na palma', 'da mão.'],
        landscape ? 60 : 69,
        landscape ? 230 : h * 0.28,
        landscape ? 82 : 93,
        landscape ? 545 : 510,
        ivory,
    );
    text(
        ctx,
        ['Emita facturas', 'electrónicas.'],
        landscape ? 64 : 74,
        h - (landscape ? 102 : 132),
        landscape ? 27 : 33,
        286,
        '#ffdea3',
        'body',
    );
}

function corporate(
    ctx: Context,
    photo: HTMLImageElement,
    logo: HTMLImageElement,
    w: number,
    h: number,
) {
    const story = h === 1920;
    const landscape = w === 1200;
    cover(ctx, photo, 0, 0, w, h, 0.12, 0.08);
    const top = story ? 210 : landscape ? 55 : 76;
    const left = landscape ? 66 : 76;
    wordmark(ctx, logo, left, top, landscape ? 230 : 278);
    text(
        ctx,
        ['Uma empresa.', 'Várias lojas.', 'Uma só conta.'],
        left - 4,
        top + (landscape ? 165 : story ? 335 : 193),
        landscape ? 76 : 94,
        landscape ? 577 : 614,
        '#f8faff',
    );
    text(
        ctx,
        ['Facture por', 'estabelecimento.'],
        left,
        top + (landscape ? 427 : story ? 750 : 575),
        landscape ? 27 : 32,
        382,
        '#ffda9d',
        'body',
    );
}

function craft(
    ctx: Context,
    photo: HTMLImageElement,
    logo: HTMLImageElement,
    w: number,
    h: number,
) {
    ctx.fillStyle = '#f8f4e7';
    ctx.fillRect(0, 0, w, h);
    const green = '#173e2e';

    if (w === 1200) {
        cover(ctx, photo, 606, 0, 594, h, 0.58);
        wordmark(ctx, logo, 62, 64, 244);
        text(
            ctx,
            ['Facturação', 'à medida do', 'seu negócio.'],
            58,
            277,
            86,
            511,
            green,
            'serif',
        );

        return;
    }

    const story = h === 1920;
    const edge = 66;
    const top = story ? 206 : 65;
    wordmark(ctx, logo, edge, top, 263);
    text(
        ctx,
        ['Do orçamento à factura'],
        w - 394,
        top + 32,
        27,
        328,
        green,
        'body',
    );
    const end = h - (story ? 570 : 337);
    cover(
        ctx,
        photo,
        edge,
        top + 101,
        w - edge * 2,
        end - top - 101,
        0.55,
        0.44,
    );
    text(
        ctx,
        ['Facturação à medida', 'do seu negócio.'],
        edge - 4,
        end + 135,
        99,
        w - edge * 2,
        green,
        'serif',
    );
}

function mobile(
    ctx: Context,
    photo: HTMLImageElement,
    logo: HTMLImageElement,
    w: number,
    h: number,
) {
    const light = ctx.createLinearGradient(0, 0, w, h);
    light.addColorStop(0, '#fffdf7');
    light.addColorStop(1, '#e3ddd2');
    ctx.fillStyle = light;
    ctx.fillRect(0, 0, w, h);
    const story = h === 1920;
    const landscape = w === 1200;
    const top = story ? 210 : landscape ? 60 : 76;
    const left = landscape ? 66 : 76;
    wordmark(ctx, logo, left, top, 268);

    if (story) {
        text(
            ctx,
            ['As vendas do dia,', 'à vista.'],
            left - 4,
            442,
            97,
            935,
            '#1b1b19',
        );
        screen(ctx, photo, 292, 651, 496, true);
    } else {
        const width = landscape ? 272 : 438;
        screen(
            ctx,
            photo,
            landscape ? 765 : 556,
            (h - (width * photo.naturalHeight) / photo.naturalWidth) / 2,
            width,
            true,
        );
        text(
            ctx,
            ['As vendas', 'do dia,', 'à vista.'],
            left - 5,
            landscape ? 243 : h * 0.39,
            landscape ? 84 : 94,
            landscape ? 562 : 442,
            '#1b1b19',
        );
    }

    text(
        ctx,
        ['Dados de demonstração'],
        left,
        h - (story ? 196 : landscape ? 59 : 76),
        23,
        395,
        '#57544e',
        'body',
    );
}

function desktop(
    ctx: Context,
    photo: HTMLImageElement,
    logo: HTMLImageElement,
    w: number,
    h: number,
) {
    const landscape = w === 1200;
    const story = h === 1920;
    const top = story ? 205 : landscape ? 57 : 68;
    const left = landscape ? 65 : 72;
    ctx.fillStyle = '#e2e9f6';
    ctx.fillRect(0, 0, w, h);
    wordmark(ctx, logo, left, top, 263);

    if (landscape) {
        text(
            ctx,
            ['Facturas e', 'cobranças,', 'lado a lado.'],
            left - 3,
            220,
            75,
            438,
            '#14223e',
        );
        screen(ctx, photo, 548, 130, 591, false);
    } else {
        const y = story ? 420 : h === 1350 ? 296 : 219;
        text(
            ctx,
            ['Facturas e cobranças,', 'lado a lado.'],
            left - 4,
            y,
            story ? 93 : 84,
            940,
            '#14223e',
        );
        const imageY = story ? 867 : h === 1350 ? 550 : 389;
        screen(ctx, photo, left, imageY, w - 2 * left, false);
    }

    text(
        ctx,
        ['Dados de demonstração'],
        left,
        h - (story ? 221 : landscape ? 57 : h === 1350 ? 85 : 46),
        23,
        395,
        '#435571',
        'body',
    );
}

function typePoster(
    ctx: Context,
    logo: HTMLImageElement,
    w: number,
    h: number,
) {
    const landscape = w === 1200;
    const top = h === 1920 ? 210 : landscape ? 60 : 78;
    ctx.fillStyle = '#171715';
    ctx.fillRect(0, 0, w, h);
    wordmark(ctx, logo, 77, top, landscape ? 245 : 277);
    text(
        ctx,
        ['Facturação', 'electrónica', 'em Angola.'],
        70,
        top + (landscape ? 183 : h === 1920 ? 320 : 208),
        landscape ? 103 : 127,
        landscape ? 615 : 836,
        '#ffefcc',
    );
    const golden = ctx.createLinearGradient(0, h, w, h * 0.4);
    golden.addColorStop(0, '#875328');
    golden.addColorStop(0.58, '#fac254');
    golden.addColorStop(1, '#ffeaca');
    ctx.strokeStyle = golden;
    ctx.lineWidth = 2;

    for (let i = 0; i < 38; i++) {
        const edge = i * 10;
        ctx.beginPath();

        if (landscape) {
            ctx.moveTo(642 + edge, 680);
            ctx.bezierCurveTo(
                795 + edge,
                477 - i * 4,
                628 + edge,
                178,
                991 + edge,
                -30,
            );
        } else {
            ctx.moveTo(-44, h * 0.73 + edge);
            ctx.bezierCurveTo(
                386,
                h * 0.56 + edge,
                708 + i * 9,
                h * 0.974 + edge,
                1131,
                h * 0.472 + edge,
            );
        }

        ctx.stroke();
    }
}

function methodsGrid(
    ctx: Context,
    logos: HTMLImageElement[],
    x: number,
    y: number,
    w: number,
    h: number,
) {
    if (!logos.length) {
        throw new Error('Meios de pagamento indisponíveis.');
    }

    const cols = logos.length > 6 ? 4 : Math.min(logos.length, 3);
    const rows = Math.ceil(logos.length / cols);
    const column = w / cols,
        row = h / rows;
    logos.forEach((logo, i) => {
        const col = i % cols,
            line = Math.floor(i / cols);
        const ratio = logo.naturalWidth / logo.naturalHeight;
        const maxW = Math.min(column * 0.81, w * 0.34);
        const maxH = Math.min(row * 0.71, w * 0.091);
        const scaledWidth = Math.min(maxW, maxH * ratio);
        const offset = (cols - Math.min(cols, logos.length - line * cols)) / 2;
        ctx.drawImage(
            logo,
            x + column * (col + 0.5 + offset) - scaledWidth / 2,
            y + row * (line + 0.5) - scaledWidth / ratio / 2,
            scaledWidth,
            scaledWidth / ratio,
        );
    });
}

function payments(
    ctx: Context,
    photo: HTMLImageElement,
    logo: HTMLImageElement,
    w: number,
    h: number,
    methods: HTMLImageElement[],
) {
    const landscape = w === 1200,
        story = h === 1920;
    const ink = '#153323';
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, w, h);

    if (landscape) {
        cover(ctx, photo, 642, 0, 558, h, 0.515, 0.5);
        wordmark(ctx, logo, 60, 55, 241);
        text(ctx, ['Planos e pacotes'], 62, 179, 25, 389, ink, 'body');
        text(ctx, ['Pagamentos', 'via WiPay.'], 57, 265, 90, 536, ink, 'serif');
        methodsGrid(ctx, methods, 40, 406, 563, 178);

        return;
    }

    const edge = 66,
        top = story ? 210 : 67;
    const baseline = story ? 1286 : h === 1350 ? 964 : 739;
    const end = baseline - 139;
    wordmark(ctx, logo, edge, top, 270);
    text(
        ctx,
        ['Planos e pacotes'],
        w - edge - 260,
        top + 34,
        32,
        260,
        ink,
        'body',
    );
    cover(
        ctx,
        photo,
        edge,
        top + 100,
        w - edge * 2,
        end - top - 100,
        0.5,
        0.32,
    );
    text(
        ctx,
        ['Pagamentos via WiPay.'],
        edge - 4,
        baseline,
        100,
        w - edge * 2 + 8,
        ink,
        'serif',
    );
    methodsGrid(
        ctx,
        methods,
        46,
        baseline + 57,
        w - 92,
        story ? 310 : h === 1350 ? 247 : 221,
    );
}

function stock(
    ctx: Context,
    photo: HTMLImageElement,
    logo: HTMLImageElement,
    w: number,
    h: number,
) {
    const landscape = w === 1200,
        story = h === 1920;
    const ink = '#faf0dd';
    ctx.fillStyle = '#182328';
    ctx.fillRect(0, 0, w, h);

    if (landscape) {
        cover(ctx, photo, 620, 0, w - 620, h, 0.51, 0.5);
        wordmark(ctx, logo, 62, 62, 248);
        text(
            ctx,
            ['O que repor', 'e a quem', 'comprar.'],
            58,
            241,
            86,
            521,
            ink,
        );
        text(
            ctx,
            ['Stock e fornecedores'],
            61,
            563,
            29,
            486,
            '#edbb8f',
            'body',
        );

        return;
    }

    const top = story ? 210 : 68;
    const bottom = h - (story ? 252 : 75);
    cover(ctx, photo, 0, 0, w, h, 0.48, 0.26);
    const shade = ctx.createLinearGradient(0, 0, 0, h);
    shade.addColorStop(0, '#10100fe3');
    shade.addColorStop(0.29, '#10100f00');
    shade.addColorStop(0.53, '#0c101200');
    shade.addColorStop(0.91, '#0c1012d9');
    shade.addColorStop(1, '#0c1012f0');
    ctx.fillStyle = shade;
    ctx.fillRect(0, 0, w, h);
    wordmark(ctx, logo, 72, top, 270);
    text(
        ctx,
        ['Stock e fornecedores'],
        w - 406,
        top + 32,
        32,
        339,
        ink,
        'body',
    );
    text(
        ctx,
        ['O que repor e', 'a quem comprar.'],
        67,
        bottom - 110,
        106,
        w - 134,
        ink,
    );
}

function register(
    ctx: Context,
    photo: HTMLImageElement,
    logo: HTMLImageElement,
    w: number,
    h: number,
) {
    const landscape = w === 1200,
        story = h === 1920;
    const top = story ? 208 : landscape ? 60 : 74;
    ctx.fillStyle = '#192e43';
    ctx.fillRect(0, 0, w, h);
    wordmark(ctx, logo, 66, top, 263);

    if (landscape) {
        text(ctx, ['Vendas', 'ao balcão.'], 60, 302, 90, 466, '#fff6df');
        screen(ctx, photo, 544, 126, 595, false);
    } else {
        const y = story ? 465 : h === 1350 ? 300 : 235;
        text(
            ctx,
            story ? ['Vendas', 'ao balcão.'] : ['Vendas ao balcão.'],
            61,
            y,
            story ? 119 : 106,
            w - 123,
            '#fff6df',
        );
        screen(
            ctx,
            photo,
            67,
            story ? 796 : h === 1350 ? 482 : 350,
            w - 134,
            false,
        );
    }

    text(
        ctx,
        ['Dados de demonstração'],
        67,
        h - (story ? 228 : landscape ? 57 : 63),
        23,
        395,
        '#ccdae3',
        'body',
    );
}

function inbox(
    ctx: Context,
    photo: HTMLImageElement,
    logo: HTMLImageElement,
    w: number,
    h: number,
) {
    const landscape = w === 1200,
        story = h === 1920;
    const top = story ? 203 : landscape ? 56 : 64;
    const edge = landscape ? 62 : 68;
    const ink = '#142b22';
    ctx.fillStyle = '#e3eddf';
    ctx.fillRect(0, 0, w, h);
    wordmark(ctx, logo, edge, top, 264);

    if (story) {
        text(
            ctx,
            ['Da Caixa AGT', 'às despesas.'],
            edge - 6,
            423,
            110,
            w - edge * 2,
            ink,
            'serif',
        );
        screen(ctx, photo, 250, 648, 580, false);
    } else {
        text(
            ctx,
            ['Da Caixa AGT', 'às despesas.'],
            edge - 4,
            landscape ? 285 : h * 0.48,
            landscape ? 90 : 80,
            landscape ? 596 : 466,
            ink,
            'serif',
        );
        const imageWidth = landscape ? 294 : 449;
        screen(
            ctx,
            photo,
            landscape ? 753 : w - edge - imageWidth,
            (h - (imageWidth * photo.naturalHeight) / photo.naturalWidth) / 2,
            imageWidth,
            false,
        );
    }

    text(
        ctx,
        ['Dados de demonstração'],
        edge,
        h - (story ? 200 : landscape ? 57 : 71),
        23,
        382,
        '#365340',
        'body',
    );
}

function receivables(
    ctx: Context,
    photo: HTMLImageElement,
    logo: HTMLImageElement,
    w: number,
    h: number,
) {
    const story = h === 1920,
        landscape = w === 1200,
        left = landscape ? 62 : 72;
    const top = story ? 210 : landscape ? 58 : 71;
    ctx.fillStyle = '#fbdfbd';
    ctx.fillRect(0, 0, w, h);
    wordmark(ctx, logo, left, top, 263);

    if (story) {
        text(
            ctx,
            ['Quem ainda não pagou?'],
            left - 4,
            483,
            105,
            w - 2 * left,
            '#452210',
        );
        screen(ctx, photo, 292, 606, 496, true);
    } else {
        text(
            ctx,
            ['Quem ainda', 'não pagou?'],
            left - 5,
            landscape ? 283 : h * 0.47,
            landscape ? 92 : 87,
            landscape ? 606 : 420,
            '#452210',
        );
        const width = landscape ? 252 : 424;
        screen(
            ctx,
            photo,
            landscape ? 764 : 558,
            (h - (width * photo.naturalHeight) / photo.naturalWidth) / 2,
            width,
            true,
        );
    }

    text(
        ctx,
        ['Dados de demonstração'],
        left,
        h - (story ? 192 : landscape ? 55 : 71),
        23,
        385,
        '#724321',
        'body',
    );
}

function documentIndex(
    ctx: Context,
    logo: HTMLImageElement,
    w: number,
    h: number,
) {
    const landscape = w === 1200,
        story = h === 1920;
    const top = story ? 209 : landscape ? 60 : 69;
    const left = landscape ? 64 : 70;
    const blue = '#163c92';
    ctx.fillStyle = '#faf9f3';
    ctx.fillRect(0, 0, w, h);
    wordmark(ctx, logo, left, top, 258);
    text(
        ctx,
        landscape
            ? ['Sete tipos de', 'documento.']
            : ['Sete tipos de documento.'],
        left - 3,
        landscape ? 310 : story ? 484 : h === 1350 ? 300 : 232,
        landscape ? 79 : 90,
        landscape ? 495 : w - left * 2,
        blue,
        'serif',
    );
    const x = landscape ? 634 : left;
    const start = landscape ? top + 12 : story ? 672 : h === 1350 ? 449 : 330;
    const step = (h - start - (landscape ? 50 : story ? 222 : 60)) / 7;
    const size = landscape ? 29 : story ? 46 : 37;
    const items = [
        ['FT', 'Factura'],
        ['FR', 'Factura/Recibo'],
        ['TV', 'Talão de venda'],
        ['GF', 'Factura genérica'],
        ['RG', 'Recibo'],
        ['NC', 'Nota de crédito'],
        ['ND', 'Nota de débito'],
    ];
    items.forEach(([code, label], i) => {
        const y = start + i * step;
        ctx.fillStyle = '#2d47773b';
        ctx.fillRect(x, y, w - x - left, 1.5);
        const baseline = y + step / 2 + size * 0.33;
        text(ctx, [code], x, baseline, size, 112, blue);
        text(
            ctx,
            [label],
            x + (landscape ? 113 : 178),
            baseline,
            size,
            w - x - left - (landscape ? 120 : 180),
            '#17243c',
            'body',
        );
    });
}

export function paintArtwork(
    template: Artwork,
    format: ShareFormat,
    assets: Awaited<ReturnType<typeof loadArtwork>>,
    thumbnail = false,
) {
    const { width, height } = format;
    const canvas = document.createElement('canvas');
    canvas.width = thumbnail ? 252 : width;
    canvas.height = thumbnail ? 252 : height;
    const ctx = canvas.getContext('2d', { alpha: false });

    if (!ctx) {
        throw new Error('Imagem indisponível.');
    }

    ctx.scale(canvas.width / width, canvas.height / height);
    ctx.imageSmoothingQuality = 'high';

    if (template.id === 'angola') {
        typePoster(ctx, assets.dark, width, height);
    } else if (template.id === 'documentos') {
        documentIndex(ctx, assets.light, width, height);
    } else {
        const photo = assets.photos.get(template.id);

        if (!photo) {
            throw new Error('Fotografia indisponível.');
        }

        const draw = {
            negocio: business,
            empresa: corporate,
            hoje: mobile,
            oficio: craft,
            gestao: desktop,
            pagamentos: payments,
            stock,
            balcao: register,
            'caixa-agt': inbox,
            cobrancas: receivables,
        }[template.id];
        const white = ['empresa', 'negocio', 'stock', 'balcao'].includes(
            template.id,
        );
        draw(
            ctx,
            photo,
            white ? assets.dark : assets.light,
            width,
            height,
            assets.methods,
        );
    }

    return canvas;
}

export function asFile(
    canvas: HTMLCanvasElement,
    id: Artwork['id'],
): Promise<File> {
    return new Promise((resolve, reject) => {
        canvas.toBlob((blob) => {
            if (!blob) {
                reject(new Error('Imagem indisponível.'));

                return;
            }

            resolve(
                new File(
                    [blob],
                    'facturac-' +
                        id +
                        '-' +
                        canvas.width +
                        'x' +
                        canvas.height +
                        '.png',
                    { type: 'image/png' },
                ),
            );
        }, 'image/png');
    });
}
