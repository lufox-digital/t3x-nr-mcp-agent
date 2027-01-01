// SPDX-License-Identifier: GPL-2.0-or-later
// SPDX-FileCopyrightText: Lufox Digital GmbH

/**
 * Positioning rules for the floating chat panel.
 *
 * The panel was clamped fully inside the viewport, so it could never be pushed
 * aside — whatever the user was reading, the panel sat on top of part of it and
 * the only escape was collapsing or closing it. These tests pin the rule that
 * replaces that: the panel may hang off an edge, as long as enough of it stays
 * reachable to drag it back.
 *
 * That "as long as" is the whole point, and it is why this is tested rather
 * than eyeballed. A clamp that is merely loosened lets the panel be lost off
 * screen with no way to recover it, which is a worse bug than the one being
 * fixed.
 */

import {describe, test, expect, beforeAll, afterEach} from '@jest/globals';

const VIEWPORT = {width: 1440, height: 900};

let panel;

beforeAll(async () => {
    await import('../../Resources/Public/JavaScript/ai-chat-panel.js');

    Object.defineProperty(window, 'innerWidth', {value: VIEWPORT.width, configurable: true});
    Object.defineProperty(window, 'innerHeight', {value: VIEWPORT.height, configurable: true});

    panel = document.createElement('ai-chat-panel');
    document.body.append(panel);
    await panel.updateComplete;
});

/** The margin that must stay on screen, mirrored from the component. */
const MIN_VISIBLE = 64;

describe('panel positioning', () => {
    test('can be pushed off the right edge, keeping a grab margin', () => {
        const {x} = panel._constrainPosition(VIEWPORT.width, 100);

        // The old rule capped x at viewport width minus the full panel width,
        // which is what kept it permanently in the way.
        expect(x).toBeGreaterThan(VIEWPORT.width - panel._width);
        expect(x).toBe(VIEWPORT.width - MIN_VISIBLE);
    });

    test('can be pushed off the left edge, keeping a grab margin', () => {
        const {x} = panel._constrainPosition(-5000, 100);

        expect(x).toBeLessThan(0);
        expect(x).toBe(MIN_VISIBLE - panel._width);
    });

    test('can be pushed off the bottom, keeping a grab margin', () => {
        const {y} = panel._constrainPosition(100, 99999);

        expect(y).toBe(VIEWPORT.height - MIN_VISIBLE);
    });

    test('never goes above the top edge', () => {
        const {y} = panel._constrainPosition(100, -300);

        // Dragging happens by the header. Let the header leave the top and the
        // panel becomes unreachable — the one direction that must stay closed.
        expect(y).toBe(0);
    });

    test('leaves a position inside the viewport untouched', () => {
        const {x, y} = panel._constrainPosition(300, 200);

        expect({x, y}).toEqual({x: 300, y: 200});
    });

    test('always leaves something grabbable, whatever is thrown at it', () => {
        const extremes = [-99999, -1, 0, 700, VIEWPORT.width, 99999];

        for (const x of extremes) {
            for (const y of extremes) {
                const pos = panel._constrainPosition(x, y);
                const visibleWidth = Math.min(pos.x + panel._width, VIEWPORT.width) - Math.max(pos.x, 0);
                const visibleHeight = Math.min(pos.y + panel._height, VIEWPORT.height) - Math.max(pos.y, 0);

                expect(visibleWidth).toBeGreaterThanOrEqual(MIN_VISIBLE);
                expect(visibleHeight).toBeGreaterThanOrEqual(MIN_VISIBLE);
            }
        }
    });
});

