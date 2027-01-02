// SPDX-License-Identifier: GPL-2.0-or-later
// SPDX-FileCopyrightText: Lufox Digital GmbH

/**
 * The whole new text on the approval card: nr-llm's preview line holds at
 * most 120 characters of a value, the box below the lines holds all of it.
 *
 * Both surfaces render the card themselves, so both are covered.
 */

import {readFileSync} from 'node:fs';
import {describe, test, expect, beforeEach, afterEach, jest} from '@jest/globals';
import axe from 'axe-core';
import {chatFullTextStyles} from '../../Resources/Public/JavaScript/chat-full-text.js';

const SURFACES = [
    {name: 'chat-app (full page)', module: '../../Resources/Public/JavaScript/chat-app.js', tag: 'nr-chat-app', open: false},
    {name: 'ai-chat-panel (popup)', module: '../../Resources/Public/JavaScript/ai-chat-panel.js', tag: 'ai-chat-panel', open: true},
];

const LONG = `<p>First paragraph with <strong>markup</strong>.</p>\n<script>window.hacked = true</script>\n${'word '.repeat(600)}the last word`;
const LENGTH = [...LONG].length;
const CUT = `Text: changed from character 1 on, currently (nothing), proposed “${LONG.slice(0, 120)}…”`;

function call(overrides = {}) {
    return {
        name: 'create_content_element_draft',
        actionLabel: 'Create content element',
        toolStillRegistered: true,
        previewLines: ['Header: “Short”', CUT],
        fullTexts: [{label: 'Text', text: LONG}],
        technicalDetails: 'Page 12',
        previewFailed: false,
        argumentsJson: '{"header":"Short"}',
        ...overrides,
    };
}

async function render({module, tag, open}, calls, answers = 'plain') {
    await import(module);
    const el = document.createElement(tag);
    document.body.append(el);
    Object.assign(el.chat, {
        activeUid: 1,
        loading: false,
        available: true,
        issues: [],
        conversations: [{uid: 1, title: 'Demo', status: 'awaiting_approval', lastActivity: 0}],
        messages: [{role: 'user', content: 'Write the text'}],
        status: 'awaiting_approval',
        errorMessage: '',
        approvalUrl: '/run',
        pendingApproval: {runUuid: 'run', turnDigest: 'digest', configLabel: 'Demo', unreadableReason: null, answers, calls},
        showTechnicalDetails: true,
    });
    if (open) {
        el.state = 'OPEN';
    }
    el.requestUpdate();
    await el.updateComplete;

    return el;
}

const boxes = (el) => [...el.shadowRoot.querySelectorAll('.approval-card .approval-text-value')];

/** The source text of a label, from the language file the browser's labels come from. */
function sourceOf(key) {
    const file = readFileSync(new URL('../../Resources/Private/Language/locallang_chat.xlf', import.meta.url), 'utf8');
    const xml = new DOMParser().parseFromString(file, 'application/xml');

    return [...xml.getElementsByTagName('trans-unit')].find((unit) => unit.getAttribute('id') === key)?.getElementsByTagName('source')[0].textContent;
}

