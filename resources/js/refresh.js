import { onBeforeUnmount, onMounted } from 'vue';
import { createPoll } from '@/lib/poll';

/**
 * Loads a page, and again when one of `events` on `window` says that something changed. `load` says
 * whether it worked. `wait` is for a page that has to look more often than every two minutes.
 */
export function useRefresh(events, load, wait = ({ hidden }) => (hidden ? null : 120000)) {
    const names = [events].flat();
    // Live tabs hear them; this is for the ones that cannot.
    const poll = createPoll(async () => {
        if (!await load()) throw new Error('The page did not load.');
    }, wait);
    const again = () => load();

    onMounted(() => {
        names.forEach((name) => window.addEventListener(name, again));
        poll.start();
        load();
    });
    onBeforeUnmount(() => {
        names.forEach((name) => window.removeEventListener(name, again));
        poll.stop();
    });
}
