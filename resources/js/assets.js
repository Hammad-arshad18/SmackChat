import { onBeforeUnmount, onMounted } from 'vue';
import { createPoll } from '@/lib/poll';

/** Loads a page about assets, and again when something changed. `load` says whether it worked. */
export function useAssetRefresh(load) {
    // Live tabs hear `assets.changed`; this is for the ones that cannot.
    const poll = createPoll(async () => {
        if (!await load()) throw new Error('Assets did not load.');
    }, ({ hidden }) => (hidden ? null : 120000));
    const again = () => load();

    onMounted(() => {
        window.addEventListener('smack-assets', again);
        poll.start();
        load();
    });
    onBeforeUnmount(() => {
        window.removeEventListener('smack-assets', again);
        poll.stop();
    });
}
