import assert from 'node:assert/strict';
import test from 'node:test';
import { adjustmentTitle, agreedText, changeText, dayRows, daySummary, decimalsOf, fromUnits, isWhole, itemSummary, payFigure, periodText, problemShort, problemText, slipColumns, slipParts, toUnits } from './payroll.js';

test('an amount goes to whole units and back without losing anything', () => {
    assert.equal(toUnits(1234.56, 'USD'), 123456);
    // 1.005 × 100 is 100.49999… in a computer; two decimals were typed, so this cannot happen with real input.
    assert.equal(toUnits(4.35, 'USD'), 435);
    assert.equal(toUnits(1234.567, 'KWD'), 1234567);
    assert.equal(toUnits(1234, 'JPY'), 1234);
    assert.equal(fromUnits(1234567, 'KWD'), 1234.567);
    assert.equal(toUnits(null, 'USD'), null);
    assert.equal(toUnits(0, 'USD'), 0);
    assert.deepEqual(['USD', 'JPY', 'OMR'].map(decimalsOf), [2, 0, 3]);
});

test('a payslip is read as what is added and what comes off, and the two make the net pay', () => {
    const slip = {
        totals: { gross: 1150, deductions: 100, net: 895 },
        lines: [
            { kind: 'earning', key: 'basic', amount: 1000 }, { kind: 'reduction', key: 'late', amount: 50 }, { kind: 'earning', key: 'item-1', amount: 200 },
            { kind: 'deduction', key: 'item-2', amount: 100 }, { kind: 'employer', key: 'item-3', amount: 50 }, { kind: 'repayment', key: 'loan-1', amount: 150 },
            { kind: 'rounding', key: 'rounding', amount: -5 },
        ],
    };
    const parts = slipParts(slip);
    assert.deepEqual(parts.map((part) => [part.title, part.lines.length, part.total ?? null]), [['Earnings', 2, 1200], ['Deductions', 4, -305], ['Paid by the company on top', 1, null]]);
    assert.equal(slipParts({ ...slip, lines: [...slip.lines, { kind: 'expense', amount: 10 }] })[0].title, 'Earnings, expenses and loans');
    const row = slipColumns(slip);
    assert.deepEqual(row, { basic: 1000, additions: 200, deductions: -305, net: 895 });
    assert.equal(row.basic + row.additions + row.deductions, row.net);
    assert.deepEqual(slipColumns({ lines: [], totals: {} }), { basic: 0, additions: 0, deductions: 0, net: 0 });
});

test('a figure in a column has no currency, and decimals only when one of them needs it', () => {
    assert.match(payFigure(123456, 'USD'), /1.?234.56/);
    assert.match(payFigure(123400, 'USD', true), /^1.?234$/);
    assert.equal(payFigure(-500, 'JPY'), '−500');
    assert.equal(isWhole([100, 0, -2500], 'USD'), true);
    assert.equal(isWhole([100, 150], 'USD'), false);
    assert.equal(isWhole([1500], 'KWD'), false);
});

test('a deduction says for which days it is and what was agreed on', () => {
    const line = { days: [{ date: '2026-11-03', minutes: 60 }, { date: '2026-11-04', units: 1 }, { date: '2026-11-05', units: 2 }], agreed: { was: 2500, on: '2026-12-01', reason: 'Flat tyre' } };
    assert.deepEqual(dayRows(line).map((row) => row.amount.replace(/ 0m$/, '')), ['1h', 'Half day', '']);
    assert.match(dayRows(line)[0].date, /Tue.*3|3.*Tue/);
    assert.deepEqual(dayRows({}), []);
    assert.equal(daySummary({ days: line.days.slice(1) }), '1.5 days');
    assert.match(daySummary({ days: [{ date: '2026-11-03', minutes: 60 }, { date: '2026-11-04', minutes: 21 }] }), /^2 days · 1h 21m$/);
    assert.match(agreedText(line, 'USD'), /instead of .*25.00: Flat tyre$/);
    assert.equal(agreedText({}, 'USD'), '');
    assert.match(agreedText({ agreed: { ...line.agreed, by: 'Grace', approved_by: 'Ada' } }, 'USD'), /by Grace, approved by Ada, instead of/);
    const row = { label: 'Lost key', was: 5000, amount: 0, removes: true, status: 'approved', currency: 'USD' };
    assert.match(adjustmentTitle(row), /removed, was .*50.00/);
    assert.match(adjustmentTitle({ ...row, status: 'waiting' }), /remove .*50.00/);
    assert.match(adjustmentTitle({ ...row, removes: false, amount: 1000 }), /10.00 instead of/);
    assert.match(adjustmentTitle({ ...row, amount: null }), /all of .* again/);
});

test('problems, changes and items say what they are', () => {
    assert.match(problemText({ code: 'missing_checkout', count: 1 }), /^One day/);
    assert.match(problemText({ code: 'missing_checkout', count: 3 }), /^3 days/);
    assert.equal(problemShort({ code: 'open', count: 1 }), '1 day still running');
    assert.equal(problemShort({ code: 'something_new' }), 'something_new');
    assert.equal(changeText({ code: 'account', own: true, by: 'Grace' }, 'USD'), 'Bank details changed by themself');
    assert.match(changeText({ code: 'net', percent: -20, before: 1000 }, 'USD'), /down 20%/);
    assert.match(changeText({ code: 'removed', label: 'Lost key', before: 5000, by: 'Grace', approved_by: 'Lin', reason: 'Found' }, 'USD'), /removed by Grace, approved by Lin. Found$/);
    const housing = { id: 1, name: 'Housing' };
    assert.equal(itemSummary({ method: 'percent', config: { percent: 5, of: 'items', items: ['basic', 1] } }, 'USD', [housing]), '5% of basic pay + Housing');
});

test('a period names its month once', () => {
    const text = periodText({ period_from: '2026-12-01', period_to: '2026-12-31' });
    assert.equal(text.match(/December/g).length, 1);
    assert.match(periodText({ period_from: '2026-12-16', period_to: '2027-01-15' }, true), /2026.*2027/);
    assert.doesNotMatch(periodText({ period_from: '2026-12-20', period_to: '2026-12-20' }), /–|-/);
});
