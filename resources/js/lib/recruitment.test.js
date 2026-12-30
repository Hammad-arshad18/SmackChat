import assert from 'node:assert/strict';
import test from 'node:test';
import { companyClock, eventLabel, guessCandidate, interviewMail, nameFromFile, rejectionMail } from './recruitment.js';

test('a CV says who it is of', () => {
    const cv = 'CURRICULUM VITAE\nSAM RIVERA\nSenior Backend Engineer\nsam.rivera@Example.com | +971 50 111 2222\n\nExperience 2015-2024';
    assert.deepEqual(guessCandidate(cv, 'x.pdf'), { name: 'Sam Rivera', email: 'sam.rivera@example.com', phone: '+971 50 111 2222' });
});

test('years and short numbers are not a phone, and a heading is not a name', () => {
    assert.deepEqual(guessCandidate('Profile Summary\n2015 - 2024 worked\nref 12345', 'kim_lee-CV (2).pdf'), { name: 'Kim Lee', email: '', phone: '' });
});

test('without text the name is the file name', () => {
    assert.equal(nameFromFile('ana.maria-SILVA_resume_final.docx'), 'Ana Maria Silva');
    assert.deepEqual(guessCandidate('', 'scan0001.jpg'), { name: 'Scan', email: '', phone: '' });
});

test('an interview time is shown by the clock of the company', () => {
    assert.deepEqual(companyClock('2026-12-30T06:00:00+00:00', 'Asia/Dubai'), { day: '2026-12-30', time: '10:00' });
    assert.deepEqual(companyClock('2026-12-30T22:30:00+00:00', 'Asia/Dubai'), { day: '2026-12-31', time: '02:30' });
});

test('the mails greet by first name and say how to meet', () => {
    const mail = interviewMail({ candidate: 'Sam Rivera', opening: 'Designer', company: 'Northwind', when: 'Wed 30 Dec 2026, 10:00', kind: 'onsite', place: 'Marina Plaza', minutes: 45, sender: 'Nadia' });
    assert.equal(mail.subject, 'Interview for Designer at Northwind');
    assert.match(mail.body, /^Dear Sam,/);
    assert.match(mail.body, /How: at Marina Plaza/);
    assert.match(rejectionMail({ candidate: '', opening: 'Designer', company: 'Northwind', sender: 'Nadia' }).body, /^Dear there,/);
});

test('the history says where an application was moved to', () => {
    assert.equal(eventLabel({ type: 'stage', stage: 'offer' }), 'Moved to Offer');
    assert.equal(eventLabel({ type: 'emailed' }), 'Emailed the candidate');
});
