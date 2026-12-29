// SPDX-License-Identifier: GPL-2.0-or-later
// SPDX-FileCopyrightText: Lufox Digital GmbH

import { Locator, Page } from '@playwright/test';
import { test, expect, waitForBackend } from '../fixtures/backend';
import { fileURLToPath } from 'node:url';

const TYPO3_USER = process.env.TYPO3_ADMIN_USER || 'admin';
const TYPO3_PASSWORD = process.env.TYPO3_ADMIN_PASSWORD || 'Joh316!!';

const fixture = (path: string): string => fileURLToPath(new URL(`../../../../Tests/${path}`, import.meta.url));
const IMAGE = fixture('Functional/Fixtures/Frontend/pattern.png');
const PDF = fixture('Fixtures/Documents/sample.pdf');

/** Opens the chat panel with a new conversation, whose input takes a file. */
async function openChat(page: Page): Promise<Locator> {
    await page.goto('/typo3/');
    await page.getByLabel('Username').fill(TYPO3_USER);
    await page.getByLabel('Password').fill(TYPO3_PASSWORD);
    await page.getByRole('button', { name: /log.?in/i }).click();
    await waitForBackend(page);
    await page.waitForFunction(() => (document.querySelector('ai-chat-panel') as any)?.chat.loading === false, null, { timeout: 10000 });
    await page.locator('.ai-chat-toolbar-btn').click();

    const panel = page.locator('ai-chat-panel');
    await expect(panel).toHaveAttribute('state', 'expanded');
    await panel.getByRole('button', { name: 'New chat' }).first().click();
    await expect(panel.locator('textarea')).toBeVisible();
    return panel;
}

/** Uploads a file through the attachment menu and waits for its badge. */
async function attach(page: Page, panel: Locator, file: string, name: RegExp): Promise<void> {
    await panel.getByRole('button', { name: 'Attach file' }).click();
    const chooser = page.waitForEvent('filechooser');
    await panel.getByRole('menuitem', { name: 'Upload file' }).click();
    await (await chooser).setFiles(file);
    await expect(panel.locator('.file-badge')).toContainText(name);
}

// The provider of the seeded Task sees images, so the chat takes one; no
// message is sent.
test.describe('Notice beside an attached image', () => {

    test('an image shows that the original file goes to the AI provider, until it is removed', async ({ page }) => {
        const panel = await openChat(page);
        const notice = panel.getByRole('status').filter({ hasText: 'The original file goes to the AI provider' });
        await expect(notice).toHaveCount(0);

        await attach(page, panel, IMAGE, /pattern.*\.png/);
        await expect(notice).toHaveCount(1);
        await expect(notice).toBeInViewport({ ratio: 1 });

        await panel.locator('.file-badge .remove').click();
        await expect(notice).toHaveCount(0);
    });

    test('an image that TYPO3 already has can be attached from the file list', async ({ page }) => {
        const panel = await openChat(page);
        await attach(page, panel, IMAGE, /pattern.*\.png/);
        const fileUid = await panel.evaluate((element) => (element as any).chat.pendingFile.fileUid);
        await panel.locator('.file-badge .remove').click();
        await expect(panel.locator('.file-badge')).toHaveCount(0);

        await panel.getByRole('button', { name: 'Attach file' }).click();
        await panel.getByRole('menuitem', { name: 'From file list' }).click();
        const list = page.locator('body > [aria-modal="true"] iframe.t3js-modal-iframe');
        const offered = new URL(await list.getAttribute('src') ?? '', page.url()).searchParams.get('bparams') ?? '';
        expect(offered.split('|').pop()?.split(',')).toContain('png');

        // What the list posts for a selected file.
        await page.evaluate((uid) => {
            globalThis.dispatchEvent(new MessageEvent('message', {
                origin: globalThis.location.origin,
                data: { actionName: 'typo3:elementBrowser:elementAdded', fieldName: 'nr_mcp_agent_fal_picker', value: String(uid) },
            }));
        }, fileUid);

        await expect(panel.locator('.file-badge')).toContainText(/pattern.*\.png/);
        await expect(panel.getByRole('status').filter({ hasText: 'The original file goes to the AI provider' })).toHaveCount(1);
    });

    test('a PDF shows no notice', async ({ page }) => {
        const panel = await openChat(page);
        await attach(page, panel, PDF, /sample.*\.pdf/);

        await expect(panel.locator('.image-notice-region')).toBeEmpty();
    });
});
