/**
 * Turns the text of a passport, ID card or visa into the details an employee record keeps.
 *
 * Two sources, best first:
 * 1. The machine-readable lines (ICAO 9303): the rows with `<<<` that passports, visas and most
 *    ID cards of every country carry. Their numbers and dates have check digits, so a misread
 *    one is noticed.
 * 2. The printed labels ("Date of expiry", "File No"), for papers without those lines.
 *
 * Every value says whether it is `sure`. The rest is shown to the person to check.
 */

export const IDENTITY_KINDS = ['passport', 'national_id', 'visa'];

export const NUMBER_FIELD = { passport: 'passport_number', national_id: 'national_id', visa: 'visa_number' };
const EXPIRY_FIELD = { passport: 'passport_expires_on', national_id: 'national_id_expires_on', visa: 'visa_expires_on' };

/* ISO 3166 alpha-3 to alpha-2, and the few codes that only travel documents use. */
const COUNTRIES = Object.fromEntries((
    'ABW:AW AFG:AF AGO:AO AIA:AI ALA:AX ALB:AL AND:AD ARE:AE ARG:AR ARM:AM ASM:AS ATG:AG AUS:AU AUT:AT AZE:AZ BDI:BI BEL:BE BEN:BJ BES:BQ BFA:BF '
    + 'BGD:BD BGR:BG BHR:BH BHS:BS BIH:BA BLM:BL BLR:BY BLZ:BZ BMU:BM BOL:BO BRA:BR BRB:BB BRN:BN BTN:BT BWA:BW CAF:CF CAN:CA CHE:CH CHL:CL CHN:CN '
    + 'CIV:CI CMR:CM COD:CD COG:CG COK:CK COL:CO COM:KM CPV:CV CRI:CR CUB:CU CUW:CW CYM:KY CYP:CY CZE:CZ DEU:DE DJI:DJ DMA:DM DNK:DK DOM:DO DZA:DZ '
    + 'ECU:EC EGY:EG ERI:ER ESP:ES EST:EE ETH:ET FIN:FI FJI:FJ FLK:FK FRA:FR FRO:FO FSM:FM GAB:GA GBR:GB GEO:GE GGY:GG GHA:GH GIB:GI GIN:GN GLP:GP '
    + 'GMB:GM GNB:GW GNQ:GQ GRC:GR GRD:GD GRL:GL GTM:GT GUF:GF GUM:GU GUY:GY HKG:HK HND:HN HRV:HR HTI:HT HUN:HU IDN:ID IMN:IM IND:IN IRL:IE IRN:IR '
    + 'IRQ:IQ ISL:IS ISR:IL ITA:IT JAM:JM JEY:JE JOR:JO JPN:JP KAZ:KZ KEN:KE KGZ:KG KHM:KH KIR:KI KNA:KN KOR:KR KWT:KW LAO:LA LBN:LB LBR:LR LBY:LY '
    + 'LCA:LC LIE:LI LKA:LK LSO:LS LTU:LT LUX:LU LVA:LV MAC:MO MAF:MF MAR:MA MCO:MC MDA:MD MDG:MG MDV:MV MEX:MX MHL:MH MKD:MK MLI:ML MLT:MT MMR:MM '
    + 'MNE:ME MNG:MN MNP:MP MOZ:MZ MRT:MR MSR:MS MTQ:MQ MUS:MU MWI:MW MYS:MY MYT:YT NAM:NA NCL:NC NER:NE NGA:NG NIC:NI NIU:NU NLD:NL NOR:NO NPL:NP '
    + 'NRU:NR NZL:NZ OMN:OM PAK:PK PAN:PA PER:PE PHL:PH PLW:PW PNG:PG POL:PL PRI:PR PRK:KP PRT:PT PRY:PY PSE:PS PYF:PF QAT:QA REU:RE ROU:RO RUS:RU '
    + 'RWA:RW SAU:SA SDN:SD SEN:SN SGP:SG SHN:SH SLB:SB SLE:SL SLV:SV SMR:SM SOM:SO SPM:PM SRB:RS SSD:SS STP:ST SUR:SR SVK:SK SVN:SI SWE:SE SWZ:SZ '
    + 'SXM:SX SYC:SC SYR:SY TCA:TC TCD:TD TGO:TG THA:TH TJK:TJ TKL:TK TKM:TM TLS:TL TON:TO TTO:TT TUN:TN TUR:TR TUV:TV TWN:TW TZA:TZ UGA:UG UKR:UA '
    + 'URY:UY USA:US UZB:UZ VAT:VA VCT:VC VEN:VE VGB:VG VIR:VI VNM:VN VUT:VU WLF:WF WSM:WS YEM:YE ZAF:ZA ZMB:ZM ZWE:ZW '
    + 'D:DE RKS:XK XKX:XK GBD:GB GBN:GB GBO:GB GBP:GB GBS:GB'
).split(' ').map((pair) => pair.split(':')));

