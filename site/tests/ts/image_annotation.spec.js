import '../../ts/ImageAnnotationEmbedded';

// jsdom has no ResizeObserver, so keep the callback to call it like a panel resize would
let resizePanel;
global.ResizeObserver = class {
    constructor(callback) {
        resizePanel = callback;
    }

    observe() {}
    disconnect() {}
};

function addImage({ width = 200, height = 100, loaded = true, panel = 'file-content' } = {}) {
    const container = document.getElementById(panel);
    const img = document.createElement('img');
    img.id = 'annotatable-image';
    img.style.width = `${width}px`;
    img.style.height = `${height}px`;
    Object.defineProperties(img, {
        naturalWidth: { configurable: true, value: loaded ? 1000 : 0 },
        naturalHeight: { configurable: true, value: loaded ? 500 : 0 },
        complete: { configurable: true, value: loaded },
    });
    container.replaceChildren(img);
    return img;
}

beforeEach(() => {
    global.$.ajax = jest.fn((opts) => opts?.success?.({ status: 'success' }));
    window.cleanupAnnotationEditor();
    document.body.replaceChildren();
    for (const id of ['file-content', 'notebook-file-content', 'file-zoom-display', 'annotation-status']) {
        const element = document.createElement('div');
        element.id = id;
        document.body.appendChild(element);
    }
    localStorage.clear();
});

afterEach(() => {
    jest.restoreAllMocks();
});

test.each([null, '', 'invalid', '1.3junk', 'NaN', 'Infinity', '-Infinity', '0', '0.9', '5.1'])('defaults to 100%% for saved preference %s', (saved) => {
    if (saved !== null) {
        localStorage.setItem('image-scale', saved);
    }
    const img = addImage();
    window.initImageZoom();

    expect(img.dataset.zoom).toBe('1');
    expect(img.style.width).toBe('');
    expect(document.getElementById('file-zoom-display').textContent).toBe('100%');
});

test('restores cached images from their fitted dimensions, independently of PDF zoom', () => {
    localStorage.setItem('image-scale', '1.3');
    localStorage.setItem('pdf-scale', '2');
    const img = addImage();
    window.initImageZoom();

    expect(img.dataset.fitWidth).toBe('200px');
    expect(img.dataset.fitHeight).toBe('100px');
    expect(img.style.width).toBe('260px');
    expect(img.style.height).toBe('130px');
    expect(document.getElementById('file-zoom-display').textContent).toBe('130%');
    window.zoomImage(0.1);
    expect(localStorage.getItem('image-scale')).toBe('1.4');
    expect(localStorage.getItem('pdf-scale')).toBe('2');

    // Initializing the same image again must not measure its enlarged dimensions.
    window.initImageZoom();
    expect(img.dataset.fitWidth).toBe('200px');
    expect(img.style.width).toBe('280px');

    const nextImg = addImage({ width: 300, height: 400 });
    window.initImageZoom();
    expect(nextImg.dataset.fitWidth).toBe('300px');
    expect(nextImg.dataset.fitHeight).toBe('400px');
    expect(nextImg.style.width).toBe('420px');
    expect(nextImg.style.height).toBe('560px');
});

test('waits for an asynchronous image load before measuring and restoring zoom', () => {
    localStorage.setItem('image-scale', '1.3');
    const img = addImage({ loaded: false });
    window.initImageZoom();
    expect(img.dataset.fitWidth).toBeUndefined();
    expect(window.zoomImage(0.1)).toBe(true);
    expect(localStorage.getItem('image-scale')).toBe('1.3');

    Object.defineProperty(img, 'naturalWidth', { value: 1000 });
    img.style.width = '400px';
    img.dispatchEvent(new Event('load'));
    expect(img.dataset.fitWidth).toBe('400px');
    expect(img.style.width).toBe('520px');
    expect(document.getElementById('file-zoom-display').textContent).toBe('130%');
});

test('ignores a load event from an image that has been replaced', () => {
    const oldImg = addImage({ loaded: false });
    window.initImageZoom();
    const nextImg = addImage();
    Object.defineProperty(oldImg, 'naturalWidth', { value: 1000 });
    oldImg.dispatchEvent(new Event('load'));
    expect(nextImg.dataset.zoom).toBeUndefined();
    expect(nextImg.style.width).toBe('200px');
});

