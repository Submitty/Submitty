import '../../ts/ImageAnnotationEmbedded';

const initialState = { width: 200, height: 100, markers: [] };
const oneMarkerState = {
    width: 200,
    height: 100,
    markers: [{ typeName: 'FreehandMarker', id: 'm1' }],
};
const twoMarkerState = {
    width: 200,
    height: 100,
    markers: [
        { typeName: 'FreehandMarker', id: 'm1' },
        { typeName: 'ArrowMarker', id: 'm2' },
    ],
};

let deferRestoreState = false;

class MockMarkerArea extends HTMLElement {
    constructor() {
        super();
        this.state = { width: 200, height: 100, markers: [] };
        this.undoStack = [];
        this.editors = [];
        this.selectedMarkerEditors = [];
        this.createdMarkers = [];
        this.deletedMarkers = [];
        this.selectedMode = false;
        this.deletedSelectedMarkers = false;
        this.autoZoomIn = false;
        this.autoZoomOut = false;
        this.pendingRestore = null;
    }

    connectedCallback() {
        this.dispatchEvent(new CustomEvent('areashow', { detail: { markerArea: this } }));
    }

    getState() {
        return JSON.parse(JSON.stringify(this.state));
    }

    restoreState(state, addUndoStep = true) {
        if (deferRestoreState) {
            this.pendingRestore = { state: JSON.parse(JSON.stringify(state)), addUndoStep };
            return;
        }
        this.applyRestore(state, addUndoStep);
    }

    applyRestore(state, addUndoStep = true) {
        this.state = JSON.parse(JSON.stringify(state));
        this.editors = (this.state.markers || []).map((marker) => ({ marker }));
        this.selectedMarkerEditors = [];
        if (addUndoStep) {
            this.undoStack.push(JSON.parse(JSON.stringify(this.state)));
            this.dispatchEvent(new CustomEvent('areastatechange', { detail: { markerArea: this } }));
        }
        this.dispatchEvent(new CustomEvent('arearestorestate', { detail: { markerArea: this } }));
    }

    createMarker(type) {
        this.createdMarkers.push(type);
        this.dispatchEvent(new CustomEvent('markercreating', {
            detail: { markerArea: this, markerEditor: { marker: { typeName: type } } },
        }));
    }

    switchToSelectMode() {
        this.selectedMode = true;
    }

    deleteMarker(markerEditor) {
        const index = this.editors.indexOf(markerEditor);
        if (index === -1) {
            return;
        }
        this.deletedMarkers.push(markerEditor);
        this.editors.splice(index, 1);
        this.state = {
            ...this.state,
            markers: this.editors.map((editor) => editor.marker),
        };
        this.selectedMarkerEditors = this.selectedMarkerEditors.filter((item) => item !== markerEditor);
        this.dispatchEvent(new CustomEvent('areastatechange', { detail: { markerArea: this } }));
        this.dispatchEvent(new CustomEvent('markerdelete', {
            detail: { markerArea: this, markerEditor },
        }));
    }

    deleteSelectedMarkers() {
        this.deletedSelectedMarkers = true;
        const selected = [...this.selectedMarkerEditors];
        selected.forEach((editor) => this.deleteMarker(editor));
    }

    undo() {
        if (this.undoStack.length > 0) {
            const previousState = this.undoStack.pop();
            this.applyRestore(previousState, false);
        }
    }

    redo() {
        this.dispatchEvent(new CustomEvent('areastatechange', { detail: { markerArea: this } }));
    }
}

class MockAnnotationEditor extends HTMLElement {
    constructor() {
        super();
        this.markerArea = new MockMarkerArea();
        this.targetImage = null;
        this.settings = {
            renderOnSave: false,
            rendererSettings: {},
            autoZoomIn: false,
            autoZoomOut: false,
        };
    }

    connectedCallback() {
        this.appendChild(this.markerArea);
    }

    restoreState(state) {
        this.markerArea.restoreState(state);
    }
}

class MockMarkerView extends HTMLElement {
    show() {}
}