/** The English name of a country code on a travel document, or '' when it is not a country. */
export function countryName(code) {
    const region = COUNTRIES[code];

    return region ? new Intl.DisplayNames(['en'], { type: 'region' }).of(region) : '';
}

/* ------------------------------------------------------------------ */
/* Machine-readable lines                                              */
/* ------------------------------------------------------------------ */

/* What a reader mixes up, put right where only a digit or only a letter can stand. */
const AS_DIGIT = { O: '0', Q: '0', D: '0', U: '0', I: '1', L: '1', Z: '2', S: '5', G: '6', T: '7', B: '8' };
const AS_LETTER = { 0: 'O', 1: 'I', 2: 'Z', 5: 'S', 6: 'G', 8: 'B' };

const today = () => new Date().toISOString().slice(0, 10);
const digits = (text) => text.replace(/[A-Z]/g, (char) => AS_DIGIT[char] ?? char);
const letters = (text) => text.replace(/\d/g, (char) => AS_LETTER[char] ?? char);

/** The ICAO check digit: weights 7, 3, 1; letters count from A = 10 and `<` is 0. */
export function checkDigit(text) {
    const value = (char) => (char === '<' ? 0 : parseInt(char, 36));

    return String([...text].reduce((sum, char, index) => sum + value(char) * [7, 3, 1][index % 3], 0) % 10);
}

const passes = (text, digit) => checkDigit(text) === digits(digit);

/** One row as a reader gives it, without the spaces and with every look-alike of `<` put back. */
export function cleanRow(line) {
    return line.toUpperCase().replace(/[«‹≪〈]/g, '<').replace(/[^A-Z0-9<]/g, '');
}

/**
 * The rows are found by the part no other text has: birth, sex and expiry, each date with its
 * check digit. Counting from the start of the row does not work, because a reader loses, doubles
 * or invents letters, most of all in the long runs of `<`.
 */
const DIGIT = '[0-9OQDUILZSGTB]';
const CHECK_DIGIT = new RegExp(`^(?:${DIGIT}|<)$`);
const DATES = `(${DIGIT}{6})(${DIGIT})([MFX<])(${DIGIT}{6}|<{6})(${DIGIT}|<)`;
/** Passports, visas and older ID cards: number, nationality and dates in the last of two rows. */
const TWO_ROWS = new RegExp(`^(.{8,}?)([A-Z0-9<]{3})${DATES}(.*)$`);
/** The same with the start of the row lost: the dates are still worth having. */
const ONLY_DATES = new RegExp(`^(.*?)()${DATES}(.*)$`);
/** ID cards: the dates start the second of three rows, and the number is in the first. */
const THREE_ROWS = new RegExp(`^.{0,2}?${DATES}([A-Z0-9<]{3})(.*)$`);

/**
 * The first row of a card: what it is, the country, the number. The first letters are easily lost,
 * so the country is what it is found by.
 */
function cardStart(row) {
    for (const at of [2, 1, 3, 0]) {
        const issuer = letters(row.slice(at, at + 3)).replace(/<+$/, '');
        const [base, digit, optional] = [row.slice(at + 3, at + 12), row.slice(at + 12, at + 13), row.slice(at + 13)];
        if (countryName(issuer) && isNumber(base) && CHECK_DIGIT.test(digit)) {
            return { code: letters(row.slice(Math.max(0, at - 2), at)), issuer, base, digit, optional, number: documentNumber(base, digit, optional) };
        }
    }

    return null;
}

/** Other parts of a row turn up where a number should be. A number has a few digits, and `<` only behind it. */
const isNumber = (text) => text.length === 9 && /^[A-Z0-9]+<*$/.test(text) && text.replace(/\D/g, '').length >= 3;

