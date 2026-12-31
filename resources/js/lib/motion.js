/**
 * How things move in V2. One place, so that a card on Today and a row in Payroll arrive alike.
 * The CSS has the same figures as --motion-* and --curve-* (resources/css/v2/tokens.css).
 */
export const CURVE = {
    out: [0.22, 1, 0.36, 1],
    inOut: [0.65, 0, 0.35, 1],
};

/** Seconds, as Motion counts. */
export const TIME = {
    fast: 0.16,
    base: 0.3,
    slow: 0.6,
};

/** For what follows a finger or a pointer: quick, and it does not swing past. */
export const SPRING = { type: 'spring', stiffness: 420, damping: 36, mass: 0.9 };

const AXES = {
    below: ['y', 1],
    above: ['y', -1],
    left: ['x', -1],
    right: ['x', 1],
};

/**
 * Something that arrives on the screen: from where, how far, and after how long.
 * `from: 'place'` only fades, for what must not shift the things beside it.
 */
export function enter({ from = 'below', distance = 12, delay = 0, duration = TIME.base } = {}) {
    const [axis, sign] = AXES[from] || [];
    const initial = { opacity: 0 };
    const animate = { opacity: 1 };

    if (axis) {
        initial[axis] = sign * distance;
        animate[axis] = 0;
    }

    return {
        initial,
        animate,
        transition: { duration, delay, ease: CURVE.out },
    };
}

/** The delay of the nth of a list, so that long lists do not keep anyone waiting. */
export function staggerDelay(index, { step = 0.05, start = 0, most = 0.4 } = {}) {
    return start + Math.min(Math.max(index, 0) * step, most);
}

/**
 * What Motion is told (MotionConfig `reduced-motion`): the app's own switch stops movement for
 * everyone who turned it on, otherwise the device decides.
 */
export function motionMode(reduceMotion) {
    return reduceMotion ? 'always' : 'user';
}