class MockRenderer {
    rasterize() {
        return Promise.resolve('data:image/png;base64,annotated');
    }
}

if (!customElements.get('mock-marker-area')) {
    customElements.define('mock-marker-area', MockMarkerArea);
}
if (!customElements.get('mock-annotation-editor')) {
    customElements.define('mock-annotation-editor', MockAnnotationEditor);
}
if (!customElements.get('mock-marker-view')) {
    customElements.define('mock-marker-view', MockMarkerView);
}

function prepareImageViewer() {
    document.body.replaceChildren();
    const viewer = document.createElement('div');
    viewer.id = 'image-viewer';
    const image = document.createElement('img');
    image.id = 'annotatable-image';
    Object.defineProperties(image, {
        complete: { configurable: true, value: true },
        naturalWidth: { configurable: true, value: 200 },
        naturalHeight: { configurable: true, value: 100 },
    });
    viewer.appendChild(image);
    document.body.appendChild(viewer);
    const status = document.createElement('div');
    status.id = 'annotation-status';
    document.body.appendChild(status);
}

async function flushMicrotasks() {
    await Promise.resolve();
    await Promise.resolve();
    await Promise.resolve();
}

async function flushReady() {
    await new Promise((resolve) => $(() => setTimeout(resolve, 0)));
    await flushMicrotasks();
}

beforeEach(async () => {
    deferRestoreState = false;
    window.cleanupAnnotationEditor();
    localStorage.clear();
    prepareImageViewer();
    Object.defineProperty(window, 'markerjs3', {
        configurable: true,
        value: {
            MarkerArea: MockMarkerArea,
            MarkerView: MockMarkerView,
            Renderer: MockRenderer,
        },
    });
    Object.defineProperty(window, 'markerjsUI', {
        configurable: true,
        value: {
            AnnotationEditor: MockAnnotationEditor,
        },
    });
    window.initImageAnnotation('g1', 'u1', 'grader1', 'exam.png', 'exam.png', 'token', false, {
        grader1: JSON.stringify(initialState),
    });
    await flushReady();
});

afterEach(() => {
    jest.useRealTimers();
    jest.restoreAllMocks();
    window.cleanupAnnotationEditor();
    delete window.markerjs3;
    delete window.markerjsUI;
});

test('opens a docked AnnotationEditor with visible status and restores the saved tool after restoreState', () => {
    deferRestoreState = true;
    localStorage.setItem('image-annotation-tool', 'ArrowMarker');

    window.addAnnotations();

    const editor = document.getElementById('global-annotation-editor');
    expect(editor).toBeInstanceOf(MockAnnotationEditor);
    expect(document.getElementById('global-annotation-editor-wrapper').parentElement.id).toBe('image-viewer');
    expect(document.getElementById('annotation-editor-status')).not.toBeNull();
    expect(editor.settings.autoZoomIn).toBe(true);
    expect(editor.settings.autoZoomOut).toBe(true);
    expect(localStorage.getItem('image-annotation-active')).toBe('true');

    // Tool restoration waits for initial restoreState to finish so it is not wiped out.
    expect(editor.markerArea.createdMarkers).toEqual([]);
    const pending = editor.markerArea.pendingRestore;
    deferRestoreState = false;
    editor.markerArea.applyRestore(pending.state, pending.addUndoStep);
    expect(editor.markerArea.createdMarkers).toEqual(['ArrowMarker']);
});

test('remembers the chosen marker tool and reopens for the next student without storing CustomImageMarker', async () => {
    window.addAnnotations();
    const firstEditor = document.getElementById('global-annotation-editor');
    firstEditor.markerArea.createMarker('FreehandMarker');
    expect(localStorage.getItem('image-annotation-tool')).toBe('FreehandMarker');

    // CustomImageMarker requires icon SVG metadata and should not overwrite the saved tool.
    firstEditor.markerArea.createMarker('CustomImageMarker');
    expect(localStorage.getItem('image-annotation-tool')).toBe('FreehandMarker');

    prepareImageViewer();
    window.initImageAnnotation('g1', 'u2', 'grader1', 'next-exam.png', 'next-exam.png', 'token', false, {
        grader1: JSON.stringify(initialState),
    });
    await flushReady();

    const secondEditor = document.getElementById('global-annotation-editor');
    expect(secondEditor).toBeInstanceOf(MockAnnotationEditor);
    expect(secondEditor.markerArea.createdMarkers).toEqual(['FreehandMarker']);
});

