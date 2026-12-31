/**
 * How things move: shortly, and only to show what changed. One place, so that everything moves alike.
 * The CSS has the same figures as --motion-* and --curve-* (resources/css/tokens.css).
 */
export const CURVE = {
    out: [0.2, 0.8, 0.2, 1],
    inOut: [0.65, 0, 0.35, 1],
};

/** Seconds, as Motion counts. */
export const TIME = {
    fast: 0.12,
    base: 0.22,
    slow: 0.3,
};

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
export function enter({ from = 'below', distance = 8, delay = 0, duration = TIME.base } = {}) {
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

/**
 * What Motion is told (MotionConfig `reduced-motion`): the app's own switch stops movement for
 * everyone who turned it on, otherwise the device decides.
 */
export function motionMode(reduceMotion) {
    return reduceMotion ? 'always' : 'user';
}
