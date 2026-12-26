/** The words for changes on the attendance machine. BiotimeCommand has the types and states. */
const DOING = { block: 'block them', restore: 'bring them back', create: 'add them', areas: 'change their offices' };
const DONE = { block: 'Blocked in BioTime', restore: 'Brought back', create: 'Added to BioTime', areas: 'Offices changed' };
const FAILED = { block: 'Not blocked', restore: 'Not brought back', create: 'Not added', areas: 'Offices not changed' };

const REASONS = {
    not_found: 'BioTime has no active employee with this ID.',
    no_area: 'BioTime has no area without a machine. Add one there called "Not Authorized", then try again.',
    refused: 'BioTime did not allow it. Its login may need more rights.',
    taken: 'Someone in BioTime already has this ID.',
    not_accepted: 'BioTime did not accept the details.',
    no_offices: 'No office machine is left to put them on.',
    not_changed: 'BioTime accepted the change but did not make it.',
};

export const isOpen = (change) => change?.status === 'waiting' || change?.status === 'sent';

export function changeLabel(change) {
    if (isOpen(change)) return { text: 'Waiting', severity: 'warn' };

    return change.status === 'failed'
        ? { text: FAILED[change.type], severity: 'danger' }
        : { text: DONE[change.type], severity: change.type === 'block' ? 'secondary' : 'success' };
}

export function changeText(change) {
    if (isOpen(change)) return `Waiting for the office computer to ${DOING[change.type]}.`;

    return change.status === 'failed' ? REASONS[change.error] || 'BioTime could not make this change.' : '';
}
