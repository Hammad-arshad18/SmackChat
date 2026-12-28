import api, { errorText } from '@/api';

/** Asks the server for a file and hands it to the browser under this name. Rejects with words for a toast. */
export async function downloadFile(path, name, params = {}) {
    try {
        const { data } = await api.get(path, { params, responseType: 'blob' });
        const url = URL.createObjectURL(data);
        const link = document.createElement('a');
        link.href = url;
        link.download = name;
        link.click();
        URL.revokeObjectURL(url);
    } catch (error) {
        // The answer was asked for as a file, so the reason comes as one too.
        const reason = await error?.response?.data?.text?.().then(JSON.parse).catch(() => null);
        throw new Error(reason?.message || errorText(error));
    }
}