test('keeps the minimum, maximum, and ten percent button increments', () => {
    const img = addImage();
    window.initImageZoom();
    window.zoomImage(-0.1);
    expect(img.dataset.zoom).toBe('1');
    window.zoomImage(0.1);
    expect(img.dataset.zoom).toBe('1.1');
    expect(parseFloat(img.style.width)).toBeCloseTo(220);
    for (let i = 0; i < 40; i++) {
        window.zoomImage(0.1);
    }
    expect(img.dataset.zoom).toBe('5');
    expect(img.style.width).toBe('1000px');
    expect(localStorage.getItem('image-scale')).toBe('5');
});

test('keeps zoom controls usable when storage cannot be read or written', () => {
    jest.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
        throw new DOMException('Storage disabled', 'SecurityError');
    });
    jest.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
        throw new DOMException('Storage disabled', 'QuotaExceededError');
    });
    const img = addImage();
    window.initImageZoom();
    window.zoomImage(0.1);
    expect(img.dataset.zoom).toBe('1.1');
    expect(document.getElementById('file-zoom-display').textContent).toBe('110%');
});

test('does not change notebook images or unrelated viewers', () => {
    localStorage.setItem('image-scale', '1.3');
    const notebookImg = addImage({ panel: 'notebook-file-content' });
    window.initImageZoom();
    expect(window.zoomImage(0.1)).toBe(false);
    expect(notebookImg.style.width).toBe('200px');
    expect(notebookImg.dataset.zoom).toBeUndefined();
    expect(localStorage.getItem('image-scale')).toBe('1.3');
});

test('resizes the MarkerView target and retains zoom when cleaning up annotations', () => {
    localStorage.setItem('image-scale', '1.3');
    const img = addImage();
    window.initImageZoom();
    const markerView = document.createElement('div');
    markerView.id = 'annotation-marker-view';
    markerView.targetImage = img;
    img.dataset.originalId = img.id;
    img.replaceWith(markerView);

    window.zoomImage(0.1);
    expect(markerView.targetWidth).toBe(280);
    expect(markerView.targetHeight).toBe(140);
    expect(markerView.style.width).toBe('280px');
    expect(markerView.style.height).toBe('140px');
    expect(img.dataset.fitWidth).toBe('200px');

    window.cleanupAnnotationEditor();
    expect(document.getElementById('annotatable-image')).toBe(img);
    expect(img.style.width).toBe('280px');
    expect(img.style.height).toBe('140px');
    expect(localStorage.getItem('image-scale')).toBe('1.4');
});

function addMarkerView(img) {
    const markerView = document.createElement('div');
    markerView.id = 'annotation-marker-view';
    markerView.targetImage = img;
    markerView.style.display = 'flex';
    img.replaceWith(markerView);
    return markerView;
}

test('refits the MarkerView to the panel when it is resized, keeping the zoom', () => {
    localStorage.setItem('image-scale', '1.5');
    const img = addImage();
    window.initImageZoom();
    const markerView = addMarkerView(img);

    // The stylesheet now fits the image to a narrower panel
    jest.spyOn(window, 'getComputedStyle').mockReturnValue({ width: '120px', height: '60px' });
    resizePanel();
    expect(img.dataset.fitWidth).toBe('120px');
    expect(img.dataset.fitHeight).toBe('60px');
    expect(markerView.style.width).toBe('180px');
    expect(markerView.style.height).toBe('90px');
    expect(markerView.targetWidth).toBe(180);
    expect(markerView.targetHeight).toBe(90);

    // The image was only shown long enough to measure it
    expect(markerView.style.display).toBe('flex');
    expect(img.isConnected).toBe(false);
    expect(document.getElementById('file-content').firstChild).toBe(markerView);
    expect(img.style.width).toBe('180px');
});

test('keeps the fitted size while the panel is hidden', () => {
    const img = addImage();
    window.initImageZoom();
    window.zoomImage(0.5);

    jest.spyOn(window, 'getComputedStyle').mockReturnValue({ width: '0px', height: '0px' });
    resizePanel();
    expect(img.dataset.fitWidth).toBe('200px');
    expect(img.style.width).toBe('300px');
    expect(img.style.height).toBe('150px');
});

