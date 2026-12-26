/**
 * Reads a passport, ID card or visa on this device. The file never leaves the browser: the
 * reader (Tesseract) and its data come from this server, and PDF.js opens the PDFs. What the
 * text means is worked out in `identity.js`.
 */

import coreUrl from 'tesseract.js-core/tesseract-core-simd-lstm.wasm.js?url';
import workerUrl from 'tesseract.js/dist/worker.min.js?url';
import languageUrl from '@tesseract.js-data/eng/4.0.0_best_int/eng.traineddata.gz?url';
import jbig2Url from 'pdfjs-dist/wasm/jbig2.wasm?url';
import openjpegUrl from 'pdfjs-dist/wasm/openjpeg.wasm?url';
import qcmsUrl from 'pdfjs-dist/wasm/qcms_bg.wasm?url';
import { foundAnything, readFacts } from '@/lib/identity';
import { PAGE_SIZE, readPage } from '@/lib/scanPage';

export const SCAN_TYPES = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];

/** An ID has two sides and a visa a page or two. The rest of a long PDF is terms and conditions. */
const MAX_PAGES = 4;
/** A reader that has said nothing for this long has run out of memory. */
const PATIENCE = 60000;
/** The first time it is some 7 MB to download. */
const START_PATIENCE = 120000;

/** A problem whose words are meant for the person. */
class ScanError extends Error {}

export const scanProblem = (error) => (error instanceof ScanError ? error.message : 'This file could not be read here. Type the details in, or try a clearer photo.');

/** One reader for a batch of files. `close` stops it, also in the middle of a page. */
export function createReader() {
    let worker = null;
    let closed = false;
    let stop;
    // Tesseract never answers what it was doing when it was stopped, so everything waits for this too.
    const stopped = new Promise((_, reject) => { stop = () => reject(new ScanError('Reading was stopped.')); });
    stopped.catch(() => {});

    async function start() {
        const { default: tesseract } = await import('tesseract.js/dist/tesseract.esm.min.js');

        // It reports a failed start here and leaves its own promise open.
        return new Promise((resolve, reject) => {
            tesseract.createWorker('eng', 1, {
                workerPath: workerUrl,
                corePath: coreUrl,
                // It adds `/eng.traineddata.gz`, but the build gave the file another name. Behind a `?` that does no harm.
                langPath: `${languageUrl}?`,
                // From this server and not from a blob, and nothing of its own in the browser's storage.
                workerBlobURL: false,
                cacheMethod: 'none',
                errorHandler: reject,
            }).then(resolve, reject);
        });
    }

    /** A closed reader does not start again: nobody would stop that worker. */
    async function recognize(...page) {
        return closed ? stopped : Promise.race([look(...page), stopped]);
    }

    async function look(canvas, mode, letters = '') {
        worker ??= inTime(start(), START_PATIENCE, 'The document reader could not start. Check your connection and try again.');
        const reader = await worker;
        await reader.setParameters({ tessedit_pageseg_mode: mode, tessedit_char_whitelist: letters });
        const { data } = await inTime(reader.recognize(canvas, {}, { text: true, blocks: true }), PATIENCE, 'Reading took too long on this device. Try a smaller photo, or type the details in.');

        return data;
    }

    /** The text of a file. `readFacts` tells what it means. */
    async function read(file) {
        if (!isPdf(file)) return readPage(await pictureOf(file), recognize, drawn);

        const pdf = await openPdf(file);
        try {
            const pages = await Promise.all(Array.from({ length: Math.min(pdf.numPages, MAX_PAGES) }, (_, index) => pdf.getPage(index + 1)));
            // An e-visa carries its own text, which is exact. A scan in a PDF is only pictures.
            const text = (await Promise.all(pages.map(textOf))).join('\n');
            const facts = readFacts(text);
            if (foundAnything(facts) && facts.expires_on) return text;

            const seen = [text];
            for (const page of pages) seen.push(await readPage(await drawPage(page), recognize, drawn));

            return seen.join('\n');
        } finally {
            // PDF.js opens nothing new in its worker until this is done.
            await pdf.loadingTask.destroy();
        }
    }

    return {
        read,
        close() {
            closed = true;
            stop();
            worker?.then((reader) => reader.terminate(), () => {});
            worker = null;
        },
    };
}

