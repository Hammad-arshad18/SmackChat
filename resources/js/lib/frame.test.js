import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isAnotherPage, pageName } from './frame.js';

const at = (path, params = {}, meta = {}) => ({ path: `/w/acme${path}`, params: { slug: 'acme', ...params }, meta });

test('a conversation is named by its channel', () => {
    const route = at('/c/general', { channel: 'general' });

    assert.deepEqual(pageName(route, { channel: { label: 'general', type: 'public' } }), { title: 'general', kind: 'Channel' });
    assert.deepEqual(pageName(route, { channel: { label: 'Lin Zhao', type: 'dm' } }), { title: 'Lin Zhao', kind: 'Direct message' });
    assert.deepEqual(pageName(route), { title: 'Conversation', kind: 'Channel' });
});

test('every page of the menu has its name', () => {
    const pages = [
        [at(''), 'Today'],
        [at('/attendance'), 'Attendance'],
        [at('/leave'), 'Leave'],
        [at('/approvals'), 'Approvals'],
        [at('/payroll', {}, { payroll: true }), 'Payroll'],
        [at('/payroll/v1.abc', { payroll: 'v1.abc' }, { payroll: true }), 'Payroll'],
        [at('/assets', {}, { assets: true }), 'Assets'],
        [at('/assets/v1.abc', { asset: 'v1.abc' }, { assets: true }), 'Asset'],
        [at('/assets/passes/v1.abc', { pass: 'v1.abc' }, { assets: true }), 'Gate pass'],
        [at('/supplies', {}, { supplies: true }), 'Supplies'],
        [at('/supplies/v1.abc', { supply: 'v1.abc' }, { supplies: true }), 'Supplies'],
        [at('/feed', {}, { feed: true }), 'Feed'],
        [at('/hr', {}, { hr: true }), 'HR'],
        [at('/hr/leaving/v1.abc', { departure: 'v1.abc' }, { hr: true }), 'HR'],
        [at('/recruitment', {}, { recruitment: true }), 'Recruitment'],
        [at('/recruitment/candidates/v1.abc', { candidate: 'v1.abc' }, { recruitment: true }), 'Recruitment'],
        [at('/hours'), 'Schedule'],
        [at('/guide'), 'New in V2'],
        [at('/members'), 'People'],
        [at('/members/access'), 'Access'],
        [at('/members/v1.abc', { person: 'v1.abc' }), 'Employee'],
        [at('/billing'), 'Plans'],
        [at('/settings'), 'Settings'],
    ];

    for (const [route, title] of pages) {
        assert.deepEqual(pageName(route), { title, kind: '' }, route.path);
    }
});

test('the assistant goes by the name the company sees', () => {
    assert.equal(pageName(at('/assistant', {}, { assistant: true }), { assistant: 'Tock' }).title, 'Tock');
});

test('only another path is another page', () => {
    assert.equal(isAnotherPage({ path: '/w/acme/leave' }, { path: '/w/acme' }), true);
    assert.equal(isAnotherPage({ path: '/w/acme/c/general' }, { path: '/w/acme/c/design' }), true);
    assert.equal(isAnotherPage({ path: '/w/acme/hr', query: { tab: 'letters' } }, { path: '/w/acme/hr', query: {} }), false);
    assert.equal(isAnotherPage({ path: '/w/acme' }, undefined), false);
    assert.equal(isAnotherPage({ path: '/w/acme' }, { path: '' }), false);
});
