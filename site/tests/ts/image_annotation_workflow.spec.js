import '../../ts/ImageAnnotationEmbedded';

const empty = { width: 200, height: 100, markers: [] };
const oneMarker = { width: 200, height: 100, markers: [{ typeName: 'FreehandMarker', id: 'm1' }] };

class MockMarkerArea extends HTMLElement {
    constructor() {
        super();
        this.state = empty;
    }

    getState() { return JSON.parse(JSON.stringify(this.state)); }
    restoreState(state) {
        this.state = JSON.parse(JSON.stringify(state));
        this.dispatchEvent(new CustomEvent('arearestorestate', { detail: { markerArea: this } }));
    }
}

class MockAnnotationEditor extends HTMLElement {
    constructor() {
        super();
        this.markerArea = new MockMarkerArea();
        this.targetImage = null;
        this.settings = { renderOnSave: false, rendererSettings: {}, autoZoomIn: false, autoZoomOut: false };
    }

    connectedCallback() { this.appendChild(this.markerArea); }
    restoreState(state) { this.markerArea.restoreState(state); }
}

class MockMarkerView extends HTMLElement { show() {} }
class MockRenderer {
    rasterize() {
        return Promise.resolve('data:image/png;base64,ok');
    }
}

for (const [name, ctor] of [
    ['mock-marker-area', MockMarkerArea],
    ['mock-annotation-editor', MockAnnotationEditor],
    ['mock-marker-view', MockMarkerView],
]) {
    if (!customElements.get(name)) {
        customElements.define(name, ctor);
    }
}

const clickBtn = (label) => [...document.querySelectorAll('button')].find((b) => b.textContent === label).click();
const flushReady = () => new Promise((r) => $(() => setTimeout(r, 0)));

function setupDom() {
    document.body.innerHTML = '<div id="image-viewer"><img id="annotatable-image"></div><div id="annotation-status"></div>';
    Object.defineProperties(document.getElementById('annotatable-image'), {
        complete: { configurable: true, value: true },
        naturalWidth: { configurable: true, value: 200 },
        naturalHeight: { configurable: true, value: 100 },
    });
}

async function init(userId, state = empty) {
    setupDom();
    window.initImageAnnotation('g1', userId, 'grader1', 'exam.png', 'exam.png', 'tok', false, {
        grader1: JSON.stringify(state),
    });
    await flushReady();
}

beforeEach(async () => {
    window.cleanupAnnotationEditor();
    Object.defineProperty(window, 'markerjs3', { configurable: true, value: { MarkerArea: MockMarkerArea, MarkerView: MockMarkerView, Renderer: MockRenderer } });
    Object.defineProperty(window, 'markerjsUI', { configurable: true, value: { AnnotationEditor: MockAnnotationEditor } });
    await init('u1');
});

afterEach(() => {
    jest.restoreAllMocks();
    window.cleanupAnnotationEditor();
    delete window.markerjs3;
    delete window.markerjsUI;
});

test('docks editor inside #image-viewer with status and auto-zoom', () => {
    window.addAnnotations();
    const editor = document.getElementById('global-annotation-editor');
    expect(document.getElementById('global-annotation-editor-wrapper').parentElement.id).toBe('image-viewer');
    expect(document.getElementById('annotation-editor-status')).not.toBeNull();
    expect(editor.settings.autoZoomIn).toBe(true);
    expect(editor.settings.autoZoomOut).toBe(true);
});

test('Discard restores baseline and Done keeps edits on reopen', async () => {
    await init('u1', oneMarker);
    window.addAnnotations();
    document.getElementById('global-annotation-editor').markerArea.state = empty;
    clickBtn('Discard');
    window.addAnnotations();
    expect(document.getElementById('global-annotation-editor').markerArea.getState()).toEqual(oneMarker);

    document.getElementById('global-annotation-editor').markerArea.state = empty;
    clickBtn('Done');
    window.addAnnotations();
    expect(document.getElementById('global-annotation-editor').markerArea.getState()).toEqual(empty);
});

test('Save captures live state, ignores stale session, and keeps saveInFlight lock', async () => {
    const calls = [];
    jest.spyOn($, 'ajax').mockImplementation((opts) => {
        calls.push(opts);
        return {};
    });
    window.addAnnotations();
    document.getElementById('global-annotation-editor').markerArea.state = oneMarker;
    clickBtn('Save');
    expect(JSON.parse(calls[0].data.annotations)).toEqual(oneMarker);

    await init('u2', empty);
    window.addAnnotations();
    clickBtn('Save');
    calls[0].success({ status: 'success' });
    clickBtn('Save');
    expect(calls).toHaveLength(2);
    clickBtn('Discard');
    window.addAnnotations();
    expect(document.getElementById('global-annotation-editor').markerArea.getState()).toEqual(empty);
});

test('treats versioned empty state as clean and Clear removes open editor', () => {
    jest.spyOn(window, 'confirm').mockReturnValue(true);
    const ajax = jest.spyOn($, 'ajax').mockImplementation((o) => {
        o.success({ status: 'success' });
        return {};
    });
    window.addAnnotations();
    document.getElementById('global-annotation-editor').markerArea.state = { ...empty, version: 3 };
    expect(window.hasUnsavedImageAnnotations()).toBe(false);

    document.getElementById('global-annotation-editor').markerArea.state = oneMarker;
    window.clearAnnotations();
    expect(document.getElementById('global-annotation-editor')).toBeNull();
    window.saveAnnotations();
    expect(JSON.parse(ajax.mock.calls[0][0].data.annotations)).toBeNull();
});

test('keeps saved status consistent when a newer edit arrives before Save responds', () => {
    let pending;
    jest.spyOn($, 'ajax').mockImplementation((o) => {
        pending = o;
        return {};
    });
    window.addAnnotations();
    const area = document.getElementById('global-annotation-editor').markerArea;
    area.state = oneMarker;
    clickBtn('Save');
    area.state = { width: 200, height: 100, markers: [{ typeName: 'ArrowMarker', id: 'm2' }] };
    pending.success({ status: 'success' });
    expect(document.getElementById('annotation-editor-status').textContent).toContain('newer unsaved changes');
});
