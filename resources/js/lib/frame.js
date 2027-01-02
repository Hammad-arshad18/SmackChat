/**
 * What the top bar calls the page that is open. It reads the route the way the router made it:
 * `path`, `params` and `meta`. A conversation is named by its channel, which the caller looks up.
 */
const FIRST = [
    ['/attendance', 'Attendance'],
    ['/leave', 'Leave'],
    ['/approvals', 'Approvals'],
];

const BY_META = [
    ['payroll', 'Payroll'],
    ['supplies', 'Supplies'],
    ['feed', 'Feed'],
    ['hr', 'HR'],
    ['recruitment', 'Recruitment'],
];

const BY_END = [
    ['/hours', 'Schedule'],
    ['/guide', 'New in V2'],
    ['/members', 'People'],
    ['/members/access', 'Access'],
    ['/billing', 'Plans'],
    ['/settings', 'Settings'],
];

export function pageName(route, { channel = null, assistant = 'Assistant' } = {}) {
    const { path = '', params = {}, meta = {} } = route;

    if (params.channel) {
        return {
            title: channel?.label || 'Conversation',
            kind: channel?.type === 'dm' ? 'Direct message' : 'Channel',
        };
    }

    return { title: named(path, params, meta, assistant), kind: '' };
}

function named(path, params, meta, assistant) {
    const first = FIRST.find(([end]) => path.endsWith(end));
    if (first) return first[1];

    if (meta.payroll) return 'Payroll';
    if (params.pass) return 'Gate pass';
    if (params.asset) return 'Asset';
    if (path.endsWith('/assets')) return 'Assets';

    const flagged = BY_META.find(([flag]) => meta[flag]);
    if (flagged) return flagged[1];

    const ended = BY_END.find(([end]) => path.endsWith(end));
    if (ended) return ended[1];

    if (params.person) return 'Employee';
    if (meta.assistant) return assistant;

    return 'Today';
}

/**
 * Whether going from one route to another opens another page, so that the new one fades in.
 * A change of the query alone (a tab, an open thread, a message that is pointed at) is the same page.
 */
export function isAnotherPage(to, from) {
    return Boolean(from?.path) && to.path !== from.path;
}