test('keeps the image aspect ratio when the panel is wider than the image', () => {
    const img = addImage();
    window.initImageZoom();
    const markerView = addMarkerView(img);

    // The box is 4:1 but the image is 2:1, so it only fills the height
    jest.spyOn(window, 'getComputedStyle').mockReturnValue({ width: '400px', height: '100px' });
    resizePanel();
    expect(markerView.style.width).toBe('200px');
    expect(markerView.style.height).toBe('100px');
});

function createMockMarkerArea(initialState = { width: 1000, height: 500, markers: [] }) {
    let state = JSON.parse(JSON.stringify(initialState));
    const listeners = new Map();
    const area = {
        listeners,
        getState: jest.fn(() => JSON.parse(JSON.stringify(state))),
        setState(nextState) {
            state = JSON.parse(JSON.stringify(nextState));
        },
        createMarker: jest.fn(),
        deleteMarker: jest.fn((markerEditor) => {
            state.markers = state.markers.filter((m) => m.id !== markerEditor.marker.id);
            area.dispatch('areastatechange', {});
        }),
        switchToSelectMode: jest.fn(),
        setCurrentEditor: jest.fn(),
        addEventListener: jest.fn((event, handler) => {
            if (!listeners.has(event)) {
                listeners.set(event, []);
            }
            listeners.get(event).push(handler);
        }),
        dispatch(event, detail) {
            for (const handler of listeners.get(event) || []) {
                handler({ detail });
            }
        },
    };
    return area;
}

let mockEditors = [];
let mockTargetImageLoaded = true;

class MockAnnotationEditor extends HTMLElement {
    constructor() {
        super();
        this.markerArea = createMockMarkerArea();
        this.markerArea._targetImageLoaded = mockTargetImageLoaded;
        this.settings = { rendererSettings: {} };
        this.theme = 'light';
        this.targetImage = null;
        this.restoreState = jest.fn((s) => {
            this.markerArea.setState(s);
        });
        mockEditors.push(this);
    }
}

class MockMarkerView extends HTMLElement {
    constructor() {
        super();
        this.show = jest.fn();
    }
}

customElements.define('mock-annotation-editor', MockAnnotationEditor);
customElements.define('mock-marker-view', MockMarkerView);

function setupAnnotationDOM({ targetImageLoaded = true } = {}) {
    mockEditors = [];
    mockTargetImageLoaded = targetImageLoaded;
    const fileContent = document.getElementById('file-content');
    const container = document.createElement('div');
    container.className = 'image-annotation-container';
    const toolbar = document.createElement('div');
    toolbar.className = 'annotation-toolbar';
    const eraserBtn = document.createElement('button');
    eraserBtn.id = 'eraser-tool-btn';
    eraserBtn.setAttribute('aria-pressed', 'false');
    toolbar.appendChild(eraserBtn);
    container.appendChild(toolbar);

    const img = document.createElement('img');
    img.id = 'annotatable-image';
    Object.defineProperties(img, {
        naturalWidth: { configurable: true, value: 1000 },
        naturalHeight: { configurable: true, value: 500 },
        complete: { configurable: true, value: true },
    });
    container.appendChild(img);
    fileContent.replaceChildren(container);

    window.markerjsUI = {
        AnnotationEditor: MockAnnotationEditor,
    };
    window.markerjs3 = {
        MarkerView: MockMarkerView,
        Renderer: class {
            rasterize() {
                return Promise.resolve('data:image/png;base64,fake');
            }
        },
    };

    global.buildCourseUrl = (parts) => `/${parts.join('/')}`;
    global.$.ajax = jest.fn((opts) => {
        opts.success?.({ status: 'success' });
    });
    jest.spyOn(global.$.fn, 'ready').mockImplementation((fn) => {
        fn();
        return global.$(document);
    });

    return {
        container,
        img,
        eraserBtn,
        get editors() {
            return mockEditors;
        },
    };
}

test('mounts annotation editor inline inside .image-annotation-container without covering rubric', () => {
    const { container, img } = setupAnnotationDOM();
    window.initImageAnnotation('hw1', 'student1', 'instructor', 'page1.png', '/tmp/page1.png', 'tok', false, {});
    window.addAnnotations();

    const wrapper = document.getElementById('global-annotation-editor-wrapper');
    expect(wrapper).not.toBeNull();
    expect(wrapper.parentElement).toBe(container);
    expect(img.style.display).toBe('none');

    window.cleanupAnnotationEditor();
    expect(img.style.display).toBe('');
});