test('supports single-mark Eraser mode and Delete-key deletion of selected markers', async () => {
    const ajax = jest.spyOn($, 'ajax').mockImplementation((options) => {
        options.success({ status: 'success' });
        return {};
    });
    prepareImageViewer();
    window.initImageAnnotation('g1', 'u1', 'grader1', 'exam.png', 'exam.png', 'token', false, {
        grader1: JSON.stringify(twoMarkerState),
    });
    await flushReady();

    window.addAnnotations();
    const editor = document.getElementById('global-annotation-editor');
    const eraserButton = document.querySelector('[data-annotation-action="eraser"]');
    eraserButton.click();

    expect(eraserButton.getAttribute('aria-pressed')).toBe('true');
    expect(document.getElementById('annotation-editor-status').textContent).toContain('Eraser active');

    const firstMarkerEditor = editor.markerArea.editors[0];
    editor.markerArea.dispatchEvent(new CustomEvent('markerselect', {
        detail: { markerArea: editor.markerArea, markerEditor: firstMarkerEditor },
    }));
    await flushMicrotasks();

    expect(editor.markerArea.deletedMarkers).toEqual([firstMarkerEditor]);
    expect(editor.markerArea.getState().markers).toHaveLength(1);

    // Selecting a drawing tool automatically turns Eraser mode off.
    editor.markerArea.createMarker('FreehandMarker');
    expect(eraserButton.getAttribute('aria-pressed')).toBe('false');

    // Delete key helper deletes only the selected marker.
    const remainingMarkerEditor = editor.markerArea.editors[0];
    editor.markerArea.selectedMarkerEditors = [remainingMarkerEditor];
    expect(window.deleteSelectedAnnotationMarkers()).toBe(true);
    expect(editor.markerArea.deletedSelectedMarkers).toBe(true);
    expect(editor.markerArea.getState().markers).toHaveLength(0);
    expect(window.deleteSelectedAnnotationMarkers()).toBe(false);

    window.cleanupAnnotationEditor();
    await flushMicrotasks();
    expect(ajax).toHaveBeenCalled();
});

test('automatically saves changes after debounce and also saves when Undo restores an earlier state', async () => {
    jest.useFakeTimers();
    const ajax = jest.spyOn($, 'ajax').mockImplementation((options) => {
        options.success({ status: 'success' });
        return {};
    });

    window.addAnnotations();
    const editor = document.getElementById('global-annotation-editor');
    // Initial restoreState must not trigger an autosave.
    jest.advanceTimersByTime(1000);
    expect(ajax).not.toHaveBeenCalled();

    editor.markerArea.undoStack.push(initialState);
    editor.markerArea.state = oneMarkerState;
    editor.markerArea.dispatchEvent(new Event('areastatechange'));
    jest.advanceTimersByTime(600);
    await flushMicrotasks();

    expect(ajax).toHaveBeenCalledTimes(1);
    expect(JSON.parse(ajax.mock.calls[0][0].data.annotations)).toEqual(oneMarkerState);

    editor.markerArea.undo();
    jest.advanceTimersByTime(600);
    await flushMicrotasks();

    expect(ajax).toHaveBeenCalledTimes(2);
    expect(JSON.parse(ajax.mock.calls[1][0].data.annotations)).toEqual(initialState);
});