describe('in a window narrower than the chat', () => {
    afterEach(async () => {
        Object.defineProperty(window, 'innerWidth', {value: VIEWPORT.width, configurable: true});
        Object.assign(panel, {state: 'hidden', _posX: null, _posY: null});
        await panel.updateComplete;
    });

    test('the floating chat is as wide as the window allows, with its left edge in sight', async () => {
        Object.defineProperty(window, 'innerWidth', {value: 390, configurable: true});

        Object.assign(panel, {state: 'expanded', _posX: null, _posY: null});
        await panel.updateComplete;

        expect(panel.style.left).toBe('16px');
        expect(panel.style.width).toBe('358px');
    });

    test('pulling only its height leaves the width alone where the window is narrower than the smallest chat', async () => {
        Object.defineProperty(window, 'innerWidth', {value: 320, configurable: true});
        Object.assign(panel, {state: 'expanded', _posX: null, _posY: null});
        await panel.updateComplete;
        panel.getBoundingClientRect = () => ({left: 16, width: 288, height: 350});
        const grip = Object.assign(document.createElement('div'), {setPointerCapture() {}});
        const at = (type, clientY) => Object.assign(new Event(type), {button: 0, isPrimary: true, clientX: 300, clientY});
        grip.addEventListener('pointerdown', (e) => panel._onResizeStart(e));
        try {
            grip.dispatchEvent(at('pointerdown', 500));
            grip.dispatchEvent(at('pointermove', 460));
            expect(panel.style.width).toBe('288px');
            expect(panel.style.height).toBe('310px');

            grip.dispatchEvent(at('pointerup', 460));
            await panel.updateComplete;
            Object.defineProperty(window, 'innerWidth', {value: VIEWPORT.width, configurable: true});
            panel._applySize();
            expect(panel.style.width).toBe('480px');
            expect(panel.style.height).toBe('310px');
        } finally {
            delete panel.getBoundingClientRect;
            Object.assign(panel, {_resizing: false, _width: 480, _height: 350});
        }
    });

    test('the arrow keys start from the width in sight and never work backwards', async () => {
        Object.defineProperty(window, 'innerWidth', {value: 390, configurable: true});
        Object.assign(panel, {state: 'expanded', _posX: null, _posY: null});
        await panel.updateComplete;
        const press = async (key) => {
            panel.shadowRoot.querySelector('.resize-grip').dispatchEvent(new KeyboardEvent('keydown', {key, bubbles: true}));
            await panel.updateComplete;
        };
        try {
            await press('ArrowRight');
            expect(panel.style.width).toBe('358px');
            expect(panel._width).toBe(480);

            await press('ArrowLeft');
            expect(panel.style.width).toBe('320px');
        } finally {
            panel._width = 480;
        }
    });

    test('it has its own width again in a wider window', async () => {
        Object.defineProperty(window, 'innerWidth', {value: 390, configurable: true});
        Object.assign(panel, {state: 'expanded', _posX: null, _posY: null});
        await panel.updateComplete;

        Object.defineProperty(window, 'innerWidth', {value: VIEWPORT.width, configurable: true});
        panel._applySize();

        expect(panel.style.width).toBe('480px');
        expect(panel.style.left).toBe(VIEWPORT.width - 480 - 16 + 'px');
    });
});