test('remembers open state across student navigation and auto-opens for graders only', () => {
    const { editors } = setupAnnotationDOM();
    window.initImageAnnotation('hw1', 'student1', 'instructor', 'page1.png', '/tmp/page1.png', 'tok', false, {});
    window.addAnnotations();
    expect(localStorage.getItem('ta-grading-image-annotation-open')).toBe('true');

    // Simulating switching to the next student calls cleanupAnnotationEditor then initImageAnnotation
    window.cleanupAnnotationEditor();
    expect(localStorage.getItem('ta-grading-image-annotation-open')).toBe('true');

    setupAnnotationDOM();
    const prevCount = editors.length;
    window.initImageAnnotation('hw1', 'student2', 'instructor', 'page1.png', '/tmp/page1.png', 'tok', false, {});
    expect(document.getElementById('global-annotation-editor-wrapper')).not.toBeNull();
    expect(prevCount).toBeGreaterThanOrEqual(1);

    // Explicit OK/Close turns off auto-open
    const editor = document.getElementById('global-annotation-editor');
    editor.dispatchEvent(new CustomEvent('editorclose'));
    expect(localStorage.getItem('ta-grading-image-annotation-open')).toBe('false');

    // Students never auto-open
    localStorage.setItem('ta-grading-image-annotation-open', 'true');
    setupAnnotationDOM();
    window.initImageAnnotation('hw1', 'student2', 'student2', 'page1.png', '/tmp/page1.png', 'tok', true, {});
    expect(document.getElementById('global-annotation-editor-wrapper')).toBeNull();
});

test('remembers last used tool and restores it when opening the editor', () => {
    const { editors } = setupAnnotationDOM();
    window.initImageAnnotation('hw1', 'student1', 'instructor', 'page1.png', '/tmp/page1.png', 'tok', false, {});
    window.addAnnotations();
    const firstEditor = editors[editors.length - 1];
    firstEditor.markerArea.dispatch('markercreating', { markerEditor: { marker: { typeName: 'FreehandMarker' } } });
    expect(localStorage.getItem('ta-grading-image-annotation-last-tool')).toBe('FreehandMarker');

    // Ignores CustomImageMarker so broken stamps are not restored
    firstEditor.markerArea.dispatch('markercreating', { markerEditor: { marker: { typeName: 'CustomImageMarker' } } });
    expect(localStorage.getItem('ta-grading-image-annotation-last-tool')).toBe('FreehandMarker');

    window.cleanupAnnotationEditor();
    window.addAnnotations();
    const secondEditor = editors[editors.length - 1];
    expect(secondEditor.markerArea.createMarker).toHaveBeenCalledWith('FreehandMarker');
});