describe.each(SURFACES)('the whole new text, $name', (surface) => {
    beforeEach(() => {
        document.body.replaceChildren();
        globalThis.TYPO3 = {lang: {
            'chat.approvalFullText': sourceOf('chat.approvalFullText'),
            'chat.approvalFurtherText': sourceOf('chat.approvalFurtherText'),
            'chat.approvalFurtherValues': sourceOf('chat.approvalFurtherValues'),
            'chat.approvalTextLength': sourceOf('chat.approvalTextLength'),
            'chat.proposalEmpty': sourceOf('chat.proposalEmpty'),
        }};
    });

    afterEach(() => {
        delete globalThis.TYPO3;
    });

    test.each(['plain', 'process'])('a long text is complete, with its line breaks and its markup as text (%s card)', async (answers) => {
        const el = await render(surface, [call()], answers);

        expect(boxes(el)).toHaveLength(1);
        expect(boxes(el)[0].textContent).toBe(LONG);
        expect(boxes(el)[0].querySelector('*')).toBeNull();
        expect(boxes(el)[0].closest('details')).toBeNull();
    });

    test('the preview lines stay as they are, above the text', async () => {
        const el = await render(surface, [call()]);
        const lines = [...el.shadowRoot.querySelectorAll('.approval-preview li')];

        expect(lines.map((li) => li.textContent)).toEqual(['Header: “Short”', CUT]);
        expect(lines[1].compareDocumentPosition(boxes(el)[0]) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    });

    test('a change whose lines hold every text has no box', async () => {
        const el = await render(surface, [call({previewLines: ['Header: “Short”'], fullTexts: []})]);

        expect(boxes(el)).toEqual([]);
        expect(el.shadowRoot.querySelector('.approval-card').textContent.split('Header: “Short”')).toHaveLength(2);
    });

    test('a card from a server that sends no texts stays as it is', async () => {
        const el = await render(surface, [call({fullTexts: undefined})]);

        expect(boxes(el)).toEqual([]);
        expect(el.shadowRoot.querySelectorAll('.approval-preview li')).toHaveLength(2);
    });

    test('each step of a card with several shows its own texts', async () => {
        const el = await render(surface, [
            call({fullTexts: [{label: 'Title', text: 'one'}, {label: 'Description', text: 'two'}]}),
            call({fullTexts: []}),
            call({fullTexts: [{label: 'Text', text: 'three'}]}),
        ]);
        const perCall = [...el.shadowRoot.querySelectorAll('.approval-call')]
            .map((step) => [...step.querySelectorAll('.approval-text-value')].map((box) => box.textContent));

        expect(perCall).toEqual([['one', 'two'], [], ['three']]);
    });

    test('the keyboard reaches each box, and its name says which field it is', async () => {
        const el = await render(surface, [call({fullTexts: [{label: 'Title', text: LONG}, {label: 'Description', text: LONG}]})]);

        expect(boxes(el).map((box) => box.tabIndex)).toEqual([0, 0]);
        expect(boxes(el).map((box) => box.getAttribute('role'))).toEqual(['group', 'group']);
        expect(boxes(el).map((box) => box.getAttribute('aria-label'))).toEqual([`New text: Title (characters: ${LENGTH})`, `New text: Description (characters: ${LENGTH})`]);
        expect([...el.shadowRoot.querySelectorAll('.approval-text-label')].map((p) => p.textContent)).toEqual([`New text: Title (characters: ${LENGTH})`, `New text: Description (characters: ${LENGTH})`]);
    });

    test.each([true, false])('a text whose field is not known has the same box under a neutral name (administrator: %s)', async (administrator) => {
        const el = await render(surface, [call({previewLines: [], fullTexts: [{label: 'Title', text: 'one'}, {label: '', text: LONG}]})]);
        el.chat.showTechnicalDetails = administrator;
        el.requestUpdate();
        await el.updateComplete;

        expect(boxes(el).map((box) => box.textContent)).toEqual(['one', LONG]);
        expect(boxes(el).map((box) => box.tabIndex)).toEqual([0, 0]);
        expect(boxes(el).map((box) => box.getAttribute('aria-label'))).toEqual(['New text: Title (characters: 3)', `New text: further text (characters: ${LENGTH})`]);
        expect([...el.shadowRoot.querySelectorAll('.approval-text-label')].map((p) => p.textContent)).toEqual(['New text: Title (characters: 3)', `New text: further text (characters: ${LENGTH})`]);
    });

    test('several texts whose field is not known are numbered, so their names differ', async () => {
        const el = await render(surface, [call({fullTexts: [{label: '', text: 'one'}, {label: 'Title', text: 'two'}, {label: '', text: 'three'}]})]);

        expect(boxes(el).map((box) => box.getAttribute('aria-label'))).toEqual([
            'New text: further text 1 (characters: 3)', 'New text: Title (characters: 3)', 'New text: further text 2 (characters: 5)',
        ]);
    });

    // Where the system hides scroll bars, nothing else says that a text goes on below the edge of its box.
    test('the name of a box says how many characters its text has, as a reader counts them', async () => {
        const text = `Yes${'\n'.repeat(40)}😀`;
        const el = await render(surface, [call({fullTexts: [{label: 'Title', text}]})]);

        expect(el.shadowRoot.querySelector('.approval-text-label').textContent).toBe('New text: Title (characters: 44)');
    });

    test('the values without a line stand in one box after the texts', async () => {
        const furtherValues = [{label: 'Items 16 / Rank', text: '3'}, {label: 'Items 16 / Answer', text: ''}, {label: 'Layout', text: '<b>2</b>'}];
        const el = await render(surface, [call({fullTexts: [{label: 'Title', text: 'one'}], furtherValues})]);

        expect(boxes(el).map((box) => box.getAttribute('aria-label'))).toEqual(['New text: Title (characters: 3)', 'Further new values (3)']);
        expect(boxes(el)[1].textContent).toBe(`Items 16 / Rank: 3\nItems 16 / Answer: ${sourceOf('chat.proposalEmpty')}\nLayout: <b>2</b>`);
        expect(boxes(el)[1].tabIndex).toBe(0);
    });

    /**
     * With a long text the card is higher than half the column, which is as
     * far as the chat scrolls on its own. Its buttons must not end up out of
     * sight for a reader who followed the end of the chat.
     */
    test.each([
        ['who followed the end of the chat sees the buttons of a card that arrives', true, {pendingApproval: {answers: 'plain', calls: [call()]}}, true],
        ['who scrolled up stays where they are', false, {pendingApproval: {answers: 'plain', calls: [call()]}}, false],
        ['who followed the end of the chat is not moved to the end of an answer', true, {status: 'idle', messages: [{role: 'assistant', content: 'Done'}], totalCount: 2}, false],
    ])('a reader %s', async (_label, atBottom, answer, forced) => {
        const el = await render(surface, []);
        Object.assign(el.chat, {status: 'processing', pendingApproval: null});
        el.chat._api.getMessages = jest.fn().mockResolvedValue({status: 'awaiting_approval', messages: [], totalCount: 1, ...answer});
        el.isAtBottom = () => atBottom;
        el.onScrollToBottom = jest.fn();

        await el.chat.pollMessages();

        expect(el.onScrollToBottom.mock.calls).toEqual([[forced]]);
    });

    test('the component carries the styles of the box', async () => {
        const el = await render(surface, [call()]);

        expect([el.constructor.styles].flat(Infinity)).toContain(chatFullTextStyles);
    });

    test('axe finds nothing on the card', async () => {
        const el = await render(surface, [call(), call({fullTexts: [{label: '', text: LONG}, {label: '', text: LONG}]})]);
        // jsdom lays nothing out, so axe cannot judge colours or scrolling there.
        const result = await axe.run(el.shadowRoot.querySelector('.approval-frame'), {
            rules: {'color-contrast': {enabled: false}},
        });

        expect(result.violations.map((violation) => `${violation.id}: ${violation.nodes.map((node) => node.html).join(' ')}`)).toEqual([]);
        expect(result.passes.map((pass) => pass.id)).toContain('aria-allowed-attr');
    });
});

// jsdom lays nothing out either: the rules the box depends on.
describe('the box of a long text', () => {
    const rule = (selector) => chatFullTextStyles.cssText.split('}').find((part) => part.trim().startsWith(`${selector} {`)) ?? '';

    test('has a limited height, scrolls, keeps line breaks and breaks long words', () => {
        const box = rule('.approval-text-value');

        expect(box).toMatch(/max-height:/);
        expect(box).toMatch(/overflow: auto/);
        expect(box).toMatch(/white-space: pre-wrap/);
        expect(box).toMatch(/overflow-wrap: anywhere/);
    });

    test('shows the keyboard focus', () => {
        expect(rule('.approval-text-value:focus-visible')).toMatch(/outline: 2px solid var\(--nr-chat-focus-ring\)/);
    });
});