/**
 * A letter is sometimes read twice, once as itself and once as its look-alike: `0O` or `Z2`. The
 * row as it is, without one half of each such pair in turn, and without the half of all of them.
 */
function spellings(row) {
    const pairs = [...row.slice(0, -1)].flatMap((char, index) => {
        const next = row[index + 1];

        return AS_DIGIT[char] === next || AS_DIGIT[next] === char ? [index] : [];
    });
    const without = (places) => [...row].filter((_, index) => !places.includes(index)).join('');
    const half = (digit) => pairs.map((index) => (/\d/.test(row[index]) === digit ? index : index + 1));

    return [...new Set([row, ...pairs.flatMap((index) => [without([index]), without([index + 1])]), without(half(true)), without(half(false))])];
}

function dayFrom(text, birth, now) {
    const read = digits(text);
    if (!/^\d{6}$/.test(read)) return null;
    const [year, month, day] = [read.slice(0, 2), read.slice(2, 4), read.slice(4, 6)].map(Number);
    const full = validDay(2000 + year, month, day);

    // Nobody is born in the future. Everything that expires does so in this century.
    return birth && full && full > now ? validDay(1900 + year, month, day) : full;
}

function validDay(year, month, day) {
    const date = new Date(Date.UTC(year, month - 1, day));

    return date.getUTCMonth() === month - 1 && date.getUTCDate() === day ? date.toISOString().slice(0, 10) : null;
}

/** A number of more than nine characters goes on in the optional part, with its check digit behind it. */
function documentNumber(base, digit, optional = '') {
    const rest = optional.split('<')[0];
    if (digit === '<' && rest.length > 1) {
        const long = base + rest.slice(0, -1);

        return { value: long, sure: passes(long, rest.slice(-1)) };
    }

    const plain = (text) => text.replace(/<+$/, '');
    if (base.length === 9 && passes(base, digit)) return { value: plain(base), sure: true };

    // A number mostly starts with a letter and goes on in digits, so those look-alikes are tried first.
    // It stays a guess: a check digit is right by chance one time in ten.
    const swap = (index, char) => (char ? [base.slice(0, index) + char + base.slice(index + 1)] : []);
    const guess = [
        ...swap(0, AS_LETTER[base[0]]),
        ...[...base].flatMap((char, index) => swap(index, AS_DIGIT[char])),
        ...swap(1, AS_LETTER[base[1]]),
    ].find((other) => passes(other, digit));

    return { value: plain(guess || base), sure: false };
}

/* Where the number people know as their own is not the number of the card. */
const PERSONAL_NUMBERS = [
    // Emirates ID: 784, the year of birth, seven digits, and a Luhn digit. It is found by itself, also when the row before it is lost.
    (row, birth) => {
        const found = birth && row.match(new RegExp(`784${birth.slice(0, 4)}\\d{8}`))?.[0];

        return found ? { value: dashed(found), sure: luhn(found) } : null;
    },
    // Spain prints the DNI behind the number of the card.
    (row, birth, card) => {
        const found = card?.issuer === 'ESP' && card.optional.match(/^\d{8}[A-Z]/)?.[0];

        return found ? { value: found, sure: card.number.sure } : null;
    },
];

const dashed = (number) => number.replace(/^(\d{3})(\d{4})(\d{7})(\d)$/, '$1-$2-$3-$4');

function luhn(number) {
    const sum = [...number].reverse().reduce((total, char, index) => {
        const value = +char * (index % 2 ? 2 : 1);

        return total + (value > 9 ? value - 9 : value);
    }, 0);

    return sum % 10 === 0;
}

/**
 * The name row: family name, `<<`, given names. It has no check digit, so it is sure only when the
 * same words are printed on the page. `printed` also tells a real K from one read out of a `<`.
 */
function nameFrom(row, printed) {
    const text = letters(row)
        // What is left of the row after the name: `<` read as K, L or C.
        .replace(/<[<KLC]{3,}.{0,2}$/, '')
        .replace(/^<+/, '');
    const parts = (/^[^<]+<</.test(text) ? text : text.replace(/<[KLCS]</, '<<')).split('<<');
    const words = (part = '') => part.split('<').filter(Boolean).map((word) => (
        /^[KLCS]/.test(word) && !printed.has(word) && printed.has(word.slice(1)) ? word.slice(1) : word
    ));
    const all = [...words(parts[1]), ...words(parts[0])];

    return { value: titleCase(all.join(' ')), sure: all.length > 0 && all.every((word) => printed.has(word)) };
}

