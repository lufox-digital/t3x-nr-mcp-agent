// SPDX-License-Identifier: GPL-2.0-or-later
// SPDX-FileCopyrightText: Lufox Digital GmbH

/**
 * What the floating panel's resize grip tells assistive technology: a
 * focusable separator has to state its value, and the value has to follow the
 * keys and the pointer.
 */

import {describe, test, expect, beforeAll, beforeEach} from '@jest/globals';
import axe from 'axe-core';

const VIEWPORT = {width: 1440, height: 900};

let panel;

const grip = () => panel.shadowRoot.querySelector('.resize-grip');
const value = () => Object.fromEntries(['valuemin', 'valuenow', 'valuemax', 'valuetext'].map((name) => [name, grip().getAttribute(`aria-${name}`)]));

beforeAll(async () => {
    await import('../../Resources/Public/JavaScript/ai-chat-panel.js');

    Object.defineProperty(window, 'innerWidth', {value: VIEWPORT.width, configurable: true});
    Object.defineProperty(window, 'innerHeight', {value: VIEWPORT.height, configurable: true});

    panel = document.createElement('ai-chat-panel');
    document.body.append(panel);
});

beforeEach(async () => {
    Object.defineProperty(window, 'innerWidth', {value: VIEWPORT.width, configurable: true});
    Object.assign(panel, {state: 'expanded', _width: 480, _height: 350, _posX: 300, _posY: 200});
    await panel.updateComplete;
});

describe('the resize grip', () => {
    test('has every attribute axe requires of its role', async () => {
        const {violations, passes} = await axe.run(panel, {runOnly: ['aria-required-attr']});

        expect(violations.flatMap(({nodes}) => nodes.map(({html}) => html))).toEqual([]);
        // The rule has looked at the grip, not at an empty panel.
        expect(passes.flatMap(({nodes}) => nodes.map(({html}) => html)).join()).toContain('resize-grip');
    });

    test('is a focusable horizontal separator with the height as its value and both sizes in words', () => {
        expect(grip().getAttribute('role')).toBe('separator');
        expect(grip().getAttribute('aria-orientation')).toBe('horizontal');
        expect(grip().getAttribute('tabindex')).toBe('0');
        expect(value()).toEqual({valuemin: '120', valuenow: '350', valuemax: '900', valuetext: '480 × 350 px'});
    });

    test('the arrow keys change the size and the value with it', async () => {
        const press = async (key) => {
            grip().dispatchEvent(new KeyboardEvent('keydown', {key, bubbles: true}));
            await panel.updateComplete;
        };

        await press('ArrowUp');
        expect(panel.style.height).toBe('400px');
        expect(value()).toMatchObject({valuenow: '400', valuetext: '480 × 400 px'});

        await press('ArrowRight');
        expect(panel.style.width).toBe('530px');
        expect(value()).toMatchObject({valuenow: '400', valuetext: '530 × 400 px'});

        await press('ArrowDown');
        await press('ArrowLeft');
        expect(value()).toMatchObject({valuenow: '350', valuetext: '480 × 350 px'});
    });

    test('the value follows the pointer while it drags', async () => {
        // A window 390 px wide: the drag may pull the panel wider than it stays.
        Object.defineProperty(window, 'innerWidth', {value: 390, configurable: true});
        panel._posX = null;
        panel._height = 349;
        await panel.updateComplete;
        panel.getBoundingClientRect = () => ({left: 16, width: 358, height: 349});
        const handle = Object.assign(grip(), {setPointerCapture() {}});
        const at = async (type, clientX, clientY) => {
            handle.dispatchEvent(Object.assign(new Event(type), {button: 0, isPrimary: true, clientX, clientY}));
            await panel.updateComplete;
        };
        try {
            await at('pointerdown', 370, 500);
            await at('pointermove', 400, 560.4);
            expect(panel.style.width).toBe('374px');
            expect(value()).toMatchObject({valuenow: '409', valuetext: '374 × 409 px'});

            await at('pointermove', 400, 540);
            expect(value()).toMatchObject({valuenow: '389', valuetext: '374 × 389 px'});

            await at('pointerup', 400, 540);
            expect(panel.style.width).toBe('358px');
            expect(panel.style.height).toBe('389px');
            expect(value()).toMatchObject({valuenow: '389', valuetext: '358 × 389 px'});
        } finally {
            delete panel.getBoundingClientRect;
        }
    });

    test('the value stays within its limits when the window got lower than the panel', async () => {
        panel._height = 1000;
        await panel.updateComplete;

        expect(value()).toMatchObject({valuenow: '900', valuemax: '900'});
    });
});
