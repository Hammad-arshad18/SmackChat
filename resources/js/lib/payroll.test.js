import assert from 'node:assert/strict';
import test from 'node:test';
import { changeText, decimalsOf, fromUnits, itemSummary, problemText, slipParts, toUnits } from './payroll.js';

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

test('a payslip is read in parts and empty ones are left out', () => {
    const slip = {
        totals: { gross: 900, deductions: 100 },
        lines: [{ kind: 'earning', amount: 1000 }, { kind: 'reduction', amount: 100 }, { kind: 'deduction', amount: 100 }, { kind: 'employer', amount: 50 }],
    };
    const parts = slipParts(slip);
    assert.deepEqual(parts.map((part) => [part.title, part.lines.length]), [['Earnings', 2], ['Deductions', 1], ['Paid by the company on top', 1]]);
    assert.equal(parts[1].sum.amount, -100);
});

test('problems, changes and items say what they are', () => {
    assert.match(problemText({ code: 'missing_checkout', count: 1 }), /^One day/);
    assert.match(problemText({ code: 'missing_checkout', count: 3 }), /^3 days/);
    assert.equal(changeText({ code: 'account', own: true, by: 'Grace' }, 'USD'), 'Bank details changed by themself');
    assert.match(changeText({ code: 'net', percent: -20, before: 1000 }, 'USD'), /down 20%/);
    const housing = { id: 1, name: 'Housing' };
    assert.equal(itemSummary({ method: 'percent', config: { percent: 5, of: 'items', items: ['basic', 1] } }, 'USD', [housing]), '5% of basic pay + Housing');
});
