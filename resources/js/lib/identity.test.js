import assert from 'node:assert/strict';
import test from 'node:test';
import { checkDigit, countryName, detailsFrom, differentPeople, foundAnything, mergeDetails, readFacts, readLabels, readMachineLines } from './identity.js';

const NOW = '2026-12-26';
const values = (details) => Object.fromEntries(Object.entries(details).map(([key, fact]) => [key, fact.value]));
const allSure = (details) => Object.values(details).every((fact) => fact.sure);

/* The specimens of ICAO 9303: nobody's papers. */
const PASSPORT = 'P<UTOERIKSSON<<ANNA<MARIA<<<<<<<<<<<<<<<<<<<\nL898902C36UTO7408122F1204159ZE184226B<<<<<10';
const ID_CARD = 'I<KEND231458907<<<<<<<<<<<<<<<\n7408122F1204159UTO<<<<<<<<<<<6\nERIKSSON<<ANNA<MARIA<<<<<<<<<<';
const VISA = 'V<UTOERIKSSON<<ANNA<MARIA<<<<<<<<<<<<<<<<<<<\nL8988901C4XXX4009078F96121096ZE184226B<<<<<<';

/** A made-up card with check digits that add up. */
function card({ code = 'IL', issuer, number, optional = '', birth, sex, expiry, nationality, name }) {
    const base = number.padEnd(9, '<');
    const first = `${code.padEnd(2, '<')}${issuer.padEnd(3, '<')}${base}${checkDigit(base)}${optional}`.padEnd(30, '<');
    const second = `${birth}${checkDigit(birth)}${sex}${expiry}${checkDigit(expiry)}${nationality.padEnd(3, '<')}`.padEnd(29, '<');

    return [first, `${second}0`, name.padEnd(30, '<')].join('\n');
}

test('check digits follow the ICAO weights', () => {
    assert.equal(checkDigit('L898902C3'), '6');
    assert.equal(checkDigit('740812'), '2');
    assert.equal(checkDigit('D23145890'), '7');
});

test('a passport gives its number, dates, name and gender', () => {
    const facts = readFacts(`UTOPIA\nPassport\nEriksson\nAnna Maria\n${PASSPORT}`, NOW);
    assert.equal(facts.kind, 'passport');
    assert.deepEqual(values(detailsFrom('passport', facts)), {
        passport_number: 'L898902C3',
        passport_expires_on: '2012-04-15',
        legal_name: 'Anna Maria Eriksson',
        date_of_birth: '1974-08-12',
        gender: 'female',
    });
    assert.ok(allSure(detailsFrom('passport', facts)));
});

test('an ID card with three rows is read, whichever country it is from', () => {
    const facts = readMachineLines(ID_CARD, NOW);
    assert.equal(facts.kind, 'national_id');
    assert.equal(facts.numbers.machine.value, 'D23145890');

    const kenya = readMachineLines(card({ code: 'ID', issuer: 'KEN', number: '24567890', birth: '910203', sex: 'M', expiry: '310101', nationality: 'KEN', name: 'OTIENO<<BRIAN' }), NOW);
    assert.deepEqual(values(detailsFrom('national_id', kenya)), {
        national_id: '24567890', national_id_expires_on: '2031-01-01', legal_name: 'Brian Otieno', date_of_birth: '1991-02-03', gender: 'male', nationality: 'Kenya',
    });
});

test('the Emirates ID gives the number people know, not the number of the card', () => {
    const facts = readMachineLines(card({ issuer: 'ARE', number: '123456789', optional: '784199012345676', birth: '900105', sex: 'F', expiry: '280630', nationality: 'PAK', name: 'KHAN<<AYESHA' }), NOW);
    assert.equal(facts.numbers.machine.value, '784-1990-1234567-6');
    assert.equal(facts.nationality.value, 'Pakistan');
});

test('a card whose first letters were lost still gives its numbers, and words are never one', () => {
    const [first, second, third] = card({ issuer: 'ARE', number: '123456789', optional: '784199012345676', birth: '900105', sex: 'F', expiry: '280630', nationality: 'PAK', name: 'KHAN<<AYESHA' }).split('\n');
    const number = (start) => readMachineLines([start, second, third].join('\n'), NOW).numbers.machine;
    assert.deepEqual(number(first.slice(1)), { value: '784-1990-1234567-6', sure: true });
    assert.deepEqual(number(first.slice(6)), { value: '784-1990-1234567-6', sure: true });
    assert.equal(number(first.replace('784199012345676', '784199012345676'.replace('67', '61'))).sure, false);
    assert.equal(number('KHAN<<AYESHA<KNOOR<<<<<<<<<<<<'), undefined);
});

