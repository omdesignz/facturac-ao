import { preview } from '@/routes/company/logo';

export type ProofKind = 'factura' | 'recibo';

/** Rasterise the same one-page, unnumbered sheet used for print. The new
 * logo is a separate local image and is never part of this GET. */
export async function renderPrintProof(
    kind: ProofKind,
    signal: AbortSignal,
): Promise<Blob> {
    return renderSamplePage(
        await requestSample(preview.url(kind), signal),
        signal,
    );
}

export async function requestSample(
    url: string,
    signal: AbortSignal,
): Promise<Blob> {
    const response = await fetch(url, {
        headers: { Accept: 'application/pdf' },
        credentials: 'same-origin',
        cache: 'no-store',
        redirect: 'error',
        signal,
    });

    if (
        !response.ok ||
        response.headers.get('Content-Type')?.split(';')[0] !==
            'application/pdf'
    ) {
        throw new Error('Amostra indisponível.');
    }

    return response.blob();
}

export async function renderSamplePage(
    file: Blob,
    signal: AbortSignal,
): Promise<Blob> {
    const [pdfjs, worker, data] = await Promise.all([
        import('pdfjs-dist/legacy/build/pdf.mjs'),
        import('pdfjs-dist/legacy/build/pdf.worker.min.mjs?url&no-inline'),
        file.arrayBuffer(),
    ]);
    signal.throwIfAborted();
    pdfjs.GlobalWorkerOptions.workerSrc = worker.default;
    const loading = pdfjs.getDocument({
        data,
        enableXfa: false,
        useWasm: false,
        useWorkerFetch: false,
        verbosity: pdfjs.VerbosityLevel.ERRORS,
    });
    const cancel = () => {
        void loading.destroy();
    };
    signal.addEventListener('abort', cancel, { once: true });
    const canvas = document.createElement('canvas');

    try {
        const pdf = await loading.promise;
        const page = await pdf.getPage(1);
        signal.throwIfAborted();
        const viewport = page.getViewport({ scale: 2.5 });
        canvas.width = Math.round(viewport.width);
        canvas.height = Math.round(viewport.height);
        await page.render({
            canvas,
            viewport,
            annotationMode: pdfjs.AnnotationMode.DISABLE,
        }).promise;
        signal.throwIfAborted();

        return await new Promise<Blob>((resolve, reject) => {
            canvas.toBlob(
                (blob) =>
                    blob
                        ? resolve(blob)
                        : reject(
                              new Error(
                                  'Não foi possível apresentar a página.',
                              ),
                          ),
                'image/png',
            );
        });
    } finally {
        signal.removeEventListener('abort', cancel);

        if (!signal.aborted) {
            await loading.destroy();
        }

        canvas.width = canvas.height = 0;
    }
}
