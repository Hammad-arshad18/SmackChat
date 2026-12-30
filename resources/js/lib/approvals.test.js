import assert from 'node:assert/strict';
import test from 'node:test';
import { approvalLine, isStep, kindsIn, outcomeOf } from './approvals.js';
import { freshIn, readBy, withNotice } from './notices.js';

const supplies = (can, more = {}) => ({ kind: 'supplies', data: { requested_by: 'Grace', number: 'SR-1', items: [{ name: 'Coffee', quantity: 5 }], can, ...more } });

test('each kind says who and what in one line', () => {
    assert.equal(approvalLine(supplies({ decide: true })).what, 'Coffee × 5 · SR-1');
    const loan = approvalLine({ kind: 'loan', data: { user: { name: 'Wade' }, kind: 'loan', installments: 3, amount: 120000, currency: 'AED' } });
    assert.equal(loan.who, 'Wade');
    assert.match(loan.what, /3 installments/);
    const leave = approvalLine({ kind: 'leave', data: { user: { name: 'Wade' }, type: 'Annual', start_date: '2026-12-30', end_date: '2026-12-31', half: null, days: 2, over_days: 1 } });
    assert.match(leave.warning, /more than their quota/);
});

test('a smaller deduction says what it is instead of, and a removal says so', () => {
    const data = { user: { name: 'Wade' }, label: 'Absence', payroll: 'November 2026', asked_by: 'Grace', amount: 100000, was: 380952, currency: 'AED', removes: false, status: 'waiting' };
    const line = approvalLine({ kind: 'deduction', data });
    assert.equal(line.what, 'Absence · November 2026 · asked by Grace');
    assert.match(line.warning, /instead of .*3,809.52/);
    const gone = approvalLine({ kind: 'deduction', data: { ...data, removes: true, amount: 0 } });
    assert.match(gone.what, /^Remove Absence/);
    assert.match(gone.figure, /3,809.52/);
    assert.equal(gone.warning, '');
    assert.equal(outcomeOf({ kind: 'deduction', data: { ...data, status: 'declined' } }).label, 'Declined');
});

test('approved supplies are a step to do and not a decision', () => {
    assert.equal(isStep(supplies({ decide: true })), false);
    assert.equal(isStep(supplies({ decide: false, issue: true })), true);
    assert.equal(isStep({ kind: 'leave', data: {} }), false);
});

test('a letter says which one and for whom, and can be declined', () => {
    const letter = { user: { name: 'Wade' }, name: 'Salary certificate', addressed_to: 'City Bank', purpose: null };
    assert.equal(approvalLine({ kind: 'letter', data: letter }).what, 'Salary certificate · for City Bank');
    assert.equal(outcomeOf({ kind: 'letter', data: { status: 'issued' } }).label, 'Approved');
    assert.equal(outcomeOf({ kind: 'letter', data: { status: 'declined' } }).label, 'Declined');
});

test('the filter offers only what is in the list', () => {
    assert.deepEqual(kindsIn([supplies({}), supplies({})]).map((kind) => [kind.value, kind.count]), [['supplies', 2]]);
});

test('a decision keeps its outcome when the request goes on', () => {
    assert.equal(outcomeOf(supplies({}, { status: 'received', decision: { approved: true } })).label, 'Approved');
    assert.equal(outcomeOf(supplies({}, { status: 'rejected', decision: { approved: false } })).label, 'Declined');
    assert.equal(outcomeOf({ kind: 'leave', data: { status: 'cancelled' } }).label, 'Cancelled since');
    assert.equal(outcomeOf({ kind: 'expense', data: { status: 'rejected' } }).label, 'Declined');
});

const notice = (id, more = {}) => ({ id, tag: `t-${id}`, url: '/w/x/approvals', read: false, ...more });

test('a live notice goes on top once and replaces what it is about', () => {
    const list = withNotice([notice(1, { tag: 'same' })], notice(2, { tag: 'same' }));
    assert.deepEqual(list.map((row) => [row.id, row.read]), [[2, false], [1, true]]);
    assert.equal(withNotice(list, notice(2)), list);
});

test('only what is new and unread is said', () => {
    assert.deepEqual(freshIn([notice(3), notice(2, { read: true }), notice(1)], 1).map((row) => row.id), [3]);
});

test('opening the page of a notice reads it', () => {
    assert.deepEqual(readBy([notice(1), notice(2, { url: '/w/x/leave' }), notice(3, { read: true })], '/w/x/approvals'), [1]);
});

test('a document says what kind it is, and who added it when that was someone else', () => {
    const paper = { user: { name: 'Wade' }, name: 'Degree', category: 'certificate', uploaded_by: 'Wade', status: 'waiting' };
    assert.equal(approvalLine({ kind: 'document', data: paper }).what, 'Certificate · Degree');
    assert.equal(approvalLine({ kind: 'document', data: { ...paper, uploaded_by: 'Grace' } }).what, 'Certificate · Degree · added by Grace');
    assert.equal(outcomeOf({ kind: 'document', data: { ...paper, status: 'approved' } }).label, 'Approved');
});
