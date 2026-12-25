/**
 * The one way this app asks the server something again and again.
 *
 * Ably brings changes as they happen, so with it these are a slow safety net.
 * Every poll waits for its answer before the next one, spreads itself out so
 * people do not all ask in the same second, and waits longer after each
 * failure: a server in trouble must not be asked faster than a healthy one.
 */
const LONGEST_WAIT = 5 * 60 * 1000;
const FIRST_RETRY = 5000;
// Switching windows back and forth is not a reason to ask again each time.
const WAKE_GAP = 10000;

/** 5 s, 10 s, 20 s ... up to 5 minutes, or what the server asked for. */
export function retryWait(failures, error = null) {
    const asked = Number(error?.response?.headers?.['retry-after']) * 1000;
    const wait = FIRST_RETRY * 2 ** Math.max(0, failures - 1);

    return Math.min(LONGEST_WAIT, Math.max(wait, Number.isFinite(asked) ? asked : 0));
}

/** Up to a fifth longer, never shorter. */
export function spread(wait, random = Math.random) {
    return Math.round(wait * (1 + random() * 0.2));
}

const hiddenNow = () => typeof document !== 'undefined' && document.visibilityState === 'hidden';

/**
 * `run` does one pass and rejects when it fails. `wait` gives the time to the
 * next one from `{ hidden }`; null means not until the tab is looked at again.
 */
export function createPoll(run, wait) {
    let timer = null;
    let active = false;
    let busy = false;
    let failures = 0;
    let lastStart = 0;
    let retryAt = 0;

    function schedule(error = null) {
        clearTimeout(timer);
        timer = null;
        if (!active) return;

        const normal = wait({ hidden: hiddenNow() });
        if (normal === null) return;

        const next = spread(failures ? Math.max(normal, retryWait(failures, error)) : normal);
        retryAt = failures ? Date.now() + next : 0;
        timer = setTimeout(pass, next);
    }

    async function pass() {
        if (!active || busy) return;
        clearTimeout(timer);
        busy = true;
        lastStart = Date.now();
        let problem = null;
        try {
            await run();
            failures = 0;
        } catch (error) {
            failures += 1;
            problem = error;
        } finally {
            busy = false;
        }
        schedule(problem);
    }

    /** The tab is looked at or left, the network is back, or Ably came or went. */
    function wake() {
        if (!active || busy) return;
        if (Date.now() < retryAt) {
            // Waiting out a problem. Being looked at does not cut that short.
            if (!timer) timer = setTimeout(pass, retryAt - Date.now());
            return;
        }
        if (hiddenNow() || Date.now() - lastStart < WAKE_GAP) {
            schedule();
            return;
        }
        pass();
    }

    function listen(change) {
        if (typeof window === 'undefined') return;
        window[change]('online', wake);
        window[change]('smack-live', wake);
        document[change]('visibilitychange', wake);
    }

    return {
        start() {
            if (active) return;
            active = true;
            failures = 0;
            retryAt = 0;
            // Whoever starts a poll has just loaded the same thing.
            lastStart = Date.now();
            listen('addEventListener');
            schedule();
        },
        stop() {
            if (!active) return;
            active = false;
            clearTimeout(timer);
            timer = null;
            listen('removeEventListener');
        },
        /** Works out the wait again, after something it depends on changed. */
        retime() {
            if (active && !busy && !failures) schedule();
        },
    };
}
