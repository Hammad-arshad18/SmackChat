import assert from 'node:assert/strict';
import test from 'node:test';
import { companyAddress, isPhone, openAppLink, openInviteLink } from './phoneApp.js';

test('the company code is a plain web address', () => {
    assert.equal(companyAddress('https://chat.example.com'), 'https://chat.example.com/login');
});

test('links to the app name the server', () => {
    const connect = new URL(openAppLink('https://chat.example.com:8443'));
    assert.equal(connect.protocol, 'smackchat:');
    assert.equal(connect.searchParams.get('server'), 'https://chat.example.com:8443');

    const invite = new URL(openInviteLink('https://chat.example.com', 'abcDEF_123-456789'));
    assert.ok(invite.href.startsWith('smackchat://invite/abcDEF_123-456789?'));
    assert.equal(invite.searchParams.get('server'), 'https://chat.example.com');
});

test('a computer is not offered to open the app', () => {
    assert.equal(isPhone({ userAgent: 'Mozilla/5.0 (Linux; Android 16; Pixel 9)' }), true);
    assert.equal(isPhone({ userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_0 like Mac OS X)' }), true);
    assert.equal(isPhone({ userAgent: 'Mozilla/5.0 (Macintosh)', platform: 'MacIntel', maxTouchPoints: 5 }), true);
    assert.equal(isPhone({ userAgent: 'Mozilla/5.0 (Macintosh)', platform: 'MacIntel', maxTouchPoints: 0 }), false);
    assert.equal(isPhone({ userAgent: 'Mozilla/5.0 (Windows NT 10.0)', platform: 'Win32', maxTouchPoints: 10 }), false);
});
