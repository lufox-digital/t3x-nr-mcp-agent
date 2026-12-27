// SPDX-License-Identifier: GPL-2.0-or-later
// SPDX-FileCopyrightText: Lufox Digital GmbH

/**
 * The notice beside an attached image: the original file goes to the AI
 * provider, including the data embedded in it. It appears with the image,
 * before the message is sent, on both surfaces and for each way the chat
 * takes a file (upload, choice from the file list).
 */

import {describe, test, expect, beforeEach, afterEach, jest} from '@jest/globals';

const SURFACES = [
    {name: 'chat-app (full page)', module: '../../Resources/Public/JavaScript/chat-app.js', tag: 'nr-chat-app', open: false},
    {name: 'ai-chat-panel (popup)', module: '../../Resources/Public/JavaScript/ai-chat-panel.js', tag: 'ai-chat-panel', open: true},
];

const LABEL = 'attachment.originalImageNotice';
const PHOTO = {fileUid: 7, name: 'photo.jpg', mimeType: 'image/jpeg', size: 10, imageWithheld: false};
const PDF = {fileUid: 8, name: 'report.pdf', mimeType: 'application/pdf', size: 10, imageWithheld: false};

async function render(modulePath, tag, open) {
    await import(modulePath);
    const el = document.createElement(tag);
    document.body.append(el);
    Object.assign(el.chat, {
        activeUid: 1,
        available: true,
        loading: false,
        issues: [],
        conversations: [{uid: 1, title: 'Photo', status: 'idle', messageCount: 1, pinned: false}],
        messages: [{role: 'user', content: 'Hello'}],
        status: 'idle',
        errorMessage: '',
        visionSupported: true,
        maxFileSize: 1024,
        supportedFormats: ['jpg', 'png', 'pdf', 'txt'],
    });
    el.chat.syncPageWatch = jest.fn();
    el.chat.startPollingIfNeeded = jest.fn();
    if (open) el.state = 'OPEN';
    el.requestUpdate();
    await el.updateComplete;
    return el;
}

/** Attaches a file as the file input does; `stored` is the answer of the upload endpoint. */
async function upload(el, stored) {
    el.chat._api.uploadFile = jest.fn().mockResolvedValue(stored);
    await el.chat.handleFileUpload({size: 10, name: stored.name});
    await el.updateComplete;
}

const region = (el) => el.shadowRoot.querySelector('.image-notice-region');
const occurrences = (el) => el.shadowRoot.textContent.split(LABEL).length - 1;

beforeEach(() => {
    document.body.replaceChildren();
});

afterEach(() => {
    document.body.replaceChildren();
});

describe.each(SURFACES)('$name notice beside an attached image', ({module: modulePath, tag, open}) => {
    test('an uploaded image shows the notice once, between its badge and the input', async () => {
        const el = await render(modulePath, tag, open);
        await upload(el, PHOTO);

        expect(occurrences(el)).toBe(1);
        expect(region(el).textContent).toContain(LABEL);
        const order = [...el.shadowRoot.querySelectorAll('.file-badge, .image-notice-region, textarea')];
        expect(order.map((node) => node.className || node.localName)).toEqual(['file-badge', 'image-notice-region', 'textarea']);
    });

    test('an image chosen from the file list shows the notice', async () => {
        const el = await render(modulePath, tag, open);
        el.chat._api.getFileInfo = jest.fn().mockResolvedValue(PHOTO);
        await el.chat._onFalFileSelected(7);
        await el.updateComplete;

        expect(occurrences(el)).toBe(1);
    });

    test('an image from the file list that the privacy setting keeps back shows no notice', async () => {
        const el = await render(modulePath, tag, open);
        el.chat._api.getFileInfo = jest.fn().mockResolvedValue({...PHOTO, imageWithheld: true});
        await el.chat._onFalFileSelected(7);
        await el.updateComplete;

        expect(el.shadowRoot.querySelector('.file-badge').textContent).toContain('photo.jpg');
        expect(region(el).textContent).toBe('');
    });

    test('a document shows no notice', async () => {
        const el = await render(modulePath, tag, open);
        await upload(el, PDF);

        expect(el.shadowRoot.querySelector('.file-badge').textContent).toContain('report.pdf');
        expect(region(el).textContent).toBe('');
    });

    test('an image the privacy setting keeps back shows no notice', async () => {
        const el = await render(modulePath, tag, open);
        await upload(el, {...PHOTO, imageWithheld: true});

        expect(el.shadowRoot.querySelector('.file-badge').textContent).toContain('photo.jpg');
        expect(region(el).textContent).toBe('');
    });

    test('the status region is there before the image, so its text is announced, and the focus stays', async () => {
        const el = await render(modulePath, tag, open);
        const before = region(el);
        expect(before.getAttribute('role')).toBe('status');
        expect(before.textContent).toBe('');

        const input = el.shadowRoot.querySelector('textarea');
        input.focus();
        await upload(el, PHOTO);

        expect(region(el)).toBe(before);
        expect(before.textContent).toContain(LABEL);
        expect(el.shadowRoot.activeElement).toBe(input);
        expect(before.querySelector('a, button, [tabindex], [title]')).toBeNull();
    });

    test('the notice goes when the image is removed and when the message is sent', async () => {
        const el = await render(modulePath, tag, open);
        await upload(el, PHOTO);
        el.shadowRoot.querySelector('.file-badge .remove').click();
        await el.updateComplete;
        expect(region(el).textContent).toBe('');

        await upload(el, PHOTO);
        expect(occurrences(el)).toBe(1);
        el.chat._api.sendMessage = jest.fn().mockResolvedValue({status: 'processing'});
        await el.chat.handleSend('What is in this image?');
        await el.updateComplete;

        expect(el.chat._api.sendMessage).toHaveBeenCalledWith(1, 'What is in this image?', 7, expect.any(Object));
        expect(occurrences(el)).toBe(0);
    });
});
