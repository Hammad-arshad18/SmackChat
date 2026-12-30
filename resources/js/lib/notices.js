/** The bell. The words of a notice come from the server; what it is about is `type`, from app/Support/PushPayloads.php. */

const KINDS = {
    leave: { label: 'Leave', icon: 'pi pi-calendar-minus' },
    payroll: { label: 'Payroll', icon: 'pi pi-wallet' },
    asset: { label: 'Assets', icon: 'pi pi-box' },
    supplies: { label: 'Supplies', icon: 'pi pi-shopping-bag' },
    hr: { label: 'HR', icon: 'pi pi-briefcase' },
    recruitment: { label: 'Recruitment', icon: 'pi pi-user-plus' },
    document: { label: 'Documents', icon: 'pi pi-id-card' },
    feed: { label: 'Feed', icon: 'pi pi-images' },
};
export const noticeKind = (type) => KINDS[type] ?? { label: 'SmackChat', icon: 'pi pi-bell' };

/** How many the bell keeps, like the server. */
const SHOWN = 30;

/** Puts one that came live on top. It replaces what was new about the same thing. */
export function withNotice(list, notice) {
    if (list.some((row) => row.id === notice.id)) return list;

    return [notice, ...list.map((row) => (row.tag === notice.tag ? { ...row, read: true } : row))].sort((a, b) => b.id - a.id).slice(0, SHOWN);
}

/** What to say out loud of a list that was loaded again: unread, newer than what this tab knew. */
export const freshIn = (list, latest) => list.filter((row) => row.id > latest && !row.read);

/** Opening the page a notice points at is reading it. */
export const readBy = (list, path) => list.filter((row) => !row.read && row.url.split('?')[0] === path).map((row) => row.id);
