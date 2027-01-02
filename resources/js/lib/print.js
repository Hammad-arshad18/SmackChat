/** Prints a file that is open in the viewer, and nothing of the page around it. */

/** The browser may still need the frame while its print dialog is open, and does not say when it is done. */
const KEEP = 60000;

function frame() {
    const element = document.createElement('iframe');
    element.setAttribute('aria-hidden', 'true');
    element.tabIndex = -1;
    Object.assign(element.style, { position: 'fixed', right: '0', bottom: '0', width: '1px', height: '1px', border: '0', opacity: '0' });

    return element;
}

/** Only the browser's own reader prints a PDF as it is. Some phones have none. */
export const canPrint = (kind) => ['image', 'text'].includes(kind) || (kind === 'pdf' && navigator.pdfViewerEnabled !== false);

async function fill(element, { kind, src, text }) {
    if (kind === 'pdf') {
        const loaded = new Promise((done) => { element.onload = done; });
        element.src = src;
        document.body.append(element);

        return loaded;
    }

    document.body.append(element);
    const page = element.contentDocument;
    const shown = page.createElement(kind === 'image' ? 'img' : 'pre');
    page.body.append(shown);

    if (kind === 'image') {
        Object.assign(shown.style, { maxWidth: '100%', maxHeight: '100vh' });
        shown.src = src;

        return shown.decode();
    }

    shown.style.whiteSpace = 'pre-wrap';
    shown.textContent = text;
}

export async function printFile({ kind, src, text = '' }) {
    const element = frame();
    const focused = document.activeElement;

    try {
        await fill(element, { kind, src, text });
        element.contentWindow.focus();
        element.contentWindow.print();
    } catch (error) {
        element.remove();
        throw error;
    } finally {
        // Or the keys would go to the frame, and Escape would not close the viewer.
        window.focus();
        focused?.focus();
    }
    setTimeout(() => element.remove(), KEEP);
}
