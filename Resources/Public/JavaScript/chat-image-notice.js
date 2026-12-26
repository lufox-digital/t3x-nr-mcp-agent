// SPDX-License-Identifier: GPL-2.0-or-later
// SPDX-FileCopyrightText: Lufox Digital GmbH

import {html, css, nothing} from 'lit';
import {lll} from '@typo3/core/lit-helper.js';
import {ICON_INFO} from '@netresearch/nr-mcp-agent/icons.js';

/**
 * The notice beside an attached image: the original file goes to the AI
 * provider, including the data embedded in it.
 *
 * Shared by the full-page module and the panel, like chat-context-chips.js,
 * so the two cannot drift. Both render it between the file badge and the
 * input, from the pending file alone: it holds for each way a file gets
 * there. The chat takes one file per message, so there is one notice.
 */

export const imageNoticeStyles = css`
    /* In a panel too low for everything the notice scrolls; the input stays whole. */
    .image-notice-region {
        min-height: 0;
        overflow-y: auto;
    }
    .image-notice {
        display: flex;
        align-items: flex-start;
        gap: 6px;
        margin: 4px 12px;
        padding: 6px 8px;
        border-radius: 6px;
        background: var(--nr-chat-info-bg);
        color: var(--nr-chat-info-text);
        font-size: 12px;
        line-height: 1.4;
    }
    .image-notice svg {
        flex: none;
        margin-top: 1px;
    }
    .image-notice span {
        min-width: 0;
        overflow-wrap: anywhere;
    }
`;

/**
 * A status region that is always present, so a screen reader announces the
 * notice when an image is attached, without moving the focus. It stays empty
 * for a document and for an image the privacy setting "Image analysis" keeps
 * back (`imageWithheld`), which is not sent. The field states the setting at
 * the time of the upload; the server checks the setting again when it sends.
 */
export function renderImageNotice(chat) {
    const file = chat.pendingFile;
    const sent = file?.mimeType?.startsWith('image/') && !file.imageWithheld;

    return html`<div class="image-notice-region" role="status">${sent
        ? html`<p class="image-notice">${ICON_INFO()}<span>${lll('attachment.originalImageNotice')}</span></p>`
        : nothing}</div>`;
}
