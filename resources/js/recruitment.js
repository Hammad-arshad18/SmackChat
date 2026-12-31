import { ref } from 'vue';
import api from '@/api';
import { downloadFile } from '@/download';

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

/** Where an interview stands: over is not done, because the panel still has to say what they thought. */
export function interviewState(interview) {
    if (interview.status === 'cancelled') return { label: 'Cancelled', severity: 'secondary' };
    if (interview.status === 'done') return { label: 'Done', severity: 'success' };

    return new Date(interview.starts_at) <= new Date() ? { label: 'Waiting for feedback', severity: 'warn' } : { label: 'Planned', severity: 'info' };
}

/** An interview as a file for the calendar of whoever takes part. */
export const downloadInterview = (office, interview) => downloadFile(`/workspaces/${office.slug}/recruitment/interviews/${interview.ref}/ics`, 'interview.ics');