test('serializes overlapping saves so older snapshots cannot overwrite newer ones', async () => {
    jest.useFakeTimers();
    const calls = [];
    jest.spyOn($, 'ajax').mockImplementation((options) => {
        calls.push(options);
        return {};
    });

    window.addAnnotations();
    const editor = document.getElementById('global-annotation-editor');
    editor.markerArea.state = oneMarkerState;
    editor.markerArea.dispatchEvent(new Event('areastatechange'));
    jest.advanceTimersByTime(600);
    await flushMicrotasks();

    editor.markerArea.state = twoMarkerState;
    editor.markerArea.dispatchEvent(new Event('areastatechange'));
    jest.advanceTimersByTime(600);
    await flushMicrotasks();

    // Second POST must not start until the first POST settles.
    expect(calls).toHaveLength(1);
    expect(JSON.parse(calls[0].data.annotations)).toEqual(oneMarkerState);

    calls[0].success({ status: 'success' });
    await flushMicrotasks();

    expect(calls).toHaveLength(2);
    expect(JSON.parse(calls[1].data.annotations)).toEqual(twoMarkerState);
    calls[1].success({ status: 'success' });
    await flushMicrotasks();
});

test('ignores stale save completions after switching to another image', async () => {
    let firstSaveOptions;
    jest.spyOn($, 'ajax').mockImplementation((options) => {
        firstSaveOptions = options;
        return {};
    });

    window.addAnnotations();
    const editorA = document.getElementById('global-annotation-editor');
    editorA.markerArea.state = oneMarkerState;
    editorA.markerArea.dispatchEvent(new Event('areastatechange'));
    const closePromise = window.saveAnnotations();
    await flushMicrotasks();

    prepareImageViewer();
    window.initImageAnnotation('g1', 'u2', 'grader1', 'student-b.png', 'student-b.png', 'token', false, {
        grader1: JSON.stringify(twoMarkerState),
    });
    await flushReady();
    window.addAnnotations();
    const editorB = document.getElementById('global-annotation-editor');

    firstSaveOptions.success({ status: 'success' });
    await closePromise;
    await flushMicrotasks();

    // Switching to image B and clicking Discard must restore image B's saved state, not image A's.
    [...document.querySelectorAll('button')].find((button) => button.textContent === 'Discard').click();
    await flushMicrotasks();
    expect(editorB.markerArea.getState()).toEqual(twoMarkerState);
});

test('flushes pending debounced edits on cleanup and before student navigation', async () => {
    jest.useFakeTimers();
    const ajax = jest.spyOn($, 'ajax').mockImplementation((options) => {
        options.success({ status: 'success' });
        return {};
    });

    window.addAnnotations();
    const editor = document.getElementById('global-annotation-editor');
    editor.markerArea.state = oneMarkerState;
    editor.markerArea.dispatchEvent(new Event('areastatechange'));

    // Cleanup before the 600ms debounce must still persist image u1's edit.
    window.cleanupAnnotationEditor();
    await flushMicrotasks();

    expect(ajax).toHaveBeenCalledTimes(1);
    expect(ajax.mock.calls[0][0].data.user_id).toBe('u1');
    expect(JSON.parse(ajax.mock.calls[0][0].data.annotations)).toEqual(oneMarkerState);

    window.addAnnotations();
    const nextEditor = document.getElementById('global-annotation-editor');
    nextEditor.markerArea.state = twoMarkerState;
    nextEditor.markerArea.dispatchEvent(new Event('areastatechange'));
    const flushed = await window.flushAnnotationSave();

    expect(flushed).toBe(true);
    expect(ajax).toHaveBeenCalledTimes(2);
    expect(JSON.parse(ajax.mock.calls[1][0].data.annotations)).toEqual(twoMarkerState);
});

