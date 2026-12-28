import { useRefresh } from '@/refresh';

/** Loads a page about assets, and again when something changed. `load` says whether it worked. */
export const useAssetRefresh = (load) => useRefresh('smack-assets', load);
