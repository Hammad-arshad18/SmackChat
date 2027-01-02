/** Opens PDFs on this device with PDF.js, which comes from the build and is loaded when it is first needed. */

import jbig2Url from 'pdfjs-dist/wasm/jbig2.wasm?url';
import openjpegUrl from 'pdfjs-dist/wasm/openjpeg.wasm?url';
import qcmsUrl from 'pdfjs-dist/wasm/qcms_bg.wasm?url';

/** A problem whose words are meant for the person. */
export class PdfError extends Error {}

export const isPdf = (file) => file.type === 'application/pdf' || /\.pdf$/i.test(file.name);

/** A white canvas with something drawn on it. */
export function drawn(width, height, draw) {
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

// A PDF need not bring the fonts every reader has, such as Helvetica: our own payslips and letters do not.
const fonts = import.meta.glob('/node_modules/pdfjs-dist/standard_fonts/*.{pfb,ttf}', { query: '?url', import: 'default', eager: true, exhaustive: true });
const PDF_FILES = {
    'jbig2.wasm': jbig2Url,
    'openjpeg.wasm': openjpegUrl,
    'qcms_bg.wasm': qcmsUrl,
    ...Object.fromEntries(Object.entries(fonts).map(([path, url]) => [path.split('/').at(-1), url])),
};

/** PDF.js asks for its decoders and fonts by name, and the build gives them other names. */
class PdfFiles {
    async fetch({ filename }) {
        if (!PDF_FILES[filename]) throw new Error(`${filename} is not part of the build`);

        return new Uint8Array(await (await fetch(PDF_FILES[filename])).arrayBuffer());
    }
}

let closing = Promise.resolve();

/** Gives back what an open PDF holds. They share one worker, which opens nothing new until this is done. */
export function closePdf(pdf) {
    closing = Promise.allSettled([closing, pdf?.loadingTask.destroy()]);

    return closing;
}

/** A file or a blob. Call `closePdf` with the result when it is no longer needed. */
export async function openPdf(file) {
    const pdfjs = await import('pdfjs-dist/legacy/build/pdf.min.mjs');
    if (import.meta.env.DEV) {
        // Vite has a port of its own, and a browser starts no worker from there. PDF.js then does without one.
        globalThis.pdfjsWorker ??= await import('pdfjs-dist/legacy/build/pdf.worker.min.mjs');
    } else {
        const { default: PdfWorker } = await import('pdfjs-dist/legacy/build/pdf.worker.min.mjs?worker');
        pdfjs.GlobalWorkerOptions.workerPort ??= new PdfWorker();
    }
    try {
        const data = new Uint8Array(await file.arrayBuffer());
        await closing;

        return await pdfjs.getDocument({ data, BinaryDataFactory: PdfFiles, useWorkerFetch: false, wasmUrl: '/', standardFontDataUrl: '/' }).promise;
    } catch (error) {
        throw new PdfError(error?.name === 'PasswordException' ? 'This PDF is locked with a password. Upload a photo of the document instead.' : 'This PDF could not be opened. Try a photo of the document instead.');
    }
}

/** @param {number} longest the longer side of the picture, in dots */
export async function drawPdfPage(page, longest) {
    const size = page.getViewport({ scale: 1 });
    const viewport = page.getViewport({ scale: longest / Math.max(size.width, size.height) });
    const canvas = drawn(viewport.width, viewport.height, () => {});
    await page.render({ canvas, viewport }).promise;

    return canvas;
}

/** The words of a page over its picture, so that they can be selected, copied and found. Answers with a way to stop. */
export async function layWords(page, viewport, container) {
    const { TextLayer } = await import('pdfjs-dist/legacy/build/pdf.min.mjs');
    const layer = new TextLayer({ textContentSource: page.streamTextContent({ includeMarkedContent: true }), container, viewport });
    layer.render().catch(() => {});

    return () => layer.cancel();
}

/** The first page of a PDF as a canvas. */
export async function firstPage(file, longest) {
    const pdf = await openPdf(file);
    try {
        return await drawPdfPage(await pdf.getPage(1), longest);
    } finally {
        await closePdf(pdf);
    }
}
