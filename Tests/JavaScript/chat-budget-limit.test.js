// SPDX-License-Identifier: GPL-2.0-or-later
// SPDX-FileCopyrightText: Lufox Digital GmbH

/**
 * A run stopped because a request, token or cost limit of nr-llm is reached:
 * the transcript says so in the reader's language, names the limit where the
 * server names one, and offers no "Weiter", which would be denied as well.
 */

import {describe, test, expect, beforeEach, afterEach, jest} from '@jest/globals';
import {readFileSync} from 'node:fs';
import {join} from 'node:path';

const LANGUAGE_DIR = join(import.meta.dirname, '../../Resources/Private/Language');

const SURFACES = [
    {name: 'chat-app (full page)', module: '../../Resources/Public/JavaScript/chat-app.js', tag: 'nr-chat-app', open: false},
    {name: 'ai-chat-panel (popup)', module: '../../Resources/Public/JavaScript/ai-chat-panel.js', tag: 'ai-chat-panel', open: true},
];

const STORED = '[The run stopped because an AI budget limit is reached.]';

/** The labels a backend in this language hands to lll(). */
function labels(file, element) {
    const xml = readFileSync(join(LANGUAGE_DIR, file), 'utf8');
    const texts = {};
    for (const unit of xml.matchAll(/<trans-unit id="([^"]+)"[^>]*>([\s\S]*?)<\/trans-unit>/g)) {
        texts[unit[1]] = unit[2].match(new RegExp('<' + element + '>([\\s\\S]*?)</' + element + '>'))?.[1];
    }
    return texts;
}

function stopped(noticeArgs) {
    return {role: 'assistant', content: STORED, notice: 'budgetLimit', ...(noticeArgs ? {noticeArgs} : {})};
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

const LANGUAGES = [
    {
        language: 'English', file: 'locallang_chat.xlf', element: 'source',
        unnamed: 'The assistant stopped before it finished: an AI budget limit is reached. It did nothing after that. What was saved before stays saved. Please contact your administrator.',
        named: 'The assistant stopped before it finished: an AI budget limit is reached (%s). It did nothing after that. What was saved before stays saved. Please contact your administrator.',
        limits: {
            daily_requests: 'your requests per day',
            daily_tokens: 'your tokens per day',
            daily_cost: 'your cost per day',
            monthly_requests: 'your requests per month',
            monthly_tokens: 'your tokens per month',
            monthly_cost: 'your cost per month',
            configuration_daily_requests: 'requests of all users per day with this AI configuration',
            configuration_daily_tokens: 'tokens of all users per day with this AI configuration',
            configuration_daily_cost: 'cost of all users per day with this AI configuration',
        },
    },
    {
        language: 'German', file: 'de.locallang_chat.xlf', element: 'target',
        unnamed: 'Der Assistent hat angehalten, bevor er fertig war: Ein Limit des KI-Budgets ist erreicht. Danach hat er nichts mehr getan. Was vorher gespeichert wurde, bleibt gespeichert. Bitte kontaktiere deinen Administrator.',
        named: 'Der Assistent hat angehalten, bevor er fertig war: Ein Limit des KI-Budgets ist erreicht (%s). Danach hat er nichts mehr getan. Was vorher gespeichert wurde, bleibt gespeichert. Bitte kontaktiere deinen Administrator.',
        limits: {
            daily_requests: 'deine Anfragen pro Tag',
            daily_tokens: 'deine Tokens pro Tag',
            daily_cost: 'deine Kosten pro Tag',
            monthly_requests: 'deine Anfragen pro Monat',
            monthly_tokens: 'deine Tokens pro Monat',
            monthly_cost: 'deine Kosten pro Monat',
            configuration_daily_requests: 'Anfragen aller Nutzer pro Tag mit dieser KI-Konfiguration',
            configuration_daily_tokens: 'Tokens aller Nutzer pro Tag mit dieser KI-Konfiguration',
            configuration_daily_cost: 'Kosten aller Nutzer pro Tag mit dieser KI-Konfiguration',
        },
    },
];

describe.each(SURFACES)('$name run stopped by a budget limit', ({module: modulePath, tag, open}) => {
    let before;

    beforeEach(() => {
        before = globalThis.TYPO3;
        document.body.replaceChildren();
    });

    afterEach(() => {
        globalThis.TYPO3 = before;
    });

    describe.each(LANGUAGES)('$language', ({file, element, unnamed, named, limits}) => {
        beforeEach(() => {
            globalThis.TYPO3 = {...before, lang: labels(file, element)};
        });

        test.each(Object.entries(limits))('names the limit %s', async (limit, name) => {
            const el = await render(modulePath, tag, open, stopped([limit]));

            expect(el.shadowRoot.textContent).toContain(named.replace('%s', name));
            expect(el.shadowRoot.textContent).not.toContain(STORED);
        });

        // No limit from the server, one this version does not know, and a
        // name every object has: none of them is guessed at or shown raw.
        test.each([[undefined], [['some_future_limit']], [['toString']]])('names no limit for %j', async (noticeArgs) => {
            const el = await render(modulePath, tag, open, stopped(noticeArgs));

            expect(el.shadowRoot.textContent).toContain(unnamed);
            expect(el.shadowRoot.textContent).not.toContain(STORED);
        });
    });

    test('a running process offers no "Weiter" beneath it', async () => {
        const el = await render(modulePath, tag, open, stopped(['daily_cost']));

        expect(el.shadowRoot.querySelector('[data-action="continue-tour"]')).toBeNull();
        await el.chat.continueTour();
        expect(el.chat._api.sendMessage).not.toHaveBeenCalled();
    });

    test('the export shows the line the reader saw', async () => {
        const el = await render(modulePath, tag, open, stopped());

        el.chat.messagesUid = 1;
        const markdown = el.chat.buildMarkdownExport();
        expect(markdown).toContain('chat.budgetLimit');
        expect(markdown).not.toContain(STORED);
    });
});
