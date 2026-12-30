import type { Worker as Recognizer } from 'tesseract.js';
import {
    extractLines,
    identityCheck,
    maxCaptureLines,
} from '@/lib/invoice-lines';
import type { InvoiceIdentity, ReviewLine } from '@/lib/invoice-lines';

export class InvoiceReadError extends Error {
    override name = 'InvoiceReadError';
}

export interface InvoiceReading {
    lines: ReviewLine[];
    identity: ReturnType<typeof identityCheck>;
    originals: Blob[];
    source: 'pdf' | 'photo';
    ocr: boolean;
    uncertain: boolean;
}

interface Fragment {
    x: number;
    y: number;
    height: number;
    width: number;
    text: string;
}

function printedRows(fragments: Fragment[]): string {
    const rows: Fragment[][] = [];

    for (const fragment of fragments.sort((a, b) => b.y - a.y)) {
        const last = rows.at(-1);

        if (
            last &&
            last[0].y - fragment.y <=
                Math.max(1.5, Math.min(last[0].height, fragment.height) * 0.4)
        ) {
            last.push(fragment);
        } else {
            rows.push([fragment]);
        }
    }

    return rows
        .map((row) => {
            let end = -Infinity;

            return row
                .sort((a, b) => a.x - b.x)
                .map((part) => {
                    const gap = part.x - end;
                    end = part.x + part.width;

                    return (
                        (gap > part.height * 0.7
                            ? '\t'
                            : gap > part.height * 0.1
                              ? ' '
                              : '') + part.text
                    );
                })
                .join('');
        })
        .join('\n');
}

function picture(width: number, height: number, longest = 2600) {
    if (
        !Number.isFinite(width + height) ||
        Math.min(width, height) <= 0 ||
        Math.max(width, height) / Math.min(width, height) > 15
    ) {
        throw new InvoiceReadError(
            'O formato da página não é suportado. Fotografe a zona dos artigos.',
        );
    }

    const scale = Math.min(
        longest / Math.max(width, height),
        Math.sqrt(4_800_000 / (width * height)),
        4,
    );
    const canvas = document.createElement('canvas');
    canvas.width = Math.ceil(width * scale);
    canvas.height = Math.ceil(height * scale);
    const context = canvas.getContext('2d', { alpha: false });

    if (!context) {
        throw new Error();
    }

    context.fillStyle = 'white';
    context.fillRect(0, 0, canvas.width, canvas.height);

    return { canvas, context, scale };
}

async function preview(canvas: HTMLCanvasElement): Promise<Blob> {
    const reduced = picture(
        canvas.width,
        canvas.height,
        Math.min(1700, Math.max(canvas.width, canvas.height)),
    );
    reduced.context.drawImage(
        canvas,
        0,
        0,
        reduced.canvas.width,
        reduced.canvas.height,
    );

    try {
        return await new Promise<Blob>((resolve, reject) =>
            reduced.canvas.toBlob(
                (blob) => (blob ? resolve(blob) : reject(new Error())),
                'image/jpeg',
                0.88,
            ),
        );
    } finally {
        reduced.canvas.width = reduced.canvas.height = 0;
    }
}

async function photograph(
    file: File,
    signal: AbortSignal,
): Promise<HTMLCanvasElement> {
    const photo = new Image();
    const url = URL.createObjectURL(file);

    try {
        photo.src = url;
        await photo.decode();
        signal.throwIfAborted();

        if (photo.naturalWidth * photo.naturalHeight > 50_000_000) {
            throw new InvoiceReadError(
                'A fotografia é demasiado grande. Recorte a zona dos artigos e tente novamente.',
            );
        }

        const { canvas, context } = picture(
            photo.naturalWidth,
            photo.naturalHeight,
        );
        context.drawImage(photo, 0, 0, canvas.width, canvas.height);

        return canvas;
    } finally {
        photo.removeAttribute('src');
        URL.revokeObjectURL(url);
    }
}

