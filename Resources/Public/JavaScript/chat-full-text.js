// SPDX-License-Identifier: GPL-2.0-or-later
// SPDX-FileCopyrightText: Lufox Digital GmbH

import {html, css} from 'lit';
import {lll} from '@typo3/core/lit-helper.js';

/**
 * The whole new text of each field an approval card changes, below nr-llm's
 * preview lines, which hold at most 120 characters of a value. The server
 * sends only the texts the lines do not hold (ApprovalFullTexts). The short
 * values without a line stand in one box at the end.
 *
 * The text is raw model-chosen text. It is only ever bound as text, so markup
 * in it is shown, never interpreted.
 *
 * The box scrolls by itself and is a stop of the tab key, so the keyboard can
 * scroll it. Its height also follows the window: at 200 percent zoom it stays
 * a part of the screen. Its name says how much it holds, because a system can
 * hide the scroll bar.
 */

export const chatFullTextStyles = css`
    .approval-text { margin-top: 8px; }
    .approval-text-label { margin: 0 0 2px; font-weight: 600; overflow-wrap: anywhere; }
    .approval-text-value {
        box-sizing: border-box;
        max-height: min(12em, 40vh);
        overflow: auto;
        padding: 6px 8px;
        border: 1px solid var(--nr-chat-border);
        border-radius: 4px;
        background: var(--nr-chat-surface);
        color: var(--nr-chat-text);
        white-space: pre-wrap;
        overflow-wrap: anywhere;
    }
    .approval-text-value:focus-visible { outline: 2px solid var(--nr-chat-focus-ring); outline-offset: 1px; }
`;

function renderBox(name, text) {
    return html`
        <div class="approval-text">
            <p class="approval-text-label">${name}</p>
            <div class="approval-text-value" role="group" tabindex="0" aria-label=${name}>${text}</div>
        </div>
    `;
}

/**
 * @param {{fullTexts?: {label: string, text: string}[], furtherValues?: {label: string, text: string}[]}} call one
 *     call of the card; the label of a text is '' where the call does not say which field the text belongs to
 */
export function renderFullTexts(call) {
    const texts = call.fullTexts ?? [];
    const further = texts.filter(({label}) => label === '');

    const values = (call.furtherValues ?? []).map(({label, text}) => `${label}: ${text === '' ? lll('chat.proposalEmpty') : text}`);

    const boxes = texts.map((entry) => {
        // Several of them are numbered, so that each box has a name of its own.
        const number = further.length > 1 ? ` ${further.indexOf(entry) + 1}` : '';
        const name = lll('chat.approvalFullText', entry.label || `${lll('chat.approvalFurtherText')}${number}`);

        return renderBox(`${name} (${lll('chat.approvalTextLength', [...entry.text].length)})`, entry.text);
    });

    return values.length > 0 ? [...boxes, renderBox(`${lll('chat.approvalFurtherValues')} (${values.length})`, values.join('\n'))] : boxes;
}