test('auto-saves on state change, saves immediately on OK, and discards session edits on Close', () => {
    jest.useFakeTimers();
    const initial = { width: 1000, height: 500, markers: [{ id: 'm1', typeName: 'FrameMarker' }] };
    const { editors } = setupAnnotationDOM();
    window.initImageAnnotation('hw1', 'student1', 'instructor', 'page1.png', '/tmp/page1.png', 'tok', false, {
        instructor: JSON.stringify(initial),
    });
    window.addAnnotations();
    const editor = editors[editors.length - 1];

    // No save triggered by initial restoreState
    jest.advanceTimersByTime(1000);
    expect(global.$.ajax).not.toHaveBeenCalled();

    // Drawing a marker triggers debounced auto-save
    const updated = { width: 1000, height: 500, markers: [{ id: 'm1', typeName: 'FrameMarker' }, { id: 'm2', typeName: 'FreehandMarker' }] };
    editor.markerArea.setState(updated);
    editor.markerArea.dispatch('areastatechange', {});
    expect(global.$.ajax).not.toHaveBeenCalled();
    jest.advanceTimersByTime(500);
    expect(global.$.ajax).toHaveBeenCalledTimes(1);
    expect(JSON.parse(global.$.ajax.mock.calls[0][0].data.annotations).markers).toHaveLength(2);

    // Clicking Close (X) with changes prompts explicitly with Save / Don't save
    editor.dispatchEvent(new CustomEvent('editorclose'));
    const popup = document.getElementById('annotation-close-confirm-popup');
    expect(popup).not.toBeNull();
    expect(document.getElementById('annotation-confirm-save-btn').textContent).toBe('Save');
    expect(document.getElementById('annotation-confirm-discard-btn').textContent).toBe('Don\'t save');

    // Choosing "Don't save" discards session edits and reverts the auto-saved state on the server
    document.getElementById('annotation-confirm-discard-btn').click();
    expect(document.getElementById('annotation-close-confirm-popup')).toBeNull();
    expect(global.$.ajax).toHaveBeenCalledTimes(2);
    expect(JSON.parse(global.$.ajax.mock.calls[1][0].data.annotations).markers).toHaveLength(1);
    expect(document.getElementById('annotation-status').textContent).toBe('Changes discarded');

    // Choosing "Save" from the prompt persists pending unsaved changes immediately
    global.$.ajax.mockClear();
    window.addAnnotations();
    const saveViaPromptEditor = editors[editors.length - 1];
    saveViaPromptEditor.markerArea.setState(updated);
    saveViaPromptEditor.markerArea.dispatch('areastatechange', {});
    saveViaPromptEditor.dispatchEvent(new CustomEvent('editorclose'));
    expect(document.getElementById('annotation-close-confirm-popup')).not.toBeNull();
    document.getElementById('annotation-confirm-save-btn').click();
    expect(global.$.ajax).toHaveBeenCalledTimes(1);
    expect(JSON.parse(global.$.ajax.mock.calls[0][0].data.annotations).markers).toHaveLength(2);

    // Closing with no edits skips the confirmation prompt
    global.$.ajax.mockClear();
    window.addAnnotations();
    const cleanEditor = editors[editors.length - 1];
    cleanEditor.dispatchEvent(new CustomEvent('editorclose'));
    expect(document.getElementById('annotation-close-confirm-popup')).toBeNull();
    expect(global.$.ajax).not.toHaveBeenCalled();

    // Clicking OK saves immediately
    global.$.ajax.mockClear();
    window.addAnnotations();
    const okEditor = editors[editors.length - 1];
    okEditor.dispatchEvent(new CustomEvent('editorsave', { detail: { state: updated, dataUrl: 'data:image/png;base64,abc' } }));
    expect(global.$.ajax).toHaveBeenCalledTimes(1);
    expect(JSON.parse(global.$.ajax.mock.calls[0][0].data.annotations).markers).toHaveLength(2);
    jest.useRealTimers();
});

test('eraser tool deletes a single selected marker and turns off when selecting a drawing tool', () => {
    const initial = {
        width: 1000,
        height: 500,
        markers: [{ id: 'm1', typeName: 'FreehandMarker' }, { id: 'm2', typeName: 'FreehandMarker' }],
    };
    const { eraserBtn, editors } = setupAnnotationDOM();
    window.initImageAnnotation('hw1', 'student1', 'instructor', 'page1.png', '/tmp/page1.png', 'tok', false, {
        instructor: JSON.stringify(initial),
    });
    window.addAnnotations();
    const editor = editors[editors.length - 1];

    window.toggleEraserMode();
    expect(eraserBtn.classList.contains('active')).toBe(true);
    expect(eraserBtn.getAttribute('aria-pressed')).toBe('true');
    expect(editor.markerArea.switchToSelectMode).toHaveBeenCalled();

    const targetMarker = { marker: { id: 'm1', typeName: 'FreehandMarker' } };
    editor.markerArea.dispatch('markerselect', { markerEditor: targetMarker });
    expect(editor.markerArea.deleteMarker).toHaveBeenCalledWith(targetMarker);
    expect(editor.markerArea.getState().markers).toHaveLength(1);

    // Selecting a drawing tool automatically turns off eraser mode
    editor.markerArea.dispatch('markercreating', { markerEditor: { marker: { typeName: 'FreehandMarker' } } });
    expect(eraserBtn.classList.contains('active')).toBe(false);
    expect(eraserBtn.getAttribute('aria-pressed')).toBe('false');
});

