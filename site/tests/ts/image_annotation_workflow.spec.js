import { jest } from '@jest/globals';

function registerMock(tag, cls) {
    const existing = customElements.get(tag);
    if (!existing) {
        customElements.define(tag, cls);
    }
    return existing || cls;
}

describe('Docked image annotation editor', () => {
    beforeEach(() => {
        jest.resetModules();
        document.body.innerHTML = `
            <div id="image-viewer"><img id="annotatable-image" src="test.png" alt="submission" /></div>
            <div id="annotation-status"></div>
            <div id="settings-popup" style="display: none;"></div>
            <a id="prev-student" data-href="/prev"></a>
            <a id="next-student" data-href="/next"></a>
        `;
        const img = document.getElementById('annotatable-image');
        Object.defineProperties(img, {
            complete: { value: true, configurable: true },
            naturalWidth: { value: 600, configurable: true },
            naturalHeight: { value: 800, configurable: true },
        });
        global.$ = (selector) => {
            const el = typeof selector === 'string' ? document.querySelector(selector) : selector;
            const jq = {
                0: el,
                text: (val) => {
                    if (el) {
                        el.textContent = val;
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
                this.state = { width: 600, height: 800, markers: [] };
                this.markerArea = Object.assign(new EventTarget(), { getState: () => this.state });
            }

            restoreState(state) { this._pending = state; }

            finishRestore() {
                this.state = this._pending ?? this.state;
                this.markerArea.dispatchEvent(new CustomEvent('arearestorestate'));
            }
        });
        window.markerjsUI = { AnnotationEditor: MockEditor };
        window.markerjs3 = {
            MarkerView: registerMock('mock-marker-view', class extends HTMLElement { show() {} }),
            Renderer: class { async rasterize() { return 'data:image/png;base64,abc'; } },
        };
        window.Cookies = { get: () => undefined };
    });

    test('mounts inside #image-viewer, cleans up, and keeps hotkeys active except in inputs', async () => {
        await import('../../ts/ImageAnnotationEmbedded.ts');
        await import('../../ts/ta-grading-keymap.ts');
        window.initImageAnnotation('g1', 'u1', 'gr1', 'img.png', '/tmp/img.png', 'tok', false, {});
        window.addAnnotations();

        const wrapper = document.getElementById('global-annotation-editor-wrapper');
        expect(wrapper?.parentElement.id).toBe('image-viewer');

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

    test('gates restore readiness, guards nav, serializes saves, and isolates sessions/clear', async () => {
        await import('../../ts/ImageAnnotationEmbedded.ts');
        const { gotoNextStudent, gotoPrevStudent } = await import('../../ts/ta-grading-toolbar.ts');
        const s0 = { width: 600, height: 800, markers: [{ id: 'm0' }] };
        const s1 = { width: 600, height: 800, markers: [{ id: 'm0' }, { id: 'm1' }] };
        const s2 = { width: 600, height: 800, markers: [{ id: 'm0' }, { id: 'm1' }, { id: 'm2' }] };

        window.initImageAnnotation('g1', 'u1', 'gr1', 'a.png', '/tmp/a.png', 'tok', false, { gr1: JSON.stringify(s0) });
        window.addAnnotations();
        const editor = document.getElementById('global-annotation-editor');
        expect(window.hasUnsavedImageAnnotations()).toBe(false);
        editor.finishRestore();

        editor.state = s1;
        expect(window.hasUnsavedImageAnnotations()).toBe(true);
        const confirmSpy = jest.spyOn(window, 'confirm').mockReturnValue(false);
        gotoNextStudent();
        gotoPrevStudent();
        expect(confirmSpy).toHaveBeenCalledTimes(2);

        const pending = [];
        global.$.ajax = (opts) => pending.push(opts);
        window.saveAnnotations();
        expect(JSON.parse(pending[0].data.annotations).markers).toHaveLength(2);
        editor.state = s2;
        pending.shift().success({ status: 'success' });
        expect(window.hasUnsavedImageAnnotations()).toBe(true);
        expect(document.getElementById('annotation-status').textContent).toBe('Annotations modified (not saved)');

        window.saveAnnotations();
        editor.state = s1;
        window.saveAnnotations();
        confirmSpy.mockReturnValue(true);
        window.clearAnnotations();
        pending.shift().success({ status: 'success' });
        expect(JSON.parse(pending[0].data.annotations).markers).toHaveLength(2);
        pending.shift().error({}, 'error', 'fail');
        expect(window.hasUnsavedImageAnnotations()).toBe(true);

        window.saveAnnotations();
        window.initImageAnnotation('g1', 'u1', 'gr1', 'b.png', '/tmp/b.png', 'tok', false, {});
        pending.shift().success({ status: 'success' });
        expect(window.hasUnsavedImageAnnotations()).toBe(false);

        window.addAnnotations();
        const editorB = document.getElementById('global-annotation-editor');
        editorB.finishRestore();
        window.clearAnnotations();
        editorB.dispatchEvent(new CustomEvent('editorsave', { detail: { state: s1, dataUrl: 'data:image/png;base64,late' } }));
        expect(window.hasUnsavedImageAnnotations()).toBe(false);
        confirmSpy.mockRestore();
    });
});
