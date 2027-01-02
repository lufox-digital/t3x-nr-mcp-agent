// SPDX-License-Identifier: GPL-2.0-or-later
// SPDX-FileCopyrightText: Lufox Digital GmbH

/**
 * A run nr-llm ended because the request is too long for the model: the
 * transcript says so in the reader's language and offers no "Weiter", which
 * would be too long as well.
 */

import {describe, test, expect, beforeEach, afterEach, jest} from '@jest/globals';
import {readFileSync} from 'node:fs';
import {join} from 'node:path';

const LANGUAGE_DIR = join(import.meta.dirname, '../../Resources/Private/Language');

const SURFACES = [
    {name: 'chat-app (full page)', module: '../../Resources/Public/JavaScript/chat-app.js', tag: 'nr-chat-app', open: false},
    {name: 'ai-chat-panel (popup)', module: '../../Resources/Public/JavaScript/ai-chat-panel.js', tag: 'ai-chat-panel', open: true},
];

const STORED = '[The run stopped because the request is too long for the model.]';
const STOPPED = {role: 'assistant', content: STORED, notice: 'contextLimit'};

/** The labels a backend in this language hands to lll(). */
function labels(file, element) {
    const xml = readFileSync(join(LANGUAGE_DIR, file), 'utf8');
    const texts = {};
    for (const unit of xml.matchAll(/<trans-unit id="([^"]+)"[^>]*>([\s\S]*?)<\/trans-unit>/g)) {
        texts[unit[1]] = unit[2].match(new RegExp('<' + element + '>([\\s\\S]*?)</' + element + '>'))?.[1];
    }
    return texts;
}

async function render(modulePath, tag, open, message) {
    await import(modulePath);
    const el = document.createElement(tag);
    document.body.append(el);
    Object.assign(el.chat, {
        activeUid: 1,
        available: true,
        loading: false,
        issues: [],
        conversations: [{uid: 1, title: 'SEO', status: 'idle', messageCount: 2, pinned: false}],
        messages: [{role: 'user', content: 'Diese Seite prüfen'}, message],
        status: 'idle',
        errorMessage: '',
        skill: {identifier: '3:seo-optimieren', name: 'SEO optimieren'},
        tour: {pageUid: 10005, languageUid: 0, pageTitle: 'Start', languageName: 'Deutsch'},
        tourStart: null,
        guided: {progress: {label: 'Start · Deutsch', current: 0, total: 2, completed: false}, highlight: null},
        backendPage: {pageId: 10005},
    });
    el.chat.syncPageWatch = jest.fn();
    el.chat._api.sendMessage = jest.fn();
    el.chat.startPollingIfNeeded = jest.fn();
    if (open) el.state = 'OPEN';
    el.requestUpdate();
    await el.updateComplete;
    return el;
}

describe.each(SURFACES)('$name request too long for the model', ({module: modulePath, tag, open}) => {
    let before;

    beforeEach(() => {
        before = globalThis.TYPO3;
        document.body.replaceChildren();
    });

    afterEach(() => {
        globalThis.TYPO3 = before;
    });

    test.each([
        ['English', 'locallang_chat.xlf', 'source', 'The assistant could not answer: the request is too long for the AI model. Send a shorter message or a smaller file, or start a new chat.'],
        ['German', 'de.locallang_chat.xlf', 'target', 'Der Assistent konnte nicht antworten: Die Anfrage ist zu lang für das KI-Modell. Schick eine kürzere Nachricht oder eine kleinere Datei, oder starte einen neuen Chat.'],
    ])('says so in %s', async (language, file, element, line) => {
        globalThis.TYPO3 = {...before, lang: labels(file, element)};
        const el = await render(modulePath, tag, open, STOPPED);

        expect(el.shadowRoot.textContent).toContain(line);
        expect(el.shadowRoot.textContent).not.toContain(STORED);
    });

    test('a running process offers no "Weiter" beneath it', async () => {
        const el = await render(modulePath, tag, open, STOPPED);

        expect(el.shadowRoot.querySelector('[data-action="continue-tour"]')).toBeNull();
        await el.chat.continueTour();
        expect(el.chat._api.sendMessage).not.toHaveBeenCalled();
    });

    test('the export shows the line the reader saw', async () => {
        const el = await render(modulePath, tag, open, STOPPED);

        el.chat.messagesUid = 1;
        const markdown = el.chat.buildMarkdownExport();
        expect(markdown).toContain('chat.contextLimit');
        expect(markdown).not.toContain(STORED);
    });
});
