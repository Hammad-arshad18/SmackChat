/**
 * The order of the menu in the sidebar, which each person can change. An order is a list of page keys
 * with MORE in it: pages before it are always shown, pages after it are folded.
 */
export const MORE = 'more';

/** As it comes: what most people open every day, then the rest. */
export const usualOrder = (links) => [...links.filter((link) => link.front), { key: MORE }, ...links.filter((link) => !link.front)].map((link) => link.key);

/** The person's own order for the pages they have now. One that came since is put where it usually is. */
export function orderOf(links, saved) {
    if (!saved?.length) return usualOrder(links);

    const order = saved.filter((key) => key === MORE || links.some((link) => link.key === key));
    if (!order.includes(MORE)) order.push(MORE);
    links.filter((link) => !order.includes(link.key)).forEach((link) => {
        if (link.front) order.splice(order.indexOf(MORE), 0, link.key);
        else order.push(link.key);
    });

    return order;
}

/** What to save. Pages that are not here now, in this company or since they were turned off, stay behind the page they followed. */
export function toSave(order, saved) {
    const next = [...order];
    (saved || []).forEach((key, index) => {
        if (!next.includes(key)) next.splice(index ? next.indexOf(saved[index - 1]) + 1 : 0, 0, key);
    });

    return next;
}

/** The menu in two parts. */
export function parts(links, saved) {
    const order = orderOf(links, saved);
    const pick = (keys) => keys.map((key) => links.find((link) => link.key === key));

    return { front: pick(order.slice(0, order.indexOf(MORE))), folded: pick(order.slice(order.indexOf(MORE) + 1)) };
}

/** One entry moved to another place, never past the ends. */
export function moved(list, from, to) {
    const next = [...list];
    const [item] = next.splice(from, 1);
    next.splice(Math.max(0, Math.min(to, next.length)), 0, item);

    return next;
}
