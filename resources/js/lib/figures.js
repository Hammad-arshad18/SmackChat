/** How full something is, from 0 to 1. Nothing to measure against is empty, not a division by zero. */
export function shareOf(part, whole) {
    if (!(whole > 0) || !(part > 0)) return 0;

    return Math.min(part / whole, 1);
}
