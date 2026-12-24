import { jest } from '@jest/globals';

function createEditorMock() {
    class MockAnnotationEditor extends HTMLElement {
        constructor() {
            super();
            this.settings = {
                renderOnSave: false,
                rendererSettings: {},
            };
            this.targetImage = null;
            this.state = { width: 600, height: 800, markers: [] };
            this.markerArea = { getState: () => this.state };
        }

        restoreState(state) {
            this.state = state;
        }
    }
    return MockAnnotationEditor;
}

describe('Docked image annotation editor', () => {
    beforeEach(() => {
        jest.resetModules();
        document.body.innerHTML = `
            <div id="image-viewer">
                <img id="annotatable-image" src="test.png" alt="submission" />
            </div>
            <div id="annotation-status"></div>
            <div id="settings-popup" style="display: none;"></div>
            <a id="prev-student" data-href="/prev"></a>
            <a id="next-student" data-href="/next"></a>
        `;
        const img = document.getElementById('annotatable-image');
        Object.defineProperty(img, 'complete', { value: true, configurable: true });
        Object.defineProperty(img, 'naturalWidth', { value: 600, configurable: true });
        Object.defineProperty(img, 'naturalHeight', { value: 800, configurable: true });

        global.$ = (selector) => {
            const el = typeof selector === 'string' ? document.querySelector(selector) : selector;
            const jq = {
                0: el,
                text(val) {
                    if (el) {
                        el.textContent = val;
                    }
                    return jq;
                },
                css() {
                    return jq;
                },
                is(query) {
                    return query === ':visible' && Boolean(el) && el.style.display !== 'none';
                },
                ready(fn) {
                    fn();
                    return jq;
                },
            };
            return jq;
        };

        const MockEditor = customElements.get('mock-annotation-editor') || createEditorMock();
        if (!customElements.get('mock-annotation-editor')) {
            customElements.define('mock-annotation-editor', MockEditor);
        }
        window.markerjsUI = { AnnotationEditor: MockEditor };
        const MockMarkerView = customElements.get('mock-marker-view') || class extends HTMLElement {
            show() {}
        };
        if (!customElements.get('mock-marker-view')) {
            customElements.define('mock-marker-view', MockMarkerView);
        }
        window.markerjs3 = {
            MarkerView: MockMarkerView,
            Renderer: class {
                async rasterize() {
                    return 'data:image/png;base64,abc';
                }
            },
        };
        window.Cookies = { get: () => undefined };
    });

    test('mounts inside #image-viewer and cleans up cleanly', async () => {
        await import('../../ts/ImageAnnotationEmbedded.ts');
        window.initImageAnnotation('g1', 'u1', 'gr1', 'img.png', '/tmp/img.png', 'tok', false, {});
        window.addAnnotations();

        const wrapper = document.getElementById('global-annotation-editor-wrapper');
        expect(wrapper).not.toBeNull();
        expect(wrapper.parentElement.id).toBe('image-viewer');

        window.cleanupAnnotationEditor();
        expect(document.getElementById('global-annotation-editor-wrapper')).toBeNull();
    });

    test('keeps grading hotkeys active while docked, except inside inputs', async () => {
        await import('../../ts/ta-grading-keymap.ts');
        const hotkeySpy = jest.fn();
        window.registerKeyHandler({ name: 'Next Student', code: 'ArrowRight' }, hotkeySpy);

        const wrapper = document.createElement('div');
        wrapper.id = 'global-annotation-editor-wrapper';
        wrapper.style.display = 'flex';
        document.getElementById('image-viewer').appendChild(wrapper);

        window.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', code: 'ArrowRight' }));
        expect(hotkeySpy).toHaveBeenCalledTimes(1);

        const input = document.createElement('input');
        document.body.appendChild(input);
        const inputEvent = new KeyboardEvent('keydown', { key: 'ArrowRight', code: 'ArrowRight', bubbles: true });
        Object.defineProperty(inputEvent, 'composedPath', { value: () => [input] });
        window.onkeydown(inputEvent);
        expect(hotkeySpy).toHaveBeenCalledTimes(1);
    });

    test('guards student navigation for live and OK-committed edits and saves live markers', async () => {
        await import('../../ts/ImageAnnotationEmbedded.ts');
        const { gotoNextStudent, gotoPrevStudent } = await import('../../ts/ta-grading-toolbar.ts');
        window.initImageAnnotation('g1', 'u1', 'gr1', 'img.png', '/tmp/img.png', 'tok', false, {});
        window.addAnnotations();

        const editor = document.getElementById('global-annotation-editor');
        const s1 = { width: 600, height: 800, markers: [{ id: 'm1' }] };
        editor.state = s1;
        expect(window.hasUnsavedImageAnnotations()).toBe(true);

        const confirmSpy = jest.spyOn(window, 'confirm').mockReturnValue(false);
        gotoNextStudent();
        gotoPrevStudent();
        expect(confirmSpy).toHaveBeenCalledTimes(2);

        editor.dispatchEvent(new CustomEvent('editorsave', { detail: { state: s1, dataUrl: 'data:image/png;base64,x' } }));
        expect(window.hasUnsavedImageAnnotations()).toBe(true);

        let sentPayload = null;
        global.$.ajax = (opts) => {
            sentPayload = JSON.parse(opts.data.annotations);
            opts.success({ status: 'success' });
        };
        window.saveAnnotations();
        expect(sentPayload.markers).toHaveLength(1);
        expect(window.hasUnsavedImageAnnotations()).toBe(false);
        confirmSpy.mockRestore();
    });

    test('isolates stale saves across drafts and sessions and ignores late editorsave after clear', async () => {
        await import('../../ts/ImageAnnotationEmbedded.ts');
        const s1 = { width: 600, height: 800, markers: [{ id: 'm1' }] };
        const s2 = { width: 600, height: 800, markers: [{ id: 'm1' }, { id: 'm2' }] };

        window.initImageAnnotation('g1', 'u1', 'gr1', 'a.png', '/tmp/a.png', 'tok', false, {});
        window.addAnnotations();
        const editor = document.getElementById('global-annotation-editor');
        editor.dispatchEvent(new CustomEvent('editorsave', { detail: { state: s1, dataUrl: 'data:image/png;base64,1' } }));

        const pending = [];
        global.$.ajax = (opts) => pending.push(opts);
        window.saveAnnotations();

        editor.dispatchEvent(new CustomEvent('editorsave', { detail: { state: s2, dataUrl: 'data:image/png;base64,2' } }));
        pending.shift().success({ status: 'success' });
        expect(window.hasUnsavedImageAnnotations()).toBe(true);

        window.saveAnnotations();
        window.initImageAnnotation('g1', 'u1', 'gr1', 'b.png', '/tmp/b.png', 'tok', false, {});
        pending.shift().success({ status: 'success' });
        expect(window.hasUnsavedImageAnnotations()).toBe(false);
        expect(document.getElementById('annotation-status').textContent).not.toBe('Annotations saved successfully!');

        window.addAnnotations();
        const editorB = document.getElementById('global-annotation-editor');
        const confirmSpy = jest.spyOn(window, 'confirm').mockReturnValue(true);
        window.clearAnnotations();
        editorB.dispatchEvent(new CustomEvent('editorsave', { detail: { state: s1, dataUrl: 'data:image/png;base64,late' } }));
        expect(window.hasUnsavedImageAnnotations()).toBe(false);
        confirmSpy.mockRestore();
    });
});