test('a printed number that fits the check digit replaces a misread one', () => {
    const facts = readMachineLines(`Passport No  L898902C3\n${PASSPORT.replace('L898902C3', 'L89B9O2C3')}`, NOW);
    assert.deepEqual(facts.numbers.machine, { value: 'L898902C3', sure: true });
});

test('the name on another paper confirms this one', () => {
    const row = PASSPORT.replace('ANNA<MARIA', 'ANNA<KMARIA').replace('<<<\n', '\n');
    assert.equal(readMachineLines(row, NOW).legal_name.sure, false);
    assert.deepEqual(readMachineLines(row, NOW, 'Name: Anna Maria Eriksson').legal_name, { value: 'Anna Maria Eriksson', sure: true });
});

test('a number longer than nine characters goes on in the optional part', () => {
    const long = '592345678901';
    const first = `ID${'BEL'}${long.slice(0, 9)}<${long.slice(9)}${checkDigit(long)}`.padEnd(30, '<');
    const rest = card({ issuer: 'BEL', number: '1', birth: '850101', sex: 'M', expiry: '300101', nationality: 'BEL', name: 'PEETERS<<JAN' }).split('\n').slice(1);
    assert.deepEqual(readMachineLines([first, ...rest].join('\n'), NOW).numbers.machine, { value: long, sure: true });
});

test('a visa and a residence permit are visas, and their number is to be checked', () => {
    const visa = readMachineLines(VISA, NOW);
    assert.equal(visa.kind, 'visa');
    assert.equal(detailsFrom('visa', visa).visa_number.sure, false);
    // Also when the first row was not read, or the person says it is a visa.
    const second = readFacts(`Visa\n${VISA.split('\n')[1]}`, NOW);
    assert.equal(second.kind, 'visa');
    assert.equal(detailsFrom('visa', second).visa_number.sure, false);
    assert.equal(detailsFrom('visa', readFacts(PASSPORT, NOW)).visa_number.sure, false);

    const permit = readMachineLines(card({ code: 'IR', issuer: 'GBR', number: 'ZU1234567', birth: '880808', sex: 'M', expiry: '290909', nationality: 'IND', name: 'SHAH<<RAVI' }), NOW);
    assert.equal(permit.kind, 'visa');
});

test('look-alikes and lost fillers are put right', () => {
    const [first, second] = PASSPORT.split('\n');
    const blurred = `Eriksson\nAnna Maria\n${first.slice(0, -2)}\n${second.replace('7408122', '74O8I22').replace('<<<<<10', '<<<10')}`;
    const facts = readMachineLines(blurred, NOW);
    assert.equal(facts.date_of_birth.value, '1974-08-12');
    assert.equal(facts.expires_on.value, '2012-04-15');
    assert.equal(facts.legal_name.value, 'Anna Maria Eriksson');
});

test('a misread number is never called sure', () => {
    const facts = readMachineLines(PASSPORT.replace('L898902C3', 'L89B902C3'), NOW);
    assert.deepEqual(facts.numbers.machine, { value: 'L898902C3', sure: false });
    assert.equal(facts.date_of_birth.sure, true);
    assert.equal(facts.legal_name.sure, false);
});

test('fillers read as letters do not become part of the name', () => {
    const [, second] = PASSPORT.split('\n');
    const read = (first, printed = '') => readMachineLines(`${printed}\n${first}\n${second}`, NOW).legal_name;
    assert.deepEqual(read('P<UTOERIKSSON<<ANNA<KMARIA<<<<L<LLLLLLLLLLLKL', 'Eriksson\nAnna Maria'), { value: 'Anna Maria Eriksson', sure: true });
    assert.deepEqual(read('P<UTOERIKSSON<K<ANNA<MARIA<K<KLLLLLLLLLLLLLLKL'), { value: 'Anna Maria Eriksson', sure: false });
    // A real one stays.
    assert.equal(read('P<UTOLEE<<KIM<KLAUS<<<<<<<<<<<<<<<<<<<<<<<<<<', 'Lee\nKim Klaus').value, 'Kim Klaus Lee');
});