/** The printed words and numbers, without the machine-readable rows. */
function wordsOf(text) {
    return new Set(text.split(/\r?\n/).filter((line) => !/<|«/.test(line)).flatMap((line) => line.toUpperCase().match(/[\p{L}\d]+/gu) || []));
}

function titleCase(text) {
    return text.toLowerCase().replace(/(^|[\s'’-])(\p{L})/gu, (_, before, letter) => before + letter.toUpperCase());
}

function kindOf(code) {
    if (code[0] === 'P') return 'passport';

    // A residence permit on a card (AR, IR, CR) is a permit, not an ID of that country.
    return code[0] === 'V' || code[1] === 'R' ? 'visa' : 'national_id';
}

const isNameRow = (row) => /^[^\d]{2,}<+[^\d]{2,}/.test(row.slice(0, 20)) && /</.test(row);

/** Two rows: the name above, everything else in this one. */
function fromTwoRows(row, above, pattern) {
    const match = row.match(pattern);
    if (!match) return null;
    const [, head, nationality, birth, birthCheck, sex, expiry, expiryCheck, optional] = match;
    const base = head.slice(0, -1).slice(-9);
    const first = above.find((line) => /^[PVACI][A-Z<]/.test(line) && isNameRow(line.slice(2)));

    return {
        kind: first ? kindOf(first) : null,
        number: pattern === TWO_ROWS && isNumber(base) ? documentNumber(base, head.slice(-1), optional) : null,
        digit: head.slice(-1),
        dates: { birth, birthCheck, sex, expiry, expiryCheck },
        nationality,
        name: first?.slice(5),
    };
}

/** Three rows: the number above, the name below. */
function fromThreeRows(row, above, below, now) {
    const match = row.match(THREE_ROWS);
    if (!match) return null;
    const [, birth, birthCheck, sex, expiry, expiryCheck, nationality] = match;
    const starts = above.flatMap(spellings);
    const cards = starts.map(cardStart).filter(Boolean);
    const card = cards.find(({ number }) => number.sure) || cards[0];
    const born = dayFrom(birth, true, now);
    const personal = starts.flatMap((line) => PERSONAL_NUMBERS.map((find) => find(line, born, card))).filter(Boolean);

    return {
        kind: card && /^[ACI1L]R$/.test(card.code) ? 'visa' : 'national_id',
        // The Emirates card has a number of its own, and nobody means that one.
        number: personal.find((number) => number.sure) || personal[0] || (card?.issuer === 'ARE' ? null : card?.number),
        digit: personal.length ? null : card?.digit,
        // The card's own number tells whether the row was read right, also when the personal one is kept.
        numberRight: card?.number.sure,
        dates: { birth, birthCheck, sex, expiry, expiryCheck },
        nationality,
        name: below.find(isNameRow),
    };
}

/** A misread number is often printed on the page as well. That one is right when it fits the check digit. */
function confirmed(number, digit, printed) {
    if (!number || number.sure || !digit) return number;
    const near = (word) => word.length === number.value.length && [...word].filter((char, index) => char !== number.value[index]).length <= 2;
    const right = [...printed].find((word) => /\d{3}/.test(word) && word.length <= 9 && near(word) && passes(word.padEnd(9, '<'), digit));

    return right ? { value: right, sure: true } : number;
}

function toFacts({ kind, number: read, digit, numberRight, dates, nationality, name }, printed, now) {
    const number = confirmed(read, digit, printed);
    const birth = dayFrom(dates.birth, true, now);
    const expiry = dayFrom(dates.expiry, false, now);
    const birthSure = Boolean(birth) && passes(digits(dates.birth), dates.birthCheck);
    const expirySure = Boolean(expiry) && passes(digits(dates.expiry), dates.expiryCheck);
    const right = [birthSure, expirySure, numberRight ?? number?.sure].filter(Boolean).length;
    // Two of the three have to add up. Less than that is another part of the page.
    if (right < 2) return null;

    const country = countryName(letters(nationality).replace(/<+$/, ''));
    const sex = { M: 'male', F: 'female', X: 'other' }[dates.sex];
    const facts = { kind, numbers: {}, right };
    // One check digit is right by chance one time in ten. Both dates have to add up before either is sure,
    // and the number needs all three. Gender and nationality stand between the dates.
    const datesRight = birthSure && expirySure;
    if (number?.value) facts.numbers.machine = { value: number.value, sure: number.sure && datesRight };
    if (birth) facts.date_of_birth = { value: birth, sure: datesRight };
    if (expiry) facts.expires_on = { value: expiry, sure: datesRight };
    if (sex) facts.gender = { value: sex, sure: datesRight };
    if (country) facts.nationality = { value: country, sure: datesRight };
    const person = name ? nameFrom(name, printed) : null;
    if (person?.value) facts.legal_name = person;

    return facts;
}

/** The details in the machine-readable lines somewhere in a text, or null. `others` is the text of the person's other papers. */
export function readMachineLines(text, now = today(), others = '') {
    const lines = text.split(/\r?\n/);
    const rows = lines.map(cleanRow).filter((row) => row.length >= 20);
    const printed = wordsOf(`${text}\n${others}`);
    const score = (facts) => facts.right * 10 + Object.values(facts).filter((fact) => fact?.sure).length + (facts.kind ? 2 : 0) + (facts.numbers.machine ? 1 : 0);
    let best = null;

    rows.forEach((full, index) => {
        const above = rows.slice(Math.max(0, index - 2), index).reverse();
        const below = rows.slice(index + 1, index + 3);
        spellings(full).forEach((row) => [fromThreeRows(row, above, below, now), fromTwoRows(row, above, TWO_ROWS), fromTwoRows(row, above, ONLY_DATES)].forEach((parts) => {
            const facts = parts && toFacts(parts, printed, now);
            if (facts && (!best || score(facts) > score(best))) best = facts;
        }));
    });

    return best;
}

/* ------------------------------------------------------------------ */
/* Printed labels                                                      */
/* ------------------------------------------------------------------ */

const NO = '\\s*(?:no|nr|number|num|n[°º])\\b\\.?';
const LABELS = {
    passport: [`passport${NO}`],
    // Best first: the visa's own number, then the permit's, then the file it belongs to.
    visa: [`visa(?:\\s+grant)?${NO}`, `(?:entry|residence|resident|work)?\\s*permit${NO}`, `file(?:${NO})?(?=\\s*[:/]|\\s+\\d|\\s*$)`, `(?:u\\.?\\s?i\\.?\\s?d\\.?|unified)${NO}`],
    national_id: [`(?:national\\s+)?(?:identity|identification|id)(?:\\s+card)?${NO}`, `(?:civil|personal|citizen|national|card)${NO}`],
    expires_on: ['(?:date\\s+of\\s+)?(?:expiry|expiration)(?:\\s+date)?', 'valid\\s+(?:until|till|to|thru|through)', 'expires(?:\\s+on)?'],
    date_of_birth: ['date\\s+of\\s+birth', 'birth\\s*date', '\\bd\\.?o\\.?b\\b\\.?'],
    issued: ['(?:date\\s+of\\s+)?issu(?:e|ing|ance)(?:\\s+date)?', 'issued(?:\\s+on)?', 'valid\\s+from'],
    nationality: ['nationality', 'citizenship'],
    gender: ['\\bsex\\b', '\\bgender\\b'],
    surname: ['surname', 'last\\s+name', 'family\\s+name'],
    given: ['given\\s+names?', 'first\\s+names?', 'forenames?'],
    full_name: ['full\\s+name', '(?<!(?:sponsor|father|mother|spouse|company|employer|guardian|user|sur|first|last|given|family)(?:[’\']?s)?\\s*)\\bname\\b'],
};
const ANY_LABEL = new RegExp(Object.values(LABELS).flat().join('|'), 'i');

const MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];
const DATE = /\b(\d{4})[-/. ](\d{1,2})[-/. ](\d{1,2})\b|\b(\d{1,2})[-/. ]{1,3}(\d{1,2})[-/. ]{1,3}(\d{4})\b|\b(\d{1,2})[-/. ]*([a-z]{3})[a-z]*(?:\s*\/\s*[a-z]+)?[-/., ]*(\d{4}|\d{2})\b|\b([a-z]{3})[a-z]*[. ]+(\d{1,2})(?:st|nd|rd|th)?[, ]+(\d{4})\b/gi;

/** Every date in a text, in order. `monthFirst` settles 04/05/2027, which countries read differently. */
function datesIn(text, monthFirst) {
    return [...text.matchAll(DATE)].map((match) => {
        const [, y1, m1, d1, a, b, y2, d3, name3, y3, name4, d4, y4] = match;
        if (y1) return validDay(+y1, +m1, +d1);
        if (y2) return monthFirst ? validDay(+y2, +a, +b) : validDay(+y2, +b, +a);
        const month = MONTHS.indexOf((name3 || name4).toLowerCase()) + 1;
        if (!month) return null;

        return name3 ? validDay(y3.length === 2 ? 2000 + +y3 : +y3, month, +d3) : validDay(+y4, month, +d4);
    }).filter(Boolean);
}

/** One date that can only be month first tells how the others on the page are written. */
const writesMonthFirst = (text) => [...text.matchAll(/\b(\d{1,2})[-/.](\d{1,2})[-/.]\d{4}\b/g)].some(([, a, b]) => +a <= 12 && +b > 12);

const plainDigits = (text) => text
    .replace(/[٠-٩]/g, (char) => String(char.charCodeAt(0) - 0x660))
    .replace(/[۰-۹]/g, (char) => String(char.charCodeAt(0) - 0x6F0));

const READ = {
    number: (text) => {
        const found = text.match(/[A-Z0-9][A-Z0-9/-]*(?:\s?[/-]\s?[A-Z0-9]+)*/gi)?.find((word) => word.replace(/\D/g, '').length >= 4 && word.length >= 5);

        // A date is not a number, even where the number should be.
        return found && !datesIn(found).length ? found.replace(/\s/g, '').toUpperCase() : '';
    },
    words: (text) => {
        const found = text.match(/^[^\p{L}\d]*((?:[A-Za-zÀ-ɏ][A-Za-zÀ-ɏ'’.-]*[ ,]*)+)/u)?.[1].replace(/[ ,.-]+$/, '').trim() || '';

        return found.length >= 2 ? found : '';
    },
    sex: (text) => ({ m: 'male', f: 'female', x: 'other' }[text.match(/\b(m|f|x)(?:ale|emale)?\b/i)?.[1].toLowerCase()] || ''),
};

/** What stands behind a label: on its line up to the next label, or on the lines right below it. */
function behind(lines, patterns, read) {
    for (const pattern of patterns) {
        const label = new RegExp(pattern, 'i');
        for (let index = 0; index < lines.length; index += 1) {
            const found = lines[index].match(label);
            if (!found) continue;
            const rest = lines[index].slice(found.index + found[0].length);
            const next = rest.search(ANY_LABEL);
            const value = read(next < 0 ? rest : rest.slice(0, next));
            if (value) return value;
            for (const below of lines.slice(index + 1, index + 3)) {
                if (ANY_LABEL.test(below)) break;
                const under = read(below);
                if (under) return under;
            }
        }
    }

    return '';
}

const DATE_LABELS = ['expires_on', 'date_of_birth', 'issued'];

/** Dates often stand in a row under a row of labels, so they are matched by their place in it. */
function labelledDates(lines, monthFirst) {
    const dates = {};
    lines.forEach((line, index) => {
        const labels = DATE_LABELS
            .map((key) => ({ key, at: line.search(new RegExp(LABELS[key].join('|'), 'i')) }))
            .filter(({ at }) => at >= 0)
            .sort((a, b) => a.at - b.at);
        if (!labels.length) return;

        const here = datesIn(line, monthFirst);
        const below = lines.slice(index + 1, index + 3).map((next) => datesIn(next, monthFirst)).find((found) => found.length) || [];
        const values = here.length >= labels.length ? here : below;
        if (values.length < labels.length) return;
        labels.forEach(({ key }, place) => { dates[key] ??= values[place]; });
    });

    return dates;
}

function kindFromWords(text) {
    if (/identity\s+card|\bid\s+card|identification\s+card|national\s+id\b/i.test(text)) return 'national_id';
    if (/\b(?:e-?)?visa\b|entry\s+permit|residence\s+permit|residency/i.test(text)) return 'visa';

    return /passport|passeport|pasaporte/i.test(text) ? 'passport' : null;
}

/** The details behind the printed labels. None of them has a check digit, so none is sure. */
export function readLabels(text, now = today()) {
    const plain = plainDigits(text);
    // The machine-readable rows are full of letters that look like labels.
    const lines = plain.split(/\r?\n/).map((line) => line.trim()).filter((line) => line && !/<{2,}/.test(line));
    const dates = labelledDates(lines, writesMonthFirst(plain));
    const facts = { kind: kindFromWords(lines.join('\n')), numbers: {} };
    const unsure = (value) => ({ value, sure: false });

    IDENTITY_KINDS.forEach((kind) => {
        const value = behind(lines, LABELS[kind], READ.number);
        if (value) facts.numbers[kind] = unsure(value);
    });
    const emirates = plain.match(/\b784[- ]?\d{4}[- ]?\d{7}[- ]?\d\b/)?.[0].replace(/\D/g, '');
    if (emirates) facts.numbers.national_id = unsure(dashed(emirates));

    if (dates.expires_on) facts.expires_on = unsure(dates.expires_on);
    if (dates.date_of_birth && dates.date_of_birth < now) facts.date_of_birth = unsure(dates.date_of_birth);

    const nationality = behind(lines, LABELS.nationality, READ.words);
    if (nationality) facts.nationality = unsure(countryName(nationality.toUpperCase()) || titleCase(nationality).slice(0, 80));
    const gender = behind(lines, LABELS.gender, READ.sex);
    if (gender) facts.gender = unsure(gender);

    const parts = [behind(lines, LABELS.given, READ.words), behind(lines, LABELS.surname, READ.words)].filter(Boolean).join(' ');
    const name = parts || behind(lines, LABELS.full_name, READ.words);
    if (name) facts.legal_name = unsure(titleCase(name).slice(0, 160));

    return facts;
}

/* ------------------------------------------------------------------ */
/* What the record keeps                                               */
/* ------------------------------------------------------------------ */

/** Everything a document says, the machine-readable lines before the labels. */
export function readFacts(text, now, others) {
    const labels = readLabels(text, now);
    const machine = readMachineLines(text, now, others);
    if (!machine) return labels;

    return { ...labels, ...machine, kind: machine.kind || labels.kind, numbers: { ...labels.numbers, ...machine.numbers } };
}

/** The fields of the employee record that a document of this kind fills in. */
export function detailsFrom(kind, facts) {
    // The person can say what a document is, and its machine-readable number goes with it.
    const own = facts.numbers[kind];
    const machine = facts.numbers.machine;
    // On a visa some countries put the passport's number in the rows, so that one is always to be checked.
    const number = kind === 'visa' ? own || (machine && { ...machine, sure: false }) : machine || own;
    const details = {
        [NUMBER_FIELD[kind]]: number,
        [EXPIRY_FIELD[kind]]: facts.expires_on,
        legal_name: facts.legal_name,
        date_of_birth: facts.date_of_birth,
        gender: facts.gender,
        nationality: facts.nationality,
    };

    return Object.fromEntries(Object.entries(details).filter(([, fact]) => fact?.value));
}

/** True when there is something worth showing: a number or a date that belongs to the document. */
export function foundAnything(facts) {
    return Boolean(facts.kind && (Object.keys(facts.numbers).length || facts.expires_on));
}

/** Several papers of one person: a sure value wins, then the passport's, the ID's and the visa's. */
export function mergeDetails(documents) {
    const ordered = [...documents].sort((a, b) => IDENTITY_KINDS.indexOf(a.kind) - IDENTITY_KINDS.indexOf(b.kind));
    const merged = {};
    ordered.forEach(({ kind, facts }) => Object.entries(detailsFrom(kind, facts)).forEach(([key, fact]) => {
        if (!merged[key] || (fact.sure && !merged[key].sure)) merged[key] = fact;
    }));

    return merged;
}

/** Two dates of birth belong to two people, or one of them was misread. Both are worth a look. */
export function differentPeople(documents) {
    return new Set(documents.map(({ facts }) => facts.date_of_birth?.value).filter(Boolean)).size > 1;
}
