/**
 * The words of a CV, read on this device, for the form and for screening. A PDF carries its own text;
 * a Word file is read by the server when it arrives, and a picture has none.
 */

import { isPdf, openPdf } from '@/lib/pdf';

/** A CV is a page or three. What comes after is certificates. */
const MAX_PAGES = 8;
const MOST = 60000;

/** '' when the file has no text that can be read here. Never throws: a CV that cannot be read is still a CV. */
export async function readCv(file) {
    if (!isPdf(file)) return '';
    let pdf = null;
    try {
        pdf = await openPdf(file);
        const pages = [];
        for (let number = 1; number <= Math.min(pdf.numPages, MAX_PAGES); number++) pages.push(await linesOf(await pdf.getPage(number)));

        return pages.join('\n\n').slice(0, MOST).trim();
    } catch {
        return '';
    } finally {
        await pdf?.loadingTask.destroy();
    }
}

/** PDF.js gives pieces with a place on the page. Pieces at one height are a line. */
async function linesOf(page) {
    const { items } = await page.getTextContent();
    const rows = [];
    items.filter((item) => item.str?.trim()).forEach((item) => {
        const [x, y] = [item.transform[4], item.transform[5]];
        const row = rows.find((candidate) => Math.abs(candidate.y - y) < Math.max(3, item.height / 2));
        if (row) row.pieces.push({ x, text: item.str });
        else rows.push({ y, pieces: [{ x, text: item.str }] });
    });

    return rows.sort((a, b) => b.y - a.y).map((row) => row.pieces.sort((a, b) => a.x - b.x).map((piece) => piece.text).join(' ').replace(/\s+/g, ' ').trim()).join('\n');
}
