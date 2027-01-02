/**
 * How far something follows a finger that pulls it: all of it at first, less and less after that,
 * and never past `most`. So it feels held by a band, and a far pull is not a far move.
 */
export function pullOf(distance, most) {
    if (!(most > 0)) return 0;
    const far = Math.abs(distance);

    return Math.sign(distance) * most * (1 - 1 / ((far * 0.75) / most + 1));
}

/** Whether a drag is meant sideways. A finger that scrolls a list is never quite straight. */
export function isSideways(x, y, least = 10) {
    return Math.abs(x) > least && Math.abs(x) > Math.abs(y) * 1.6;
}
