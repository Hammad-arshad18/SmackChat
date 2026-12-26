/** What the company's AI assistant is called. The server has it too: `smackchat.assistant.name`. */
export const ASSISTANT = 'Tock';

/** The floating button stays this far from the top and the bottom of the window. */
const MARGIN = 16;
const SIZE = 60;

/** Where the button was left, kept inside a window that may be smaller by now. */
export function clampSpot(spot, height) {
    const bottom = Number.isFinite(spot?.bottom) ? spot.bottom : 116;

    return {
        side: spot?.side === 'left' ? 'left' : 'right',
        bottom: Math.round(Math.max(MARGIN, Math.min(bottom, height - SIZE - MARGIN))),
    };
}
