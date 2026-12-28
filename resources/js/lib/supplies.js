/** Words for supplies requests. The keys are in app/Models/SupplyRequest.php. */

const STATUS = {
    pending: { label: 'Waiting for approval', severity: 'warn' },
    approved: { label: 'Approved', severity: 'info' },
    rejected: { label: 'Declined', severity: 'danger' },
    cancelled: { label: 'Cancelled', severity: 'secondary' },
    issued: { label: 'Issued', severity: 'info' },
    received: { label: 'Received', severity: 'success' },
};

export const supplyStatus = (status) => STATUS[status] ?? { label: status, severity: 'secondary' };

export const URGENCIES = [
    { value: 'low', label: 'Low' },
    { value: 'medium', label: 'Medium' },
    { value: 'high', label: 'High' },
];
export const urgencyLabel = (value) => URGENCIES.find((row) => row.value === value)?.label ?? '';

/** The first items of a request in one line: "Coffee × 5, Sugar and 3 more". */
export function itemsLine(items, most = 3) {
    const names = items.slice(0, most).map((item) => (item.quantity ? `${item.name} × ${item.quantity}` : item.name));

    return names.join(', ') + (items.length > most ? ` and ${items.length - most} more` : '');
}

/** When something was signed, by the clock of the company, as on the printed form. */
export const stampTime = (iso, timeZone) => new Intl.DateTimeFormat('en-GB', { timeZone, day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(new Date(iso)).replace(' at ', ', ');

export const blankItem = () => ({ name: '', quantity: null, urgency: null, remarks: '' });

/** Puts a usual item on the first empty line, or on a new one. */
export function withItem(rows, name) {
    const empty = rows.findIndex((row) => !row.name.trim());

    return empty === -1 ? [...rows, { ...blankItem(), name }] : rows.map((row, index) => (index === empty ? { ...row, name } : row));
}

/** The lines that say something, as the server takes them. A line with only a number is kept, so that it is not lost unnoticed. */
export const filledItems = (rows) => rows
    .map((row) => ({ name: row.name.trim(), quantity: row.quantity || null, urgency: row.urgency || null, remarks: row.remarks.trim() || null }))
    .filter((row) => row.name || row.quantity || row.urgency || row.remarks);

/** A list typed one on each line, without blanks and without the same one twice. */
export function linesOf(text) {
    const seen = new Set();

    return text.split('\n').map((line) => line.trim()).filter((line) => {
        const key = line.toLowerCase();
        if (!line || seen.has(key)) return false;
        seen.add(key);

        return true;
    });
}
