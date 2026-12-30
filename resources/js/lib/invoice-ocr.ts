import language from '@tesseract.js-data/por/4.0.0_best_int/por.traineddata.gz?url&no-inline';
import { createWorker, OEM, PSM } from 'tesseract.js';
import workerPath from 'tesseract.js/dist/worker.min.js?url&no-inline';
import corePath from 'tesseract.js-core/tesseract-core-lstm.wasm.js?url&no-inline';

/** All three assets are versioned by Vite. Never use Tesseract's CDN defaults. */
export async function localRecognizer(
    signal: AbortSignal,
    progress: (fraction: number) => void,
) {
    signal.throwIfAborted();
    const worker = await createWorker('por', OEM.LSTM_ONLY, {
        langPath: new URL('.', new URL(language, window.location.href)).href,
        workerPath,
        corePath,
        workerBlobURL: false,
        cacheMethod: 'none',
        logger(message) {
            if (message.status === 'recognizing text' && !signal.aborted) {
                progress(message.progress);
            }
        },
        errorHandler: () => undefined,
    });

    try {
        signal.throwIfAborted();
        await worker.setParameters({
            tessedit_pageseg_mode: PSM.SINGLE_BLOCK,
            preserve_interword_spaces: '1',
            user_defined_dpi: '240',
        });

        return worker;
    } catch (error) {
        await worker.terminate();

        throw error;
    }
}
