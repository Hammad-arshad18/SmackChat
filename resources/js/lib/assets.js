/** Words for assets and gate passes. The keys are in app/Models/Asset.php, AssetEvent.php, GatePass.php and GatePassItem.php. */

export const ASSET_STATUS = {
    stock: { label: 'In stock', severity: 'secondary' },
    in_use: { label: 'In use', severity: 'success' },
    out: { label: 'Out', severity: 'info' },
    retired: { label: 'Retired', severity: 'secondary' },
};

export const RETIRED_REASONS = [
    { value: 'sold', label: 'Sold' },
    { value: 'scrapped', label: 'Scrapped' },
    { value: 'lost', label: 'Lost' },
    { value: 'other', label: 'Other' },
];

/** `back` is whether it comes back; null is for the person to say. */
export const PASS_REASONS = [
    { value: 'repair', label: 'Repair', back: true },
    { value: 'transfer', label: 'Office transfer', back: true },
    { value: 'home', label: 'Taken home', back: true },
    { value: 'sold', label: 'Sold', back: false },
    { value: 'scrapped', label: 'Scrapped', back: false },
    { value: 'other', label: 'Other', back: null },
];

const OUTCOMES = {
    back: 'Back',
    fixed: 'Back, fixed',
    not_fixed: 'Back, not fixed',
    sold: 'Not coming back: sold',
    scrapped: 'Not coming back: scrapped',
    lost: 'Not coming back: lost',
};

export const GONE = ['sold', 'scrapped', 'lost'];

const label = (list, value) => list.find((row) => row.value === value)?.label ?? value;

export const passReason = (value) => label(PASS_REASONS, value);
export const retiredReason = (value) => label(RETIRED_REASONS, value);
export const outcomeLabel = (outcome, reason) => (outcome === 'back' && reason === 'transfer' ? 'Arrived' : OUTCOMES[outcome] ?? outcome);

/** The tag beside an asset: what it is out for says more than "out". */
export function assetStatus(asset) {
    if (asset.status === 'out' && asset.out) {
        return { label: { repair: 'Out for repair', transfer: 'On its way', home: 'Taken home' }[asset.out.reason] ?? 'Out', severity: 'info' };
    }
    if (asset.status === 'retired' && asset.retired_reason) return { label: retiredReason(asset.retired_reason), severity: 'secondary' };

    return ASSET_STATUS[asset.status];
}

const daysBetween = (from, to) => Math.round((Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) / 86400000);

/** Where a gate pass stands, with how late it is. */
export function passStatus(pass, today) {
    if (pass.status === 'cancelled') return { label: 'Cancelled', severity: 'secondary' };
    if (pass.status === 'closed') return { label: pass.comes_back ? 'Closed' : 'Not coming back', severity: 'secondary' };
    if (!pass.expected_on) return { label: 'Out', severity: 'info' };
    const days = daysBetween(today, pass.expected_on);

    if (days < 0) return { label: days === -1 ? '1 day late' : `${-days} days late`, severity: 'danger' };
    if (days === 0) return { label: 'Due today', severity: 'warn' };

    return { label: days === 1 ? 'Due tomorrow' : `Due in ${days} days`, severity: 'info' };
}

/** One line of an asset's history. */
export function eventText(event) {
    const to = event.place ? ` to ${event.place}` : '';

    switch (event.type) {
        case 'added': return event.place ? `Added at ${event.place}` : 'Added';
        case 'given': return `Given to ${event.person}`;
        case 'returned': return `Returned by ${event.person}${to}`;
        case 'moved': return event.place ? `Moved to ${event.place}` : 'Taken off its office';
        case 'problem': return 'Problem reported';
        case 'solved': return 'Problem solved';
        case 'went_out': return `Left for ${event.place} (${passReason(event.detail).toLowerCase()})`;
        case 'came_back': return { fixed: 'Back from repair, fixed', not_fixed: 'Back from repair, not fixed' }[event.detail] ?? (event.place ? `Arrived at ${event.place}` : 'Back in the office');
        case 'cancelled': return 'Gate pass cancelled';
        case 'retired': return `Retired: ${retiredReason(event.detail).toLowerCase()}`;
        case 'restored': return 'Put back in stock';
        default: return 'Follow-up';
    }
}

export const EVENT_ICONS = {
    added: 'pi-plus', given: 'pi-user', returned: 'pi-replay', moved: 'pi-building', problem: 'pi-exclamation-triangle', solved: 'pi-check',
    went_out: 'pi-sign-out', came_back: 'pi-sign-in', cancelled: 'pi-times', retired: 'pi-ban', restored: 'pi-undo', note: 'pi-comment',
};

/**
 * The problems of an asset, the latest first, read out of its history: each with the repairs it was sent to, and
 * `solved` once it was. Whatever is open is settled together, because an asset has one open problem at a time and
 * a new report takes the place of the one before.
 */
export function problemsOf(events) {
    const problems = [];
    const open = () => problems.filter((item) => !item.solved);

    // In the order they were written down: the day of a handover can be put in later.
    for (const event of events.toSorted((a, b) => a.id - b.id)) {
        const { type, on, by, note, pass } = event;
        if (type === 'problem') {
            problems.push({ id: event.id, problem: note, on, by, repairs: [], solved: null, ended: false });
        } else if (type === 'solved') {
            open().forEach((item) => { item.solved = { on, by, note, repair: false }; });
        } else if (type === 'went_out' && event.detail === 'repair') {
            open().forEach((item) => { item.repairs.push({ ...pass, place: event.place, on, back: null, fixed: false }); });
        } else if (type === 'cancelled') {
            problems.forEach((item) => { item.repairs = item.repairs.filter((repair) => repair.ref !== pass?.ref); });
        } else if (type === 'came_back') {
            // It can come back with something nobody had reported.
            if (event.detail === 'not_fixed' && !open().length) problems.push({ id: event.id, problem: note || 'Came back from repair and is not fixed.', on, by, repairs: [], solved: null, ended: false });
            open().forEach((item) => {
                const repair = item.repairs.find((row) => row.ref === pass?.ref);
                if (repair) Object.assign(repair, { back: on, fixed: event.detail === 'fixed' });
                if (event.detail === 'fixed') item.solved = { on, by, note, repair: true };
            });
        } else if (type === 'retired' || type === 'restored') {
            open().forEach((item) => { item.ended = type === 'retired'; });
        }
    }

    return problems.reverse();
}

/** How a problem stands. */
export function problemEnd(item) {
    if (item.solved) return { label: 'Solved', severity: 'success' };
    if (item.ended) return { label: 'Not solved', severity: 'secondary' };

    return item.repairs.some((repair) => !repair.back) ? { label: 'In repair', severity: 'info' } : { label: 'Open', severity: 'warn' };
}