describe('minimized', () => {
    /** Where the panel is drawn, from its inline styles. */
    const place = () => Object.fromEntries(['top', 'left', 'right', 'bottom', 'width', 'height'].map((name) => [name, panel.style[name]]));

    afterEach(async () => {
        Object.defineProperty(window, 'innerWidth', {value: VIEWPORT.width, configurable: true});
        Object.assign(panel, {state: 'hidden', _posX: null, _posY: null});
        await panel.updateComplete;
    });

    test('the floating panel goes to the bottom right corner, wherever it stood', async () => {
        Object.assign(panel, {state: 'expanded', _posX: 300, _posY: 200});
        await panel.updateComplete;

        panel.collapse();
        await panel.updateComplete;

        expect(place()).toEqual({top: '', left: '', right: '24px', bottom: '24px', width: '360px', height: '36px'});
    });

    test('it returns to where it stood', async () => {
        Object.assign(panel, {state: 'expanded', _posX: 300, _posY: 200});
        await panel.updateComplete;
        const before = place();

        panel.collapse();
        await panel.updateComplete;
        panel.expand();
        await panel.updateComplete;

        expect(place()).toEqual(before);
        expect(before).toMatchObject({top: '200px', left: '300px', right: '', bottom: ''});
    });

    test('with the keyboard: the focus goes to the button that opens the chat again, and back', async () => {
        Object.assign(panel, {state: 'expanded', _posX: 300, _posY: 200});
        await panel.updateComplete;
        const before = place();
        const button = (action) => panel.shadowRoot.querySelector(`[data-action="${action}"]`);
        button('minimize').focus();

        button('minimize').click();
        await panel.updateComplete;
        await Promise.resolve();

        expect(button('minimize')).toBeNull();
        expect(panel.shadowRoot.activeElement).toBe(button('reopen'));

        button('reopen').click();
        await panel.updateComplete;
        await Promise.resolve();

        expect(place()).toEqual(before);
        expect(button('reopen')).toBeNull();
        // No conversation is open, so there is no input to go to.
        expect(panel.shadowRoot.activeElement).toBe(button('minimize'));
    });

    test('made smaller and smaller with the keyboard, it is minimized and opens again at a usable height', async () => {
        Object.assign(panel, {state: 'expanded', _posX: 300, _posY: 200});
        await panel.updateComplete;
        const grip = panel.shadowRoot.querySelector('.resize-grip');
        grip.focus();

        for (let i = 0; i < 20 && panel.state === 'expanded'; i++) {
            grip.dispatchEvent(new KeyboardEvent('keydown', {key: 'ArrowDown', bubbles: true}));
        }
        await panel.updateComplete;
        await Promise.resolve();
        try {
            expect(panel.state).toBe('collapsed');
            expect(panel.shadowRoot.activeElement).toBe(panel.shadowRoot.querySelector('[data-action="reopen"]'));

            panel.expand();
            await panel.updateComplete;
            expect(Number.parseFloat(panel.style.height)).toBeGreaterThanOrEqual(120);
        } finally {
            panel._height = 350;
        }
    });

    test('a height too small to use, stored earlier, is not taken over', () => {
        localStorage.setItem('ai-chat-panel', JSON.stringify({state: 'collapsed', height: 36, width: 480}));
        panel._height = 350;
        try {
            panel._restoreState();
            expect(panel._height).toBe(350);
        } finally {
            localStorage.clear();
            panel._height = 350;
        }
    });

    test('Escape pressed elsewhere minimizes the chat and leaves the focus where it is', async () => {
        const field = document.body.appendChild(document.createElement('input'));
        try {
            Object.assign(panel, {state: 'expanded'});
            await panel.updateComplete;
            field.focus();

            field.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
            await panel.updateComplete;
            await Promise.resolve();

            expect(panel.state).toBe('collapsed');
            expect(document.activeElement).toBe(field);
        } finally {
            field.remove();
        }
    });

    test('in the dashboard it leaves the corner to the button that adds a widget', async () => {
        const router = document.createElement('typo3-backend-module-router');
        router.setAttribute('module', 'dashboard');
        document.body.append(router);
        try {
            panel.collapse();
            await panel.updateComplete;
            expect(place()).toMatchObject({right: '88px', bottom: '24px', width: '360px'});

            Object.defineProperty(window, 'innerWidth', {value: 390, configurable: true});
            panel._applySize();
            expect(place()).toMatchObject({right: '88px', width: '278px'});

            // A link inside the module or "Back" changes only the iframe: the
            // event names the module, the router keeps the old one.
            document.dispatchEvent(new CustomEvent('typo3-module-loaded', {detail: {module: 'web_layout'}}));
            expect(place()).toMatchObject({right: '24px', width: '342px'});

            // A page that names no module is not the dashboard either.
            document.dispatchEvent(new CustomEvent('typo3-module-loaded', {detail: {url: '/typo3/chat'}}));
            expect(place()).toMatchObject({right: '24px', width: '342px'});

            router.setAttribute('module', 'web_layout');
            document.dispatchEvent(new CustomEvent('typo3-module-loaded', {detail: {module: 'dashboard'}}));
            expect(place()).toMatchObject({right: '88px', width: '278px'});
        } finally {
            panel._module = null;
            router.remove();
        }
    });

    test('it fits into a window narrower than the bar', async () => {
        Object.defineProperty(window, 'innerWidth', {value: 320, configurable: true});

        panel.collapse();
        await panel.updateComplete;

        expect(place()).toMatchObject({right: '24px', width: '272px'});
    });

    test('in its own window it still fills that window', async () => {
        panel._pipWindow = {};
        try {
            panel.collapse();
            await panel.updateComplete;

            expect(place()).toEqual({top: '0px', left: '0px', right: '', bottom: '', width: '100%', height: '100%'});
        } finally {
            panel._pipWindow = null;
        }
    });
});