test('does not clear dirty flag when a stale save acknowledgment arrives after a newer edit', () => {
    jest.useFakeTimers();
    const pendingAjax = [];
    const { editors } = setupAnnotationDOM();
    global.$.ajax = jest.fn((opts) => pendingAjax.push(opts));

    window.initImageAnnotation('hw1', 'studentA', 'instructor', 'page1.png', '/tmp/a.png', 'tok', false, {});
    window.addAnnotations();
    const editor = editors[editors.length - 1];

    const stateA = { width: 1000, height: 500, markers: [{ id: 'a1', typeName: 'FreehandMarker' }] };
    editor.markerArea.setState(stateA);
    editor.markerArea.dispatch('areastatechange', {});
    jest.advanceTimersByTime(500);
    expect(pendingAjax).toHaveLength(1);

    // Edit to B while A is still in flight
    const stateB = { width: 1000, height: 500, markers: [{ id: 'a1', typeName: 'FreehandMarker' }, { id: 'b2', typeName: 'FreehandMarker' }] };
    editor.markerArea.setState(stateB);
    editor.markerArea.dispatch('areastatechange', {});

    // Acknowledge A; B must still be saved after debounce
    pendingAjax[0].success({ status: 'success' });
    jest.advanceTimersByTime(500);
    expect(pendingAjax).toHaveLength(2);
    expect(JSON.parse(pendingAjax[1].data.annotations).markers).toHaveLength(2);

    pendingAjax[1].success({ status: 'success' });
    jest.useRealTimers();
});

test('queues a rollback save when Don\'t save is chosen while an autosave is still in flight', () => {
    jest.useFakeTimers();
    const pendingAjax = [];
    const { editors } = setupAnnotationDOM();
    global.$.ajax = jest.fn((opts) => pendingAjax.push(opts));

    window.initImageAnnotation('hw1', 'studentDiscard', 'instructor', 'page1.png', '/tmp/d.png', 'tok', false, {});
    window.addAnnotations();
    const editor = editors[editors.length - 1];

    const edited = { width: 1000, height: 500, markers: [{ id: 'd1', typeName: 'FreehandMarker' }] };
    editor.markerArea.setState(edited);
    editor.markerArea.dispatch('areastatechange', {});
    jest.advanceTimersByTime(500);
    expect(pendingAjax).toHaveLength(1);
    expect(pendingAjax[0].data.is_autosave).toBe('true');

    // User clicks Close -> Don't save before the first autosave responds
    editor.dispatchEvent(new CustomEvent('editorclose'));
    document.getElementById('annotation-confirm-discard-btn').click();
    // Serialized: rollback waits for the in-flight autosave to settle
    expect(pendingAjax).toHaveLength(1);

    pendingAjax[0].success({ status: 'success' });
    expect(pendingAjax).toHaveLength(2);
    expect(JSON.parse(pendingAjax[1].data.annotations)).toEqual({ width: 600, height: 800, markers: [] });

    pendingAjax[1].success({ status: 'success' });
    jest.useRealTimers();
});

test('retains failed save snapshot and recovers it when reopening the same image', async () => {
    const { editors } = setupAnnotationDOM();
    global.$.ajax = jest.fn((opts) => opts.error?.({}, 'error', 'Network down'));

    window.initImageAnnotation('hw1', 'studentRetry', 'instructor', 'page1.png', '/tmp/r.png', 'tok', false, {});
    window.addAnnotations();
    const editor = editors[editors.length - 1];

    const unsaved = { width: 1000, height: 500, markers: [{ id: 'r1', typeName: 'FreehandMarker' }] };
    editor.markerArea.setState(unsaved);
    editor.markerArea.dispatch('areastatechange', {});
    window.cleanupAnnotationEditor();

    expect(global.$.ajax).toHaveBeenCalledTimes(1);

    // Reopen same image with empty server annotations; retained draft should be recovered
    window.initImageAnnotation('hw1', 'studentRetry', 'instructor', 'page1.png', '/tmp/r.png', 'tok', false, {});
    const reopened = editors[editors.length - 1];
    expect(reopened.restoreState).toHaveBeenCalledWith(expect.objectContaining({ markers: unsaved.markers }));

    // Clear retained queue state for subsequent tests
    global.$.ajax = jest.fn((opts) => opts.success?.({ status: 'success' }));
    await window.flushPendingAnnotations();
});

