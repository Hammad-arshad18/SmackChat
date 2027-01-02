import assert from 'node:assert/strict';
import test from 'node:test';
import { asList, claimsIn, cleanAnswer, factsFor, groundedPoints, holdLinks, inPieces, inventedIn, isBroken, isNoRewrite, isTalk, keyLines, kindFor, lostFrom, mendMentions, putLinks, rewriteKind, rewritePrompt, rewriteTokens, summaryPrompt, transcriptLines, transcriptParts, withLeftOut, withoutSentences, worthReading, writePrompt } from './aiText.js';

test('links and code are held back and come back as they were', () => {
    const { text, held } = holdLinks('See https://x.test/a?b=1. Run `npm i` first.');

    assert.equal(text, 'See [link 1]. Run [link 2] first.');
    assert.equal(putLinks('First run [Link 2], then see [link 1].', held), 'First run `npm i`, then see https://x.test/a?b=1.');
    // A dollar sign in a link is no pattern.
    assert.equal(putLinks('[link 1]', ['https://x.test/$&']), 'https://x.test/$&');
});

test('a mention is whole again, and the words after it stay in the text', () => {
    const names = ['Ada Lovelace', 'Ada'];

    assert.equal(mendMentions('Ada Lovelace, can you send it?', 'hey @Ada Lovelace can you send it', names), '@Ada Lovelace, can you send it?');
    assert.equal(mendMentions('Hi @Ada, can you?', 'hey @Ada Lovelace can you', ['Ada Lovelace']), 'Hi @Ada Lovelace, can you?');
    assert.equal(mendMentions('Please send it to me.', '@Ada Lovelace send it', names), '@Ada Lovelace, please send it to me.');
    assert.equal(mendMentions('Nothing here', 'no mention', names), 'Nothing here');
});

test('what got lost on the way is named', () => {
    assert.deepEqual(lostFrom('@Lin Zhao send 12 boxes by 15:00, see https://x.test/a.', 'Please send the boxes.', ['Lin Zhao']), ['@Lin Zhao', 'https://x.test/a', '12', '15:00']);
    assert.deepEqual(lostFrom('1. one\n2. two', 'one and two'), []);
    assert.deepEqual(lostFrom('by 3pm', 'before 3pm'), []);
});

test('what a model puts around its answer goes', () => {
    assert.equal(cleanAnswer('Sure! Here is the rewritten message:\n"Hello there."'), 'Hello there.');
    assert.equal(cleanAnswer('<think>hm</think>\n\nHello.'), 'Hello.');
    assert.equal(cleanAnswer('Message: Hello.\n\nMessage:\nanother one'), 'Hello.');
    assert.equal(cleanAnswer('Thank you all.\n\nBest regards,\n[Your Name]'), 'Thank you all.');
    assert.equal(cleanAnswer('Here is the plan: we start at nine.'), 'Here is the plan: we start at nine.');
    assert.equal(cleanAnswer('"Yes" is what "he" said'), '"Yes" is what "he" said');
});

test('a button of the app is one kind of rewrite, told with examples', () => {
    assert.equal(rewriteKind({ action: 'fix-grammar', tone: 'more-formal' }), 'grammar');
    assert.equal(rewriteKind({ length: 'shorter' }), 'shorter');
    assert.equal(rewriteKind({ tone: 'more-casual' }), 'casual');
    assert.equal(rewriteKind({ tone: 'as-is', length: 'as-is', action: 'rewrite' }), 'clearer');
    const prompt = rewritePrompt('are you in today?', 'formal', ['15:00']);
    assert.match(prompt.system, /Never answer the message/);
    assert.match(prompt.system, /must contain: 15:00/);
    assert.ok(prompt.examples.length >= 2);
    assert.equal(kindFor('Are you in tomorrow?', 'clearer'), 'grammar');
    assert.equal(kindFor('Are you in tomorrow?', 'formal'), 'formal');
    assert.equal(prompt.user, 'Message:\nare you in today?');
});

