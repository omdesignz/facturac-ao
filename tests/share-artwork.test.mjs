import assert from 'node:assert/strict';
import { existsSync } from 'node:fs';
import { test } from 'node:test';
import {
    asFile,
    featured,
    features,
    formats,
    loadArtwork,
    paintArtwork,
} from '../resources/js/lib/share-artwork.ts';

const designs = [...featured, ...features];
const paymentDesign = featured.find((item) => item.id === 'pagamentos');

function browser(t) {
    const images = [];
    const requested = [];
    const lettering = [];
    const context = {
        letterSpacing: '',
        measureText: (text) => ({ width: text.length * 52 }),
        getTransform: () => ({ a: 1 }),
        createLinearGradient: () => ({ addColorStop() {} }),
        drawImage(image, ...args) {
            assert.ok(args.every(Number.isFinite));
            const [x, y, width, height] = args.slice(-4);
            assert.ok(width > 0 && height > 0);
            images.push({ image, x, y, width, height });
        },
        fillText(text, x, y) {
            assert.ok(text && Number.isFinite(x) && Number.isFinite(y));
            lettering.push({ text, font: this.font });
        },
        scale() {},
        save() {},
        restore() {},
        fillRect() {},
        beginPath() {},
        fill() {},
        clip() {},
        roundRect() {},
        moveTo() {},
        bezierCurveTo() {},
        stroke() {},
    };
    globalThis.document = {
        createElement(tag) {
            assert.equal(tag, 'canvas');

            return { getContext: () => context };
        },
        fonts: { load: async () => [] },
    };
    globalThis.Image = class {
        naturalWidth = 1200;
        naturalHeight = 800;
        async decode() {
            requested.push(this.src);

            if (this.src === '/missing') {
                throw new Error('Missing asset');
            }

            assert.match(this.src, /^\/(brand|images)\//);
            assert.ok(
                existsSync(new URL('../public' + this.src, import.meta.url)),
                this.src,
            );
        }
    };
    t.after(() => {
        delete globalThis.document;
        delete globalThis.Image;
    });

    return { images, requested, lettering };
}

test('the studio draws all four print sizes and thumbnails from the twelve public designs', async (t) => {
    const { images, lettering } = browser(t);
    assert.equal(new Set(designs.map((item) => item.id)).size, 12);
    assert.deepEqual(
        formats.map(({ width, height }) => [width, height]),
        [
            [1080, 1080],
            [1080, 1350],
            [1080, 1920],
            [1200, 630],
        ],
    );
    const assets = await loadArtwork(designs, [
        { url: '/brand/payments/express.svg' },
    ]);

    for (const design of designs) {
        lettering.length = 0;
        assert.ok(design.alt && design.caption);
        const thumb = paintArtwork(design, formats[0], assets, true);
        assert.deepEqual([thumb.width, thumb.height], [252, 252]);

        for (const format of formats) {
            images.length = 0;
            const { width, height } = paintArtwork(design, format, assets);
            assert.deepEqual([width, height], [format.width, format.height]);
            assert.ok(
                images.some(
                    ({ image }) =>
                        image === assets.light || image === assets.dark,
                ),
            );
            assert.equal(
                images.some(({ image }) => image === assets.methods[0]),
                design === paymentDesign,
            );
        }

        if (design === paymentDesign) {
            assert.deepEqual(lettering, []);
            assert.doesNotMatch(design.alt + design.caption, /wipay/i);
        } else {
            assert.ok(lettering.length > 0);

            for (const { font } of lettering) {
                assert.match(font, /^(400|500) [\d.]+px Inter, sans-serif$/);
            }
        }
    }
});

test('each published payment mark fits once in the design, in staff order and at its native aspect ratio', async (t) => {
    const { images } = browser(t);
    const assets = await loadArtwork([paymentDesign], []);

    for (let count = 1; count <= 8; count++) {
        assets.methods.push({ naturalWidth: count * 100, naturalHeight: 140 });

        for (const format of formats) {
            images.length = 0;
            paintArtwork(paymentDesign, format, assets);
            const logos = images.filter(({ image }) =>
                assets.methods.includes(image),
            );
            assert.deepEqual(
                logos.map((item) => item.image),
                assets.methods,
            );

            for (const [i, { x, y, width, height, image }] of logos.entries()) {
                assert.ok(
                    x >= 0 &&
                        y >= 0 &&
                        x + width <= format.width &&
                        y + height <= format.height,
                );
                assert.ok(
                    Math.abs(
                        width / height -
                            image.naturalWidth / image.naturalHeight,
                    ) < 1e-6,
                );

                for (const other of logos.slice(0, i)) {
                    assert.ok(
                        other.x + other.width <= x ||
                            other.y + other.height <= y ||
                            x + width <= other.x ||
                            y + height <= other.y,
                    );
                }
            }
        }
    }
});

test('a missing picture or unavailable payment method does not break the other designs', async (t) => {
    const { requested } = browser(t);
    const failed = [{ url: '/missing' }];
    const working = await loadArtwork(features, failed);
    assert.ok(!requested.includes('/missing'));
    assert.doesNotThrow(() => paintArtwork(features[0], formats[0], working));
    const collection = [
        { ...featured[0], asset: '/missing' },
        ...featured.slice(1),
    ];
    const degraded = await loadArtwork(collection, failed);
    assert.throws(
        () => paintArtwork(featured[0], formats[0], degraded),
        /Fotografia/,
    );
    assert.throws(
        () => paintArtwork(paymentDesign, formats[0], degraded),
        /pagamento/,
    );
    assert.doesNotThrow(() => paintArtwork(featured[1], formats[0], degraded));
});

test('native shares receive the exact preview PNG and a failed encoding produces no file', async () => {
    const blob = new Blob(['preview'], { type: 'image/png' });
    const canvas = {
        width: 1080,
        height: 1350,
        toBlob(callback, type) {
            assert.equal(type, blob.type);
            callback(blob);
        },
    };
    const file = await asFile(canvas, 'stock');
    assert.equal(file.name, 'facturac-stock-1080x1350.png');
    assert.equal(file.type, blob.type);
    assert.equal(await file.text(), await blob.text());
    await assert.rejects(
        asFile({ ...canvas, toBlob: (callback) => callback(null) }, 'stock'),
        /indisponível/,
    );
});
