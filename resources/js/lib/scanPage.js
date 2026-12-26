/**
 * How one page is looked at: as a whole for the printed words, and once more up close for the
 * machine-readable rows. It is given the reader and the canvas, so it runs outside a browser too.
 */

import { cleanRow, foundAnything, readFacts } from './identity.js';

/** Long side in pixels. Smaller loses the fine print, larger only takes longer. */
export const PAGE_SIZE = 2200;

/* Tesseract's page modes: find the layout, or one block of rows. */
const WHOLE_PAGE = '3';
const ONE_BLOCK = '6';
const MACHINE_LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789<';

/** Rows leaning more than this many degrees are read badly, less than this makes no difference. */
const LEANING = 0.4;

const linesOf = (page) => (page.blocks || []).flatMap((block) => block.paragraphs).flatMap((paragraph) => paragraph.lines);
const isMachineRow = (line) => /<|«/.test(line.text) && cleanRow(line.text).length >= 18;

/** How far the page leans, from its longest lines. */
function leanOf(page, width) {
    const angles = linesOf(page)
        .map(({ baseline }) => baseline)
        .filter((line) => line && line.x1 - line.x0 > width * 0.12)
        .map((line) => (Math.atan2(line.y1 - line.y0, line.x1 - line.x0) * 180) / Math.PI)
        .sort((a, b) => a - b);
    const lean = angles[Math.floor(angles.length / 2)] || 0;

    return Math.abs(lean) < 15 ? lean : 0;
}

/** The machine-readable rows once more, larger and with only the letters that can be in them. */
async function machineRows(canvas, page, recognize, drawn) {
    const rows = linesOf(page).filter(isMachineRow);
    const box = rows.length
        ? rows.map((row) => row.bbox).reduce((a, b) => ({ x0: Math.min(a.x0, b.x0), y0: Math.min(a.y0, b.y0), x1: Math.max(a.x1, b.x1), y1: Math.max(a.y1, b.y1) }))
        // They are always at the bottom of the page.
        : { x0: 0, y0: canvas.height * 0.6, x1: canvas.width, y1: canvas.height };
    const height = rows.length ? Math.max(...rows.map((row) => row.bbox.y1 - row.bbox.y0)) : 0;
    const side = canvas.width * 0.03;
    // The first row of a card has no `<` in it, so there may be one more above, with its space.
    const [x, y] = [Math.max(0, box.x0 - side), Math.max(0, box.y0 - height * 2.6)];
    const [width, tall] = [Math.min(canvas.width, box.x1 + side) - x, Math.min(canvas.height, box.y1 + height) - y];
    const scale = Math.min(2, PAGE_SIZE / width);
    const part = drawn(width * scale, tall * scale, (context) => context.drawImage(canvas, x, y, width, tall, 0, 0, width * scale, tall * scale));

    return (await recognize(part, ONE_BLOCK, MACHINE_LETTERS)).text;
}

function turned(canvas, angle, drawn) {
    if (!angle) return canvas;
    const sideways = Math.abs(angle) === 90 || angle === 270;

    return drawn(sideways ? canvas.height : canvas.width, sideways ? canvas.width : canvas.height, (context) => {
        context.translate(context.canvas.width / 2, context.canvas.height / 2);
        context.rotate((angle * Math.PI) / 180);
        context.drawImage(canvas, -canvas.width / 2, -canvas.height / 2);
    });
}

/**
 * All the text of a page. `recognize(canvas, mode, letters)` answers with Tesseract's page and
 * `drawn(width, height, draw)` with a new canvas. A photo is often taken sideways, so a page
 * that says nothing is turned and read again.
 */
export async function readPage(canvas, recognize, drawn) {
    let first = '';
    for (const angle of [0, 90, 270, 180]) {
        let upright = turned(canvas, angle, drawn);
        let page = await recognize(upright, WHOLE_PAGE);
        const lean = leanOf(page, upright.width);
        if (Math.abs(lean) > LEANING) {
            upright = turned(upright, -lean, drawn);
            page = await recognize(upright, WHOLE_PAGE);
        }
        // The right way up, rows that were missed get a second look. A page that was turned shows them at once.
        const rows = !angle || linesOf(page).some(isMachineRow) ? await machineRows(upright, page, recognize, drawn) : '';
        const text = `${page.text}\n\n${rows}`;
        if (foundAnything(readFacts(text))) return text;
        first ||= text;
    }

    return first;
}
