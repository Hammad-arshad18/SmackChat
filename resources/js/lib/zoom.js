/** How large a document is shown. A zoom of null fits it to the window; any other is a share of its real size. */

const STEPS = [0.25, 0.5, 0.75, 1, 1.25, 1.5, 2, 3, 4];

/** The next size from the one on the screen, which may be between two steps when it was fitted. */
export function zoomStep(shown, direction) {
    const near = 0.02;

    return direction > 0
        ? STEPS.find((step) => step > shown + near) ?? STEPS.at(-1)
        : STEPS.findLast((step) => step < shown - near) ?? STEPS[0];
}

/** Of pages that stand under each other, the one that has the line a third down the window. `tops` rise. */
export function pageAt(tops, scrolled, height) {
    const line = scrolled + height / 3;
    const next = tops.findIndex((top) => top > line);

    return next < 0 ? tops.length : Math.max(1, next);
}

/** Width and height after a number of quarter turns. */
export const turned = (width, height, rotation) => (rotation % 180 ? [height, width] : [width, height]);