/** No file names, text or images leave the tab. Render pixels only, never interactive PDF content. */
export async function readInvoice(
    file: File,
    target: InvoiceIdentity,
    expectedNet: number,
    signal: AbortSignal,
    report: (label: string) => void,
): Promise<InvoiceReading> {
    if (!file.size || file.size > 15 * 1024 * 1024) {
        throw new InvoiceReadError('Escolha um ficheiro não vazio, até 15 MB.');
    }

    const bytes = new Uint8Array(await file.slice(0, 16).arrayBuffer());
    const signature = String.fromCharCode(...bytes);
    const pdf = signature.startsWith('%PDF-');

    if (
        !pdf &&
        !/^\xff\xd8\xff|^\x89PNG\r\n\x1a\n|^RIFF....WEBP|^....ftyp(?:heic|heix|mif1|avif)/s.test(
            signature,
        )
    ) {
        throw new InvoiceReadError(
            'Escolha um PDF ou uma fotografia em JPEG, PNG ou WebP.',
        );
    }

    const pages: string[] = [];
    const originals: Blob[] = [];
    let uncertain = false;
    let recognizer: Recognizer | undefined;
    let pageLabel = '';
    function cancel() {
        void recognizer?.terminate();
        recognizer = undefined;
    }
    signal.addEventListener('abort', cancel, { once: true });
    async function readPage(canvas: HTMLCanvasElement, text: string) {
        signal.throwIfAborted();
        originals.push(await preview(canvas));

        if (!extractLines(text).length) {
            report('A preparar a leitura da imagem…');
            const { localRecognizer } = await import('@/lib/invoice-ocr');
            signal.throwIfAborted();
            recognizer ??= await localRecognizer(signal, (fraction) =>
                report(
                    'A ler ' +
                        pageLabel +
                        ' · ' +
                        Math.round(fraction * 100) +
                        '%',
                ),
            );
            signal.throwIfAborted();
            const result = await recognizer.recognize(canvas, {
                rotateAuto: true,
            });

            if (result.data.confidence < 80) {
                uncertain = true;
            }

            pages.push(result.data.text || text);
        } else {
            pages.push(text);
        }

        if (pages.at(-1)!.length > 120_000) {
            throw new InvoiceReadError(
                'Há demasiado texto na página. Fotografe apenas a tabela.',
            );
        }
    }

    try {
        if (pdf) {
            const [pdfjs, worker] = await Promise.all([
                import('pdfjs-dist/legacy/build/pdf.mjs'),
                import('pdfjs-dist/legacy/build/pdf.worker.min.mjs?url&no-inline'),
            ]);
            signal.throwIfAborted();
            pdfjs.GlobalWorkerOptions.workerSrc = worker.default;
            const loading = pdfjs.getDocument({
                data: await file.arrayBuffer(),
                enableXfa: false,
                useWasm: false,
                useWorkerFetch: false,
                maxImageSize: 25_000_000,
                canvasMaxAreaInBytes: 20_000_000,
                verbosity: pdfjs.VerbosityLevel.ERRORS,
            });
            const stop = () => {
                void loading.destroy();
            };
            signal.addEventListener('abort', stop, { once: true });

            try {
                const doc = await loading.promise;

                if (doc.numPages > 8) {
                    throw new InvoiceReadError(
                        'O PDF tem mais de 8 páginas. Seleccione apenas as páginas da factura.',
                    );
                }

                for (let i = 1; i <= doc.numPages; i++) {
                    signal.throwIfAborted();
                    pageLabel = 'a página ' + i + ' de ' + doc.numPages;
                    report('A ler ' + pageLabel + '…');
                    const page = await doc.getPage(i);
                    const viewport = page.getViewport({ scale: 1 });
                    const { canvas, scale } = picture(
                        viewport.width,
                        viewport.height,
                    );

                    try {
                        const content = await page.getTextContent();

                        if (content.items.length > 20000) {
                            throw new InvoiceReadError(
                                'A página é demasiado complexa. Fotografe a tabela de artigos.',
                            );
                        }

                        const text = printedRows(
                            content.items.flatMap((item) => {
                                if (!('str' in item) || !item.str.trim()) {
                                    return [];
                                }

                                return [
                                    {
                                        x: item.transform[4],
                                        y: item.transform[5],
                                        width: item.width,
                                        height: item.height,
                                        text: item.str,
                                    },
                                ];
                            }),
                        );
                        await page.render({
                            canvas,
                            viewport: page.getViewport({ scale }),
                            annotationMode: pdfjs.AnnotationMode.DISABLE,
                        }).promise;
                        await readPage(canvas, text);
                    } finally {
                        canvas.width = canvas.height = 0;
                        page.cleanup();
                    }
                }
            } catch (error) {
                if (
                    error instanceof Error &&
                    error.name === 'PasswordException'
                ) {
                    throw new InvoiceReadError(
                        'O PDF está protegido. Escolha uma cópia desbloqueada ou fotografe a factura.',
                    );
                }

                throw error;
            } finally {
                signal.removeEventListener('abort', stop);

                if (!signal.aborted) {
                    await loading.destroy();
                }
            }
        } else {
            pageLabel = 'a fotografia';
            const canvas = await photograph(file, signal);

            try {
                await readPage(canvas, '');
            } finally {
                canvas.width = canvas.height = 0;
            }
        }

        signal.throwIfAborted();
        const text = pages.join('\n');
        const lines = extractLines(text, expectedNet);

        if (lines.length > maxCaptureLines) {
            throw new InvoiceReadError(
                'A leitura encontrou mais de 100 artigos. Não foram guardadas linhas.',
            );
        }

        return {
            source: pdf ? 'pdf' : 'photo',
            lines,
            identity: identityCheck(text, target),
            originals,
            ocr: !!recognizer,
            uncertain,
        };
    } finally {
        signal.removeEventListener('abort', cancel);
        cancel();
    }
}