test('reopens a hidden editor before enabling eraser mode', () => {
    const { eraserBtn } = setupAnnotationDOM();
    window.initImageAnnotation('hw1', 'studentEraser', 'instructor', 'page1.png', '/tmp/e.png', 'tok', false, {});
    window.addAnnotations();
    const firstEditor = document.getElementById('global-annotation-editor');
    firstEditor.dispatchEvent(new CustomEvent('editorclose'));
    expect(document.getElementById('global-annotation-editor-wrapper').style.display).toBe('none');

    window.toggleEraserMode();
    expect(document.getElementById('global-annotation-editor-wrapper').style.display).toBe('flex');
    expect(eraserBtn.classList.contains('active')).toBe(true);
});

test('waits for deferred restoreState before tracking changes or restoring last tool', () => {
    jest.useFakeTimers();
    localStorage.setItem('ta-grading-image-annotation-last-tool', 'FreehandMarker');
    const initial = { width: 1000, height: 500, markers: [{ id: 'm1', typeName: 'FrameMarker' }] };
    const { editors } = setupAnnotationDOM({ targetImageLoaded: false });

    window.initImageAnnotation('hw1', 'studentDeferred', 'instructor', 'page1.png', '/tmp/def.png', 'tok', false, {
        instructor: JSON.stringify(initial),
    });
    window.addAnnotations();
    const editor = editors[editors.length - 1];

    // Tool is not restored before deferred restoreState finishes
    expect(editor.markerArea.createMarker).not.toHaveBeenCalled();

    // Deferred restoration emits areastatechange: must NOT schedule autosave, and MUST restore tool now
    editor.markerArea.dispatch('areastatechange', {});
    jest.advanceTimersByTime(1000);
    expect(global.$.ajax).not.toHaveBeenCalled();
    expect(editor.markerArea.createMarker).toHaveBeenCalledWith('FreehandMarker');

    // Subsequent real user edit triggers autosave normally
    editor.markerArea.dispatch('areastatechange', {});
    jest.advanceTimersByTime(500);
    expect(global.$.ajax).toHaveBeenCalledTimes(1);
    jest.useRealTimers();
});

test('removes confirmation popup keydown listener during cleanup', () => {
    const { editors } = setupAnnotationDOM();
    window.initImageAnnotation('hw1', 'studentLeak', 'instructor', 'page1.png', '/tmp/l.png', 'tok', false, {});
    window.addAnnotations();
    const editor = editors[editors.length - 1];

    editor.markerArea.setState({ width: 1000, height: 500, markers: [{ id: 'l1', typeName: 'FreehandMarker' }] });
    editor.markerArea.dispatch('areastatechange', {});
    editor.dispatchEvent(new CustomEvent('editorclose'));
    expect(document.getElementById('annotation-close-confirm-popup')).not.toBeNull();

    window.cleanupAnnotationEditor();
    expect(document.getElementById('annotation-close-confirm-popup')).toBeNull();

    // Simulate another modal setting body.no-scroll; stale Escape handler must not remove it
    document.body.classList.add('no-scroll');
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    expect(document.body.classList.contains('no-scroll')).toBe(true);
});

test('waits for deferred empty-state restore before tracking edits', () => {
    jest.useFakeTimers();
    const { editors } = setupAnnotationDOM({ targetImageLoaded: false });

    window.initImageAnnotation('hw1', 'studentEmptyDef', 'instructor', 'page1.png', '/tmp/edef.png', 'tok', false, {});
    window.addAnnotations();
    const editor = editors[editors.length - 1];

    // Deferred emptyState restoration emits areastatechange: must NOT schedule autosave
    editor.markerArea.dispatch('areastatechange', {});
    jest.advanceTimersByTime(1000);
    expect(global.$.ajax).not.toHaveBeenCalled();

    // Closing afterward skips the Save/Don't save prompt
    editor.dispatchEvent(new CustomEvent('editorclose'));
    expect(document.getElementById('annotation-close-confirm-popup')).toBeNull();
    jest.useRealTimers();
});

