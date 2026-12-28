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

const PDF_FILES = { 'jbig2.wasm': jbig2Url, 'openjpeg.wasm': openjpegUrl, 'qcms_bg.wasm': qcmsUrl };

/** PDF.js asks for its decoders by name, and the build gives them other names. */
class PdfFiles {
    async fetch({ filename }) {
        if (!PDF_FILES[filename]) throw new Error(`${filename} is not part of the build`);

        return new Uint8Array(await (await fetch(PDF_FILES[filename])).arrayBuffer());
    }
}

/** A file or a blob. Call `loadingTask.destroy()` on the result when it is no longer needed. */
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
        return await pdfjs.getDocument({ data: new Uint8Array(await file.arrayBuffer()), BinaryDataFactory: PdfFiles, useWorkerFetch: false, wasmUrl: '/' }).promise;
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

/** The first page of a PDF as a canvas. */
export async function firstPage(file, longest) {
    const pdf = await openPdf(file);
    try {
        return await drawPdfPage(await pdf.getPage(1), longest);
    } finally {
        await pdf.loadingTask.destroy();
    }
}