test('a text is edited line by line and put together as it was', () => {
    const text = 'Hi team,\n\nit went down at 23:10.\n- find out why it was slow\n2. nobody deploys until friday\n\nmore here [link 1]';
    const pieces = inPieces(text);

    assert.equal(pieces.map((piece) => piece.lead + piece.text + piece.gap).join(''), text);
    assert.deepEqual(pieces.map((piece) => piece.lead), ['', '', '- ', '2. ', '']);
    assert.deepEqual(pieces.map((piece) => piece.keep), [true, false, false, false, true]);
    assert.equal(inPieces('ok')[0].keep, true);
    assert.equal(inPieces('cant come')[0].keep, false);
    assert.equal(inPieces('- nobody deploys until friday\n- x', 'shorter')[0].keep, true);
    assert.ok(rewriteTokens('x'.repeat(1200)) > 400);
});

test('an answer is not taken for a rewrite', () => {
    assert.equal(isNoRewrite('Can you?', `${'x y '.repeat(60)}?`, 'formal'), true);
    assert.equal(isNoRewrite('hey can u send it', 'Could you please send it to me?', 'formal'), false);
    assert.equal(isNoRewrite('x', ' ', 'formal'), true);
    assert.equal(isNoRewrite('Are you coming tomorrow?', 'I am coming tomorrow.', 'formal'), true);
    assert.equal(isNoRewrite('send it to him', 'Please send it to Bram.', 'formal'), true);
    assert.equal(isNoRewrite('Are you coming or should I ask Priya?', 'I am unavailable. Could you ask Priya?', 'formal'), true);
    assert.equal(isNoRewrite('Are you coming to the meeting tomorrow or should I ask Priya?', 'Should I ask Priya?', 'clearer'), true);
    assert.equal(isNoRewrite('something about tomorrow', 'Let\'s meet tomorrow about the launch.', 'shorter'), true);
    assert.match(rewritePrompt('are you in?', 'formal', [], true).system, /stays that question/);
});

test('a model that is broken on this device is noticed', () => {
    assert.equal(isBroken('!send!!!!!!!!!!!!!!!!!!!!!!!!'), true);
    assert.equal(isBroken('!!!! !!!!!'), true);
    assert.equal(isBroken('OK'), false);
    assert.equal(isBroken('That is great news!!! Thank you.'), false);
});

test('a message is given what it is about and nothing else', () => {
    const about = {
        me: { name: 'Ada Lovelace', title: 'Founder' }, company: 'Northwind', today: 'Thursday, 31 December 2026',
        place: { label: 'Tom Becker', type: 'dm' }, people: [{ name: 'Tom Becker', title: 'Support lead' }, { name: 'Priya Nair', title: 'Designer', away: 'Annual leave until Mon' }],
        shift: 'Ada has been at work since 09:00.', leave: { left: ['22 days of annual leave are left.'], ahead: ['Annual leave from 4 to 8 January is approved.'] }, holidays: ['1 January is New Year.'],
    };

    assert.deepEqual(factsFor('ask him for the numbers', about), ['I am Ada Lovelace, Founder at Northwind.', 'I write to Tom Becker, Support lead.']);
    const leave = factsFor('tell him I am on leave next week and priya covers', about);
    assert.equal(leave[0], 'Today is Thursday, 31 December 2026.');
    assert.ok(leave.includes('Annual leave from 4 to 8 January is approved.'));
    assert.ok(leave.includes('Priya Nair is Designer and is away (Annual leave until Mon).'));
    assert.ok(!leave.some((line) => line.includes('since 09:00')));
    assert.ok(factsFor('say I am leaving for lunch', about).some((line) => line.includes('since 09:00')));
    assert.deepEqual(factsFor('anything', {}), []);
});

test('what is written knows the facts, the chat and what is there', () => {
    const { user, system } = writePrompt('say yes', { tone: 'more-formal', facts: ['Today is Monday.'], messages: [{ name: 'Tom', text: 'Can you\ncome?' }], reply: true });

    assert.equal(user, 'Facts:\n- Today is Monday.\n\nChat:\nTom: Can you come?\n\nWrite: say yes');
    assert.match(system, /professional/);
    assert.match(writePrompt('add the date', { kind: 'post', current: 'We are moving.' }).user, /The post so far:\nWe are moving\.\n\nChange it like this: add the date/);
});