test('preserves null snapshot from a retained Clear All operation when reopening the image', () => {
    const serverState = { width: 1000, height: 500, markers: [{ id: 's1', typeName: 'FrameMarker' }] };
    const { editors } = setupAnnotationDOM();
    const pendingAjax = [];
    global.$.ajax = jest.fn((opts) => pendingAjax.push(opts));
    jest.spyOn(window, 'confirm').mockReturnValue(true);

    window.initImageAnnotation('hw1', 'studentClearRetain', 'instructor', 'page1.png', '/tmp/cr.png', 'tok', false, {
        instructor: JSON.stringify(serverState),
    });
    window.addAnnotations();
    window.clearAnnotations();
    expect(global.$.ajax).toHaveBeenCalledTimes(1);
    expect(global.$.ajax.mock.calls[0][0].data.annotations).toBe('null');

    // Reopen while the clear request is still in flight; old server marks must NOT be restored
    window.initImageAnnotation('hw1', 'studentClearRetain', 'instructor', 'page1.png', '/tmp/cr.png', 'tok', false, {
        instructor: JSON.stringify(serverState),
    });
    window.addAnnotations();
    const reopened = editors[editors.length - 1];
    expect(reopened.restoreState).not.toHaveBeenCalledWith(expect.objectContaining({ markers: serverState.markers }));

    // Settle the in-flight mock request so subsequent tests start with a clean queue
    pendingAjax[0].success?.({ status: 'success' });
});

test('resumes autosave when the Save / Don\'t save confirmation is dismissed with Escape', () => {
    jest.useFakeTimers();
    const { editors } = setupAnnotationDOM();
    window.initImageAnnotation('hw1', 'studentEsc', 'instructor', 'page1.png', '/tmp/esc.png', 'tok', false, {});
    window.addAnnotations();
    const editor = editors[editors.length - 1];

    editor.markerArea.setState({ width: 1000, height: 500, markers: [{ id: 'e1', typeName: 'FreehandMarker' }] });
    editor.markerArea.dispatch('areastatechange', {});
    editor.dispatchEvent(new CustomEvent('editorclose'));
    expect(document.getElementById('annotation-close-confirm-popup')).not.toBeNull();

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    expect(document.getElementById('annotation-close-confirm-popup')).toBeNull();

    jest.advanceTimersByTime(600);
    expect(global.$.ajax).toHaveBeenCalledTimes(1);
    jest.useRealTimers();
});

test('retries a retained failed clear/rollback save during flushPendingAnnotations', async () => {
    const serverState = { width: 1000, height: 500, markers: [{ id: 'f1', typeName: 'FrameMarker' }] };
    setupAnnotationDOM();
    jest.spyOn(window, 'confirm').mockReturnValue(true);
    global.$.ajax = jest.fn((opts) => opts.error?.({}, 'error', 'Offline'));

    window.initImageAnnotation('hw1', 'studentFlushRetry', 'instructor', 'page1.png', '/tmp/fr.png', 'tok', false, {
        instructor: JSON.stringify(serverState),
    });
    window.addAnnotations();
    window.clearAnnotations();
    expect(global.$.ajax).toHaveBeenCalledTimes(1);

    // Network recovers; flushPendingAnnotations must retry the retained failed clear
    global.$.ajax = jest.fn((opts) => opts.success?.({ status: 'success' }));
    const ok = await window.flushPendingAnnotations();
    expect(ok).toBe(true);
    expect(global.$.ajax).toHaveBeenCalledTimes(1);
    expect(global.$.ajax.mock.calls[0][0].data.annotations).toBe('null');
});

test('finalizes an accepted draft autosave with an explicit save during flushPendingAnnotations', async () => {
    jest.useFakeTimers();
    const { editors } = setupAnnotationDOM();
    window.initImageAnnotation('hw1', 'studentFinalize', 'instructor', 'page1.png', '/tmp/fin.png', 'tok', false, {});
    window.addAnnotations();
    const editor = editors[editors.length - 1];

    editor.markerArea.setState({ width: 1000, height: 500, markers: [{ id: 'z1', typeName: 'FreehandMarker' }] });
    editor.markerArea.dispatch('areastatechange', {});
    jest.advanceTimersByTime(500);
    expect(global.$.ajax).toHaveBeenCalledTimes(1);
    expect(global.$.ajax.mock.calls[0][0].data.is_autosave).toBe('true');

    const ok = await window.flushPendingAnnotations();
    expect(ok).toBe(true);
    expect(global.$.ajax).toHaveBeenCalledTimes(2);
    expect(global.$.ajax.mock.calls[1][0].data.is_autosave).toBeUndefined();
    jest.useRealTimers();
});