function inTime(work, patience, words) {
    let timer;
    const late = new Promise((_, reject) => { timer = setTimeout(() => reject(new ScanError(words)), patience); });

    return Promise.race([work, late]).finally(() => clearTimeout(timer));
}

const isPdf = (file) => file.type === 'application/pdf' || /\.pdf$/i.test(file.name);

function drawn(width, height, draw) {
    const canvas = document.createElement('canvas');
    canvas.width = Math.round(width);
    canvas.height = Math.round(height);
    const context = canvas.getContext('2d');
    context.fillStyle = '#fff';
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.imageSmoothingQuality = 'high';
    draw(context);

    return canvas;
}

async function pictureOf(file) {
    let picture;
    try {
        picture = await createImageBitmap(file, { imageOrientation: 'from-image' });
    } catch {
        throw new ScanError('This picture could not be opened. Use a JPG, PNG, WebP or PDF.');
    }
    // A small picture is made larger too: the reader wants letters some thirty pixels high.
    const scale = Math.min(3, PAGE_SIZE / Math.max(picture.width, picture.height));
    const canvas = drawn(picture.width * scale, picture.height * scale, (context) => context.drawImage(picture, 0, 0, picture.width * scale, picture.height * scale));
    picture.close();

    return canvas;
}

/* ------------------------------------------------------------------ */
/* PDF                                                                 */
/* ------------------------------------------------------------------ */

const PDF_FILES = { 'jbig2.wasm': jbig2Url, 'openjpeg.wasm': openjpegUrl, 'qcms_bg.wasm': qcmsUrl };

/** PDF.js asks for its decoders by name, and the build gives them other names. */
class PdfFiles {
    async fetch({ filename }) {
        if (!PDF_FILES[filename]) throw new Error(`${filename} is not part of the build`);

        return new Uint8Array(await (await fetch(PDF_FILES[filename])).arrayBuffer());
    }
}

async function openPdf(file) {
    const [pdfjs, { default: PdfWorker }] = await Promise.all([import('pdfjs-dist/legacy/build/pdf.min.mjs'), import('pdfjs-dist/legacy/build/pdf.worker.min.mjs?worker')]);
    pdfjs.GlobalWorkerOptions.workerPort ??= new PdfWorker();
    try {
        return await pdfjs.getDocument({ data: new Uint8Array(await file.arrayBuffer()), BinaryDataFactory: PdfFiles, useWorkerFetch: false, wasmUrl: '/' }).promise;
    } catch (error) {
        throw new ScanError(error?.name === 'PasswordException' ? 'This PDF is locked with a password. Upload a photo of the document instead.' : 'This PDF could not be opened. Try a photo of the document instead.');
    }
}

/** The text of a page, line by line: PDF.js gives pieces with a place on the page. */
async function textOf(page) {
    const { items } = await page.getTextContent();
    const rows = [];
    items.filter((item) => item.str?.trim()).forEach((item) => {
        const [x, y] = [item.transform[4], item.transform[5]];
        const row = rows.find((candidate) => Math.abs(candidate.y - y) < Math.max(3, item.height / 2));
        if (row) row.pieces.push({ x, text: item.str });
        else rows.push({ y, pieces: [{ x, text: item.str }] });
    });

    return rows
        .sort((a, b) => b.y - a.y)
        .map((row) => row.pieces.sort((a, b) => a.x - b.x).map((piece) => piece.text).join('  '))
        .join('\n');
}

async function drawPage(page) {
    const size = page.getViewport({ scale: 1 });
    const viewport = page.getViewport({ scale: PAGE_SIZE / Math.max(size.width, size.height) });
    const canvas = drawn(viewport.width, viewport.height, () => {});
    await page.render({ canvas, viewport }).promise;

    return canvas;
}
