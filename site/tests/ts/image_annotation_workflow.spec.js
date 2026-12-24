import { jest } from '@jest/globals';

const registerMock = (tag, cls) => {
    const existing = customElements.get(tag);
    if (!existing) {
        customElements.define(tag, cls);
    }
    return existing || cls;
};

const state = (...ids) => ({ width: 600, height: 800, markers: ids.map((id) => ({ id })) });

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
        const MockEditor = registerMock('mock-annotation-editor', class extends HTMLElement {
            constructor() {
                super();
                this.settings = { renderOnSave: false, rendererSettings: {} };
                this.state = state();
                this.markerArea = Object.assign(new EventTarget(), { getState: () => this.state });
            }

            restoreState(s) { this._pending = s; }

            finishRestore() {
                this.state = this._pending ?? this.state;
                this.markerArea.dispatchEvent(new CustomEvent('arearestorestate'));
            }
        });
        window.markerjsUI = { AnnotationEditor: MockEditor };
        window.markerjs3 = {
            MarkerView: registerMock('mock-marker-view', class extends HTMLElement { show() {} }),
            Renderer: class { async rasterize() { return 'data:image/png;base64,ok'; } },
        };
    });

    test('docks inside #image-viewer, keeps hotkeys active except in inputs, and cleans up', async () => {
        await import('../../ts/ImageAnnotationEmbedded.ts');
        await import('../../ts/ta-grading-keymap.ts');
        window.initImageAnnotation('g1', 'u1', 'gr1', 'a.png', '/tmp/a.png', 'tok', false, {});
        window.addAnnotations();
        expect(document.getElementById('global-annotation-editor-wrapper')?.parentElement.id).toBe('image-viewer');

        const spy = jest.fn();
        window.registerKeyHandler({ name: 'Next Student', code: 'ArrowRight' }, spy);
        window.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', code: 'ArrowRight' }));
        expect(spy).toHaveBeenCalledTimes(1);

        const input = document.body.appendChild(document.createElement('input'));
        const ev = new KeyboardEvent('keydown', { key: 'ArrowRight', code: 'ArrowRight', bubbles: true });
        Object.defineProperty(ev, 'composedPath', { value: () => [input] });
        window.onkeydown(ev);
        expect(spy).toHaveBeenCalledTimes(1);

        window.cleanupAnnotationEditor();
        expect(document.getElementById('global-annotation-editor-wrapper')).toBeNull();
    });

    test('gates restore readiness, guards nav hotkey, and saves live markers', async () => {
        await import('../../ts/ImageAnnotationEmbedded.ts');
        await import('../../ts/ta-grading-keymap.ts');
        const [s0, s1] = [state('m0'), state('m0', 'm1')];
        window.initImageAnnotation('g1', 'u1', 'gr1', 'a.png', '/tmp/a.png', 'tok', false, { gr1: JSON.stringify(s0) });
        window.addAnnotations();
        const editor = document.getElementById('global-annotation-editor');
        expect(window.hasUnsavedImageAnnotations()).toBe(false);

        editor.finishRestore();
        editor.state = s1;
        expect(window.hasUnsavedImageAnnotations()).toBe(true);

        const confirmSpy = jest.spyOn(window, 'confirm').mockReturnValue(false);
        const navSpy = jest.fn();
        window.registerKeyHandler({ name: 'Next Student', code: 'ArrowRight' }, navSpy);
        window.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', code: 'ArrowRight' }));
        expect(confirmSpy).toHaveBeenCalledTimes(1);
        expect(navSpy).not.toHaveBeenCalled();

        let sent = null;
        global.$.ajax = (opts) => {
            sent = JSON.parse(opts.data.annotations);
            opts.success({ status: 'success' });
        };
        window.saveAnnotations();
        expect(sent.markers).toHaveLength(2);
        expect(window.hasUnsavedImageAnnotations()).toBe(false);
        confirmSpy.mockRestore();
    });
});
