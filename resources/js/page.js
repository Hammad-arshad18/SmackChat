import { onBeforeUnmount, watchEffect } from 'vue';
import { useUiStore } from '@/stores/ui';

let last = 0;

/**
 * What the top bar says about the page that is open, for a page that knows more than its route does:
 * `title` (Grace Holm), the page above it as `parent` and `to` (People), and a `note` beside the title
 * (Thursday 31 December). Return null while it is not known yet: then the route names the page.
 */
export function usePageName(name) {
    const ui = useUiStore();
    const id = (last += 1);

    watchEffect(() => {
        const page = name();
        if (page) ui.setPage({ ...page, id });
        else ui.clearPage(id);
    });
    // The next page is there before this one goes, and may have said its name already.
    onBeforeUnmount(() => ui.clearPage(id));
}

/**
 * Opens a record beside its list, by its ref in the address (`?person=…`), or closes it with nothing.
 * Opening the first one is a step of its own, so that Back closes it again; the next one takes its place.
 */
export function openBeside(router, route, key, ref) {
    const to = { query: { ...route.query, [key]: ref || undefined } };

    return ref && !route.query[key] ? router.push(to) : router.replace(to);
}