test('a letter read twice, or a date row without the others, still gives the dates', () => {
    const [first] = PASSPORT.split('\n');
    assert.equal(readMachineLines(`${first}\nL898902C36UTO740O8122F1204159ZE184226B<<<<<10`, NOW).date_of_birth.value, '1974-08-12');

    // One zero double and one not, and a 1 beside an I that is right.
    assert.equal(readMachineLines(`${first}\nZ1234567<1IND90O10O55F3106305<<<<<<<<<<<<<<<0`, NOW).nationality.value, 'India');
    assert.equal(readMachineLines(`${first}\nEI<T9001055F3106305<<<<<<<<<<<<<<<0`, NOW).expires_on.value, '2031-06-30');

    const alone = readMachineLines('7408122F1204159UTO<<<<LLLL<L6', NOW);
    assert.deepEqual([alone.kind, alone.date_of_birth.value, alone.expires_on.value, alone.numbers], ['national_id', '1974-08-12', '2012-04-15', {}]);
});

test('rows that do not add up are not a document', () => {
    assert.equal(readMachineLines(PASSPORT.replace('7408122', '7408129').replace('1204159', '1204151'), NOW), null);
    assert.equal(readMachineLines('Some letter about nothing in particular\nwith two long lines of ordinary text', NOW), null);
});

test('a visa without machine-readable rows is read from its labels', () => {
    const facts = readFacts([
        'UNITED ARAB EMIRATES', 'RESIDENCE', 'U.I.D No : 123456789', 'File : 201/2024/7654321', 'Passport No : AB1234567',
        'Name : RAVI KUMAR SHAH', 'Nationality : INDIA', 'Sponsor Name : EXAMPLE TRADING LLC', 'Issue Date : 03/02/2025', 'Expiry Date : 02/02/2027', 'Residence permit',
    ].join('\n'), NOW);
    assert.equal(facts.kind, 'visa');
    const details = detailsFrom('visa', facts);
    assert.deepEqual(values(details), { visa_number: '201/2024/7654321', visa_expires_on: '2027-02-02', legal_name: 'Ravi Kumar Shah', nationality: 'India' });
    assert.ok(Object.values(details).every((fact) => !fact.sure));
});

test('dates in a row are matched to the labels above them', () => {
    const facts = readLabels('IDENTITY CARD\nDate of Birth   Issue Date   Expiry Date\n05 JAN 1990   01 JUL 2023   30 JUN 2028\nSex: F', NOW);
    assert.equal(facts.date_of_birth.value, '1990-01-05');
    assert.equal(facts.expires_on.value, '2028-06-30');
    assert.equal(facts.gender.value, 'female');
});

test('the way dates are written is taken from the page', () => {
    assert.equal(readLabels('Visa\nExpiry date: 04/05/2027', NOW).expires_on.value, '2027-05-04');
    assert.equal(readLabels('Visa\nIssue date: 03/25/2025\nExpiry date: 04/05/2027', NOW).expires_on.value, '2027-04-05');
    assert.equal(readLabels('Visa\nValid until 2027-05-04', NOW).expires_on.value, '2027-05-04');
    assert.equal(readLabels('Visa\nExpiry date: ٠٤/٠٥/٢٠٢٧', NOW).expires_on.value, '2027-05-04');
});

test('a page that is no such document gives nothing', () => {
    assert.equal(foundAnything(readFacts('Invoice 20391\nTotal due 400.00\nThank you', NOW)), false);
});

test('several papers are put together, the sure value first', () => {
    const passport = { kind: 'passport', facts: readFacts(PASSPORT, NOW) };
    const visa = { kind: 'visa', facts: readFacts('Visa No: 99887766\nFull name: ANNA ERIKSON\nExpiry date: 01/02/2027', NOW) };
    const details = values(mergeDetails([visa, passport]));
    assert.equal(details.legal_name, 'Anna Maria Eriksson');
    assert.equal(details.visa_number, '99887766');
    assert.equal(details.passport_number, 'L898902C3');
    assert.equal(details.visa_expires_on, '2027-02-01');
});

test('papers of two people are noticed', () => {
    const mine = { kind: 'passport', facts: readFacts(PASSPORT, NOW) };
    const other = { kind: 'national_id', facts: readMachineLines(card({ issuer: 'KEN', number: '24567890', birth: '910203', sex: 'M', expiry: '310101', nationality: 'KEN', name: 'OTIENO<<BRIAN' }), NOW) };
    assert.equal(differentPeople([mine, mine]), false);
    assert.equal(differentPeople([mine, other]), true);
});

test('country codes become names', () => {
    assert.equal(countryName('ARE'), 'United Arab Emirates');
    assert.equal(countryName('D'), 'Germany');
    assert.equal(countryName('UTO'), '');
});