test('clear with an open editor cancels autosave, stays unsaved, and can be saved or discarded', async () => {
    jest.useFakeTimers();
    jest.spyOn(window, 'confirm').mockReturnValue(true);
    const ajax = jest.spyOn($, 'ajax').mockImplementation((options) => {
        options.success({ status: 'success' });
        return {};
    });

    prepareImageViewer();
    window.initImageAnnotation('g1', 'u1', 'grader1', 'exam.png', 'exam.png', 'token', false, {
        grader1: JSON.stringify(oneMarkerState),
    });
    jest.advanceTimersByTime(0);
    await flushMicrotasks();

    window.addAnnotations();
    const editor = document.getElementById('global-annotation-editor');
    editor.markerArea.state = twoMarkerState;
    editor.markerArea.dispatchEvent(new Event('areastatechange'));

    window.clearAnnotations();
    jest.advanceTimersByTime(1000);
    await flushMicrotasks();

    expect(ajax).not.toHaveBeenCalled();
    expect(document.getElementById('annotation-status').textContent).toBe('Annotations cleared (not saved)');
    expect(localStorage.getItem('image-annotation-active')).toBeNull();

    // Reopening and clicking Discard restores the pre-clear saved state.
    window.addAnnotations();
    [...document.querySelectorAll('button')].find((button) => button.textContent === 'Discard').click();
    await flushMicrotasks();
    expect(document.getElementById('global-annotation-editor').markerArea.getState()).toEqual(oneMarkerState);

    // Clearing and explicitly calling Save persists the empty marker list.
    window.clearAnnotations();
    await window.saveAnnotations();
    expect(ajax).toHaveBeenCalledTimes(1);
    expect(JSON.parse(ajax.mock.calls[0][0].data.annotations).markers).toEqual([]);
});

test('discard waits for an in-flight save before restoring the baseline', async () => {
    let pendingSave;
    jest.spyOn($, 'ajax').mockImplementation((options) => {
        pendingSave = options;
        return {};
    });

    prepareImageViewer();
    window.initImageAnnotation('g1', 'u1', 'grader1', 'exam.png', 'exam.png', 'token', false, {
        grader1: JSON.stringify(oneMarkerState),
    });
    await flushReady();

    window.addAnnotations();
    const editor = document.getElementById('global-annotation-editor');
    editor.markerArea.state = twoMarkerState;
    editor.markerArea.dispatchEvent(new Event('areastatechange'));
    void window.saveAnnotations();
    await flushMicrotasks();

    [...document.querySelectorAll('button')].find((button) => button.textContent === 'Discard').click();
    await flushMicrotasks();
    // Editor stays open while the in-flight save is still pending.
    expect(document.getElementById('global-annotation-editor-wrapper').style.display).toBe('flex');

    pendingSave.success({ status: 'success' });
    await flushMicrotasks();

    // Baseline is updated to the save that succeeded on the server, keeping client and server in sync.
    expect(editor.markerArea.getState()).toEqual(twoMarkerState);
    expect(document.getElementById('global-annotation-editor-wrapper').style.display).toBe('none');
});

test('Done closes immediately when clean and stays open if saving fails', async () => {
    jest.spyOn($, 'ajax').mockImplementation((options) => {
        options.error({}, 'error', 'Network down');
        return {};
    });

    window.addAnnotations();
    [...document.querySelectorAll('button')].find((button) => button.textContent === 'Done').click();
    await flushMicrotasks();
    expect(document.getElementById('global-annotation-editor-wrapper').style.display).toBe('none');

    window.addAnnotations();
    const editor = document.getElementById('global-annotation-editor');
    editor.markerArea.state = oneMarkerState;
    editor.markerArea.dispatchEvent(new Event('areastatechange'));
    [...document.querySelectorAll('button')].find((button) => button.textContent === 'Done').click();
    await flushMicrotasks();

    expect(document.getElementById('global-annotation-editor-wrapper').style.display).toBe('flex');
    expect(document.getElementById('annotation-editor-status').textContent).toContain('Network down');
});

test('stays usable when localStorage throws', () => {
    jest.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
        throw new DOMException('Blocked', 'SecurityError');
    });
    jest.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
        throw new DOMException('Blocked', 'SecurityError');
    });
    jest.spyOn(Storage.prototype, 'removeItem').mockImplementation(() => {
        throw new DOMException('Blocked', 'SecurityError');
    });

    expect(() => window.addAnnotations()).not.toThrow();
    expect(document.getElementById('global-annotation-editor')).toBeInstanceOf(MockAnnotationEditor);
});