test('a conversation is read with who and when, its newest part first of all', () => {
    const lines = transcriptLines([
        { user: { name: 'Ada' }, text: 'Hello\nall' }, { deleted: true, text: 'gone' }, { system_type: 'attendance', text: 'Checked out' },
        { name: 'Tom', text: '', attachments: [{ name: 'Plan.pdf' }] },
    ], () => 'Mon 09:00');

    assert.deepEqual(lines, ['Ada (Mon 09:00): Hello all', 'Tom (Mon 09:00): [sent Plan.pdf]']);
    assert.deepEqual(transcriptParts(['aaaa', 'bbbb', 'cccc', 'dddd'], 10, 5), ['aaaa\nbbbb', 'cccc\ndddd']);
    assert.deepEqual(transcriptParts(['aaaa', 'bbbb', 'cccc', 'dddd'], 10, 1), ['cccc\ndddd']);
    assert.deepEqual(transcriptParts([], 10, 2), []);
    assert.match(summaryPrompt('x', { points: 3 }).system, /at most 3 points/);
});

test('a summary keeps only what was said', () => {
    const chat = 'Ada: the launch moves to the 16th, the supplier is late\nTom: I will tell the customers';
    const points = groundedPoints('Here are the points:\n- Ada moved the launch to the 16th because the supplier is late.\n- The budget was raised to 5000.\n- Tom will tell the customers.\n- Tom tells the customers.\n- Marketing prepares glossy brochures.\n- Bram will tell the customers.\n- The launch was moved by Karim.', chat);

    assert.deepEqual(points, ['Ada moved the launch to the 16th because the supplier is late.', 'Tom will tell the customers.']);
    assert.equal(asList(points).split('\n').length, 2);
});

test('a time or a date that nobody gave is found', () => {
    assert.deepEqual(inventedIn('We start at 9:30 on 4 May with 12 people.', 'start 09:30, 12 people'), ['4']);
    assert.deepEqual(inventedIn('See [link 1] at 3.', 'at 3pm'), []);
    assert.equal(withoutSentences('Welcome Priya. She starts at 14:20. Say hello!', ['14:20']), 'Welcome Priya. Say hello!');
    assert.equal(withoutSentences('It is at 14:20.', ['14:20']), 'It is at 14:20.');
});

test('a message does not say that something is done when nobody said so', () => {
    assert.deepEqual(claimsIn('Okay, I’ve updated the report.', 'write a short reply'), ['I’ve updated']);
    assert.deepEqual(claimsIn('I have updated the report.', 'say I updated the report'), []);
    assert.deepEqual(claimsIn('I have been at work since nine.', ''), []);
    assert.equal(isTalk('I am sorry, but I do not see any text from the user.'), true);
    assert.equal(isTalk('Hi Tom, here is the text for the user guide.'), false);
});

test('what a summary left out is quoted under it', () => {
    const quotes = ['Lin (Wed 09:00): Then coral it is, I can finish the screen by Friday', 'Grace (Wed 09:10): The build is failing on iOS since the update'];

    assert.deepEqual(withLeftOut(['Lin will finish the coral screen by Friday.'], quotes), ['Lin will finish the coral screen by Friday.', '**Grace:** The build is failing on iOS since the update']);
});

test('the messages that matter are quoted in their order', () => {
    const lines = ['Ada: Morning everyone', 'Ada: Lunch?', 'Lin: Then coral it is, I can finish it by Friday', 'Tom: haha nice', 'Grace: The build is failing on iOS', 'Mei: Who has the final price list?', 'Lin: ok'];

    assert.deepEqual(keyLines(lines, 3), ['Lin: Then coral it is, I can finish it by Friday', 'Grace: The build is failing on iOS', 'Mei: Who has the final price list?']);
    assert.deepEqual(keyLines(['Ada: hi', 'Tom: hello']), []);
    assert.equal(worthReading(lines.join('\n'), 3).split('\n').length, 3);
    assert.equal(worthReading('Ada: hi\nTom: hello', 1), 'Ada: hi\nTom: hello');
});
