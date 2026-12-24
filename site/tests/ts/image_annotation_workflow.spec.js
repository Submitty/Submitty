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
        document.body.innerHTML = '<div id="image-viewer"><img id="annotatable-image" src="t.png" alt="s" /></div><div id="annotation-status"></div><div id="settings-popup" style="display:none"></div><a id="prev-student" data-href="/p"></a><a id="next-student" data-href="/n"></a>';
        Object.defineProperties(document.getElementById('annotatable-image'), {
            complete: { value: true, configurable: true },
            naturalWidth: { value: 600, configurable: true },
            naturalHeight: { value: 800, configurable: true },
        });
        global.$ = (sel) => {
            const el = typeof sel === 'string' ? document.querySelector(sel) : sel;
            const jq = {
                0: el,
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
        window.Cookies = { get: () => undefined };
    });

    test('docks inside #image-viewer, keeps hotkeys active, and cleans up', async () => {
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

    test('guards restore/nav/clear, preserves queued saves across images, and refreshes MarkerView', async () => {
        await import('../../ts/ImageAnnotationEmbedded.ts');
        const { gotoNextStudent, gotoPrevStudent } = await import('../../ts/ta-grading-toolbar.ts');
        const [s0, s1, s2] = [state('m0'), state('m0', 'm1'), state('m0', 'm1', 'm2')];
        const reqs = [];
        global.$.ajax = (opts) => reqs.push(opts);

        window.initImageAnnotation('g1', 'u1', 'gr1', 'a.png', '/tmp/a.png', 'tok-a', false, { gr1: JSON.stringify(s0) });
        window.addAnnotations();
        const edA = document.getElementById('global-annotation-editor');
        expect(window.hasUnsavedImageAnnotations()).toBe(false);
        edA.finishRestore();
        edA.state = s1;
        expect(window.hasUnsavedImageAnnotations()).toBe(true);

        const confirmSpy = jest.spyOn(window, 'confirm').mockReturnValue(false);
        gotoNextStudent();
        gotoPrevStudent();
        expect(confirmSpy).toHaveBeenCalledTimes(2);

        window.saveAnnotations();
        edA.state = s2;
        window.saveAnnotations();
        window.initImageAnnotation('g2', 'u2', 'gr1', 'b.png', '/tmp/b.png', 'tok-b', false, {});
        reqs.shift().success({ status: 'success' });
        expect(reqs[0].data.filename).toBe('a.png');
        expect(reqs[0].data.csrf_token).toBe('tok-a');
        expect(JSON.parse(reqs[0].data.annotations)).toEqual(s2);
        reqs.shift().success({ status: 'success' });
        expect(document.getElementById('annotation-status').textContent).toBe('');

        const mv = Object.assign(document.createElement('div'), { id: 'annotation-marker-view', show: jest.fn() });
        document.getElementById('image-viewer').appendChild(mv);
        window.addAnnotations();
        const edB = document.getElementById('global-annotation-editor');
        edB.finishRestore();
        edB.state = s1;
        window.saveAnnotations();
        edB.dispatchEvent(new CustomEvent('editorclose'));
        reqs.shift().success({ status: 'success' });
        expect(mv.show).toHaveBeenCalledWith(s1);

        confirmSpy.mockReturnValue(true);
        window.clearAnnotations();
        edB.dispatchEvent(new CustomEvent('editorsave', { detail: { state: s1, dataUrl: 'data:image/png;base64,late' } }));
        window.saveAnnotations();
        expect(JSON.parse(reqs.shift().data.annotations)).toBeNull();
        confirmSpy.mockRestore();
    });
});
