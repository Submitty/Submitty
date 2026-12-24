import '../../ts/ImageAnnotationEmbedded';

const initialState = { width: 200, height: 100, markers: [] };
const oneMarkerState = {
    width: 200,
    height: 100,
    markers: [{ typeName: 'FreehandMarker', id: 'm1' }],
};

class MockMarkerArea extends HTMLElement {
    constructor() {
        super();
        this.state = { width: 200, height: 100, markers: [] };
        this.editors = [];
        this.selectedMarkerEditors = [];
    }

    getState() {
        return JSON.parse(JSON.stringify(this.state));
    }

    restoreState(state) {
        this.state = JSON.parse(JSON.stringify(state));
        this.editors = (this.state.markers || []).map((marker) => ({ marker }));
        this.selectedMarkerEditors = [];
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

async function flushReady() {
    await new Promise((resolve) => $(() => setTimeout(resolve, 0)));
    await Promise.resolve();
}

beforeEach(async () => {
    window.cleanupAnnotationEditor();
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
    jest.restoreAllMocks();
    window.cleanupAnnotationEditor();
    delete window.markerjs3;
    delete window.markerjsUI;
});

test('opens a docked AnnotationEditor inside #image-viewer with visible status and auto-zoom', () => {
    window.addAnnotations();

    const editor = document.getElementById('global-annotation-editor');
    expect(editor).toBeInstanceOf(MockAnnotationEditor);
    expect(document.getElementById('global-annotation-editor-wrapper').parentElement.id).toBe('image-viewer');
    expect(document.getElementById('annotation-editor-status')).not.toBeNull();
    expect(editor.settings.autoZoomIn).toBe(true);
    expect(editor.settings.autoZoomOut).toBe(true);
});

test('Discard restores the saved baseline and Done keeps edits in the view', async () => {
    prepareImageViewer();
    window.initImageAnnotation('g1', 'u1', 'grader1', 'exam.png', 'exam.png', 'token', false, {
        grader1: JSON.stringify(oneMarkerState),
    });
    await flushReady();

    window.addAnnotations();
    const editor = document.getElementById('global-annotation-editor');
    editor.markerArea.state = initialState;

    [...document.querySelectorAll('button')].find((button) => button.textContent === 'Discard').click();
    expect(document.getElementById('global-annotation-editor-wrapper').style.display).toBe('none');
    expect(document.getElementById('annotation-editor-status').textContent).toBe('Unsaved annotation changes discarded');
    expect(document.getElementById('annotation-status').textContent).toBe('Unsaved annotation changes discarded');

    window.addAnnotations();
    expect(document.getElementById('global-annotation-editor').markerArea.getState()).toEqual(oneMarkerState);

    document.getElementById('global-annotation-editor').markerArea.state = initialState;
    [...document.querySelectorAll('button')].find((button) => button.textContent === 'Done').click();
    expect(document.getElementById('global-annotation-editor-wrapper').style.display).toBe('none');

    window.addAnnotations();
    expect(document.getElementById('global-annotation-editor').markerArea.getState()).toEqual(initialState);
});

test('header Save captures live editor state and ignores stale session responses', async () => {
    let firstOptions;
    jest.spyOn($, 'ajax').mockImplementation((options) => {
        firstOptions = options;
        return {};
    });

    window.addAnnotations();
    document.getElementById('global-annotation-editor').markerArea.state = oneMarkerState;
    [...document.querySelectorAll('button')].find((button) => button.textContent === 'Save').click();
    expect(JSON.parse(firstOptions.data.annotations)).toEqual(oneMarkerState);

    prepareImageViewer();
    window.initImageAnnotation('g1', 'u2', 'grader1', 'student-b.png', 'student-b.png', 'token', false, {
        grader1: JSON.stringify(initialState),
    });
    await flushReady();

    firstOptions.success({ status: 'success' });
    window.addAnnotations();
    [...document.querySelectorAll('button')].find((button) => button.textContent === 'Discard').click();
    window.addAnnotations();
    expect(document.getElementById('global-annotation-editor').markerArea.getState()).toEqual(initialState);
});

test('treats empty states with version field as clean', () => {
    window.addAnnotations();
    document.getElementById('global-annotation-editor').markerArea.state = {
        width: 200,
        height: 100,
        version: 3,
        markers: [],
    };
    expect(window.hasUnsavedImageAnnotations()).toBe(false);
});

test('Clear removes open editor so subsequent Save posts cleared state', () => {
    jest.spyOn(window, 'confirm').mockReturnValue(true);
    const ajax = jest.spyOn($, 'ajax').mockImplementation((options) => {
        options.success({ status: 'success' });
        return {};
    });

    window.addAnnotations();
    document.getElementById('global-annotation-editor').markerArea.state = oneMarkerState;
    window.clearAnnotations();
    expect(document.getElementById('global-annotation-editor')).toBeNull();

    window.saveAnnotations();
    expect(JSON.parse(ajax.mock.calls[0][0].data.annotations)).toBeNull();
});

test('stale session save response does not clear new session saveInFlight lock', async () => {
    const calls = [];
    jest.spyOn($, 'ajax').mockImplementation((options) => {
        calls.push(options);
        return {};
    });

    window.addAnnotations();
    document.getElementById('global-annotation-editor').markerArea.state = oneMarkerState;
    window.saveAnnotations();

    prepareImageViewer();
    window.initImageAnnotation('g1', 'u2', 'grader1', 'student-b.png', 'student-b.png', 'token', false, {
        grader1: JSON.stringify(initialState),
    });
    await flushReady();
    window.addAnnotations();
    window.saveAnnotations();
    expect(calls).toHaveLength(2);

    // Session A finishes late; session B must remain locked against overlapping saves.
    calls[0].success({ status: 'success' });
    window.saveAnnotations();
    expect(calls).toHaveLength(2);
});
