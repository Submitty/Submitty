import { jest } from '@jest/globals';

describe('Docked image annotation editor', () => {
    beforeEach(() => {
        jest.resetModules();
        document.body.innerHTML = '<div id="image-viewer"><img id="annotatable-image" src="t.png" alt="s" /></div><div id="annotation-status"></div><div id="settings-popup" style="display:none"></div>';
        Object.defineProperties(document.getElementById('annotatable-image'), {
            complete: { value: true, configurable: true },
            naturalWidth: { value: 600, configurable: true },
            naturalHeight: { value: 800, configurable: true },
        });
        global.$ = (sel) => {
            const el = typeof sel === 'string' ? document.querySelector(sel) : sel;
            const jq = {
                text: (v) => {
                    if (el) {
                        el.textContent = v;
                    }
                    return jq;
                },
                css: () => jq,
                is: (q) => q === ':visible' && Boolean(el) && el.style.display !== 'none',
                ready: (fn) => {
                    fn();
                    return jq;
                },
            };
            return jq;
        };
        const existing = customElements.get('mock-annotation-editor');
        const MockEditor = existing || class extends HTMLElement {
            constructor() {
                super();
                this.settings = { renderOnSave: false, rendererSettings: {} };
            }

            restoreState() {}
        };
        if (!existing) {
            customElements.define('mock-annotation-editor', MockEditor);
        }
        window.markerjsUI = { AnnotationEditor: MockEditor };
    });

    test('docks inside #image-viewer and cleans up cleanly', async () => {
        await import('../../ts/ImageAnnotationEmbedded.ts');
        window.initImageAnnotation('g1', 'u1', 'gr1', 'a.png', '/tmp/a.png', 'tok', false, {});
        window.addAnnotations();
        expect(document.getElementById('global-annotation-editor-wrapper')?.parentElement.id).toBe('image-viewer');
        window.cleanupAnnotationEditor();
        expect(document.getElementById('global-annotation-editor-wrapper')).toBeNull();
    });

    test('keeps rubric hotkeys active while docked, blocks student-nav hotkeys and inputs', async () => {
        await import('../../ts/ta-grading-keymap.ts');
        const wrapper = document.getElementById('image-viewer').appendChild(document.createElement('div'));
        wrapper.id = 'global-annotation-editor-wrapper';
        wrapper.style.display = 'flex';

        const rubricSpy = jest.fn();
        const navSpy = jest.fn();
        window.registerKeyHandler({ name: 'Toggle Full Credit', code: 'Digit0' }, rubricSpy);
        window.registerKeyHandler({ name: 'Next Student', code: 'ArrowRight' }, navSpy);

        window.dispatchEvent(new KeyboardEvent('keydown', { key: '0', code: 'Digit0' }));
        window.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', code: 'ArrowRight' }));
        expect(rubricSpy).toHaveBeenCalledTimes(1);
        expect(navSpy).not.toHaveBeenCalled();

        const input = document.body.appendChild(document.createElement('input'));
        const ev = new KeyboardEvent('keydown', { key: '0', code: 'Digit0', bubbles: true });
        Object.defineProperty(ev, 'composedPath', { value: () => [input] });
        window.onkeydown(ev);
        expect(rubricSpy).toHaveBeenCalledTimes(1);
    });
});
