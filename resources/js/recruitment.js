import { ref } from 'vue';
import api from '@/api';
import { useRefresh } from '@/refresh';

/** Loads a page about recruitment, and again when something changed. `load` says whether it worked. */
export const useRecruitmentRefresh = (load) => useRefresh('smack-recruitment', load);

/** What a candidate's file can be. app/Models/CandidateFile.php has the same list. */
export const CV_ACCEPT = '.pdf,.doc,.docx,.jpg,.jpeg,.png,.webp';

const filesOf = (office, candidate) => `/workspaces/${office.slug}/recruitment/candidates/${candidate}/files`;

/**
 * Adds a file to a candidate. `kind` says whether it is the CV, which interviewers open and the AI reads,
 * or another paper, which only recruiters see. `text` is what was read in a PDF on this device.
 */
export function uploadCandidateFile(office, candidate, file, text = '', kind = 'cv') {
    const body = new FormData();
    body.append('file', file);
    body.append('kind', kind);
    if (text) body.append('text', text);

    return api.post(filesOf(office, candidate), body);
}

/** A candidate's file, as the preview inside the app takes it. */
export const candidateFileItem = (office, candidate, file) => ({
    private: true, path: `${filesOf(office, candidate)}/${file.ref}`, name: file.name, extension: file.extension,
    kind: ['jpg', 'jpeg', 'png', 'webp'].includes(file.extension) ? 'image' : 'file',
});

const options = ref(null);
let of = '';

/** What the forms offer: offices, departments, colleagues, sources and the openings candidates can be added to. Asked for when a form opens. */
export function useRecruitmentOptions(office) {
    async function loadOptions() {
        if (of !== office.slug) options.value = null;
        of = office.slug;
        try {
            options.value = (await api.get(`/workspaces/${office.slug}/recruitment/options`)).data;
        } catch {
            // The form still works with what it had.
        }
    }

    return { options, loadOptions };
}
