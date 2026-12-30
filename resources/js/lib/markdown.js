/**
 * The Markdown an AI model writes, as a tree of plain objects. AssistantText.vue draws it with real
 * elements: nothing a model wrote is ever used as HTML, a link only opens the web, an email or a page
 * of this app, and a picture is shown as its words. Loading one would tell its server what the model put in the address.
 */
const FENCE = /^\s*```\s*([\w+-]*)\s*$/;
const HEADING = /^\s{0,3}(#{1,6})\s+(.+?)\s*#*$/;
const ITEM = /^(\s*)([-*+•]|\d{1,4}[.)])\s+(.*)$/;
const RULE = /^\s{0,3}([-*_])(\s*\1){2,}\s*$/;
const QUOTE = /^\s{0,3}>\s?(.*)$/;
const DIVIDER = /^\s*\|?\s*:?-+:?\s*(\|\s*:?-+:?\s*)*\|?\s*$/;

const INLINE = [
    { type: 'code', find: /(`+)(.+?)\1/, text: (match) => match[2].trim() || match[2] },
    { type: 'image', find: /!\[([^\]]*)\]\([^)]*\)/ },
    { type: 'link', find: /\[([^\]]+)\]\(((?:[^\s()]|\([^\s()]*\))+)(?:\s+"[^"]*")?\)/ },
    { type: 'link', find: /https?:\/\/[^\s<>()]+[^\s<>().,;:!?'"]/, bare: true },
    { type: 'strong', find: /\*\*(?=\S)(.+?)(?<=\S)\*\*/ },
    { type: 'strong', find: /(?<!\w)__(?=\S)(.+?)(?<=\S)__(?!\w)/ },
    { type: 'del', find: /~~(?=\S)(.+?)(?<=\S)~~/ },
    { type: 'em', find: /\*(?=[^\s*])(.+?)(?<=[^\s*])\*(?!\*)/ },
    { type: 'em', find: /(?<!\w)_(?=[^\s_])(.+?)(?<=[^\s_])_(?!\w)/ },
];

export const safeHref = (href) => (/^(https?:\/\/|mailto:)/i.test(href || '') ? href : null);

/**
 * A page of a workspace in this app, such as /w/northwind/payroll?tab=mine. Nothing else that starts with a
 * slash, and no query but a tab: others do things, and `?call=` joins a call.
 */
export const appPath = (href) => (/^\/w\/[a-z0-9][a-z0-9-]*(\/(?!\.+(\/|\?|$))[A-Za-z0-9._~-]+)*(\?tab=[a-z-]+)?$/.test(href || '') ? href : null);

export function parseInline(source) {
    const nodes = [];
    let rest = source;

    while (rest) {
        // The one that starts first wins; of two that start together, the one listed first.
        let best = null;
        for (const rule of INLINE) {
            const match = rule.find.exec(rest);
            if (match && (!best || match.index < best.match.index)) best = { rule, match };
        }
        if (!best) {
            nodes.push({ type: 'text', text: rest });
            break;
        }

        const { rule, match } = best;
        if (match.index) nodes.push({ type: 'text', text: rest.slice(0, match.index) });
        rest = rest.slice(match.index + match[0].length);

        if (rule.type === 'code') {
            nodes.push({ type: 'code', text: rule.text(match) });
        } else if (rule.type === 'image') {
            if (match[1]) nodes.push({ type: 'text', text: match[1] });
        } else if (rule.type === 'link') {
            const href = safeHref(rule.bare ? match[0] : match[2]);
            const path = rule.bare ? null : appPath(match[2]);
            const children = rule.bare ? [{ type: 'text', text: match[0] }] : parseInline(match[1]);
            if (href) nodes.push({ type: 'link', href, children });
            else if (path) nodes.push({ type: 'page', path, children });
            else nodes.push(...children);
        } else {
            nodes.push({ type: rule.type, children: parseInline(match[1]) });
        }
    }

    return nodes;
}

const cells = (line) => line.trim().replace(/^\|/, '').replace(/\|$/, '').split(/(?<!\\)\|/).map((cell) => parseInline(cell.trim().replace(/\\\|/g, '|')));

export function parseMarkdown(source) {
    const lines = String(source || '').replace(/\r\n?/g, '\n').split('\n');
    const blocks = [];
    let index = 0;

    const startsBlock = (line, next) => !line.trim() || FENCE.test(line) || HEADING.test(line) || ITEM.test(line) || RULE.test(line) || QUOTE.test(line)
        || (line.includes('|') && next !== undefined && next.includes('-') && DIVIDER.test(next) && next.includes('|'));

    while (index < lines.length) {
        const line = lines[index];
        let match;

        if (!line.trim()) {
            index += 1;
        } else if ((match = FENCE.exec(line))) {
            const code = [];
            index += 1;
            while (index < lines.length && !/^\s*```\s*$/.test(lines[index])) code.push(lines[index++]);
            // Without an end it is still being written.
            index += 1;
            blocks.push({ type: 'code', language: match[1], text: code.join('\n') });
        } else if (RULE.test(line)) {
            blocks.push({ type: 'rule' });
            index += 1;
        } else if ((match = HEADING.exec(line))) {
            blocks.push({ type: 'heading', level: match[1].length, children: parseInline(match[2]) });
            index += 1;
        } else if (line.includes('|') && lines[index + 1]?.includes('|') && DIVIDER.test(lines[index + 1])) {
            const head = cells(line);
            const rows = [];
            index += 2;
            while (index < lines.length && lines[index].includes('|') && lines[index].trim()) {
                const row = cells(lines[index++]);
                rows.push(head.map((_, column) => row[column] || []));
            }
            blocks.push({ type: 'table', head, rows });
        } else if (QUOTE.test(line)) {
            const quoted = [];
            while (index < lines.length && (match = QUOTE.exec(lines[index]))) {
                quoted.push(match[1]);
                index += 1;
            }
            blocks.push({ type: 'quote', children: parseMarkdown(quoted.join('\n')) });
        } else if (ITEM.test(line)) {
            index = readList(lines, index, blocks);
        } else {
            const text = [line.trim()];
            index += 1;
            while (index < lines.length && !startsBlock(lines[index], lines[index + 1])) text.push(lines[index++].trim());
            blocks.push({ type: 'paragraph', lines: text.map(parseInline) });
        }
    }

    return blocks;
}

function readList(lines, start, blocks) {
    const [, indent, mark] = ITEM.exec(lines[start]);
    const ordered = /\d/.test(mark);
    const list = { type: 'list', ordered, start: ordered ? parseInt(mark, 10) : 1, items: [] };
    let index = start;

    while (index < lines.length) {
        const match = ITEM.exec(lines[index]);

        if (match && match[1].length <= indent.length + 1) {
            if (/\d/.test(match[2]) !== ordered || match[1].length < indent.length) break;
            list.items.push({ children: parseInline(match[3]), blocks: [] });
            index += 1;
        } else if (match) {
            index = readList(lines, index, list.items.at(-1).blocks);
        } else if (!lines[index].trim() && ITEM.test(lines[index + 1] || '')) {
            // A blank line between two items does not end the list.
            index += 1;
        } else if (lines[index].trim() && /^\s{2,}/.test(lines[index])) {
            list.items.at(-1).blocks.push({ type: 'paragraph', lines: [parseInline(lines[index].trim())] });
            index += 1;
        } else {
            break;
        }
    }

    blocks.push(list);

    return index;
}
