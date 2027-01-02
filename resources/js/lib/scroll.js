import { nextTick, onBeforeUnmount, ref, watch } from 'vue';

/** Pages load this far before the person gets there. */
const AHEAD = 700;
const AT_END = 80;

/**
 * Whether the newest message is still followed after a scroll. Being near the end is not enough: someone
 * who scrolls up is leaving, and whatever changes its height then would pull them back down.
 */
export function stillFollows({ following, top, before, below }) {
    return below < 2 || (following && top >= before);
}

/**
 * Scrolling through a timeline: loads more near either end, keeps what is being
 * read in place when something is added above it, and stays at the newest message
 * while the person is there, also when a picture or a long message makes it grow.
 *
 * `scroller` is the element that scrolls, with one child that holds everything.
 */
export function useHistoryScroll(scroller, timeline) {
    const atEnd = ref(true);
    // Following the newest message. Not the same as `atEnd` when newer ones are not loaded.
    let pinned = true;
    let last = 0;
    // There were newer ones to load when it was last looked at.
    let more = false;

    function look() {
        const element = scroller.value;
        const history = timeline();
        if (!element || !history?.state.ready) return;

        const below = element.scrollHeight - element.scrollTop - element.clientHeight;
        atEnd.value = below < AT_END;
        pinned = !history.state.hasNewer && stillFollows({ following: pinned, top: element.scrollTop, before: last, below });
        last = element.scrollTop;
        more = history.state.hasNewer;

        if (element.scrollTop < AHEAD && !history.state.olderFailed) history.older();
        if (below < AHEAD && !history.state.newerFailed) history.newer();
    }

    function toEnd({ smooth = false } = {}) {
        const element = scroller.value;
        if (!element) return;
        pinned = !timeline()?.state.hasNewer;
        atEnd.value = true;
        // Gliding past hundreds of messages takes seconds.
        const close = element.scrollHeight - element.scrollTop < element.clientHeight * 4;
        element.scrollTo({ top: element.scrollHeight, behavior: smooth && close ? 'smooth' : 'instant' });
    }

    function toElement(element, options = {}) {
        pinned = false;
        element.scrollIntoView({ block: 'center', behavior: 'instant', ...options });
        look();
    }

    const sizes = new ResizeObserver(() => {
        if (pinned) toEnd();
        look();
    });

    watch(scroller, (element, previous) => {
        if (previous) sizes.disconnect();
        if (!element) return;
        pinned = true;
        last = 0;
        more = false;
        atEnd.value = true;
        sizes.observe(element);
        sizes.observe(element.firstElementChild);
    }, { flush: 'post' });

    // A new message takes along who is near the end. Ones that were only loaded do not.
    watch(() => timeline()?.state.items.at(-1)?.id, () => { if (atEnd.value && !more) pinned = true; });

    // Runs just before the page is drawn again, so the old place can still be measured.
    watch(() => timeline()?.state.items[0]?.id, async (first, previous) => {
        const element = scroller.value;
        if (!element || pinned || !previous || !timeline()?.find(previous)) return;

        const edge = element.getBoundingClientRect().top;
        const anchor = [...element.querySelectorAll('[id^="msg-"]')].find((row) => row.getBoundingClientRect().bottom > edge);
        if (!anchor) return;

        const top = anchor.getBoundingClientRect().top;
        // The browser's own correction would come on top of this one.
        element.style.overflowAnchor = 'none';
        await nextTick();
        element.scrollTop += anchor.getBoundingClientRect().top - top;
        requestAnimationFrame(() => { element.style.overflowAnchor = ''; });
    });

    onBeforeUnmount(() => sizes.disconnect());

    return { atEnd, look, toEnd, toElement };
}
