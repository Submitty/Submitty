import '../../ts/ImageAnnotationEmbedded';

const initialState = { width: 200, height: 100, markers: [] };

class MockMarkerArea extends HTMLElement {
    state = { ...initialState };
    createdMarkers = [];
    selectedMode = false;
    deletedSelectedMarkers = false;

    getState() {
        return this.state;
    }

    restoreState(state) {
        this.state = state;
    }

    createMarker(type) {
        this.createdMarkers.push(type);
    }

    switchToSelectMode() {
        this.selectedMode = true;
    }

    deleteSelectedMarkers() {
        this.deletedSelectedMarkers = true;
    }

    undo() {}
    redo() {}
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

beforeEach(async () => {
    window.cleanupAnnotationEditor();
    localStorage.clear();
    prepareImageViewer();
    Object.defineProperty(window, 'markerjs3', {
        configurable: true,
        value: {
            MarkerArea: MockMarkerArea,
            MarkerView: class extends HTMLElement {
                show() {}
            },
            Renderer: class {},
        },
    });
    window.initImageAnnotation('g1', 'u1', 'grader1', 'exam.png', 'exam.png', 'token', false, {
        grader1: JSON.stringify(initialState),
    });
    await new Promise((resolve) => setTimeout(resolve, 0));
});

afterEach(() => {
    window.cleanupAnnotationEditor();
    delete window.markerjs3;
});

test('opens a docked editor and restores the saved annotation tool', () => {
    localStorage.setItem('image-annotation-tool', 'ArrowMarker');

    window.addAnnotations();

    const editor = document.querySelector('#global-annotation-editor-canvas > *');
    expect(editor).toBeInstanceOf(MockMarkerArea);
    expect(document.getElementById('global-annotation-editor-wrapper').parentElement.id).toBe('image-viewer');
    expect(editor.createdMarkers).toEqual(['ArrowMarker']);
    expect(localStorage.getItem('image-annotation-active')).toBe('true');
});

test('remembers the selected tool and supports deleting a selected mark', () => {
    window.addAnnotations();

    const editor = document.querySelector('#global-annotation-editor-canvas > *');
    document.querySelector('[data-annotation-tool="FreehandMarker"]').click();
    expect(editor.createdMarkers).toContain('FreehandMarker');
    expect(localStorage.getItem('image-annotation-tool')).toBe('FreehandMarker');

    document.querySelector('[data-annotation-tool="select"]').click();
    expect(editor.selectedMode).toBe(true);

    [...document.querySelectorAll('button')].find((button) => button.textContent === 'Delete selected').click();
    expect(editor.deletedSelectedMarkers).toBe(true);
});

test('reopens annotation mode for the next student with the remembered tool', async () => {
    localStorage.setItem('image-annotation-active', 'true');
    localStorage.setItem('image-annotation-tool', 'FreehandMarker');

    window.initImageAnnotation('g1', 'u2', 'grader1', 'next-exam.png', 'next-exam.png', 'token', false, {
        grader1: JSON.stringify(initialState),
    });
    await new Promise((resolve) => setTimeout(resolve, 0));

    const editor = document.querySelector('#global-annotation-editor-canvas > *');
    expect(editor).toBeInstanceOf(MockMarkerArea);
    expect(editor.createdMarkers).toEqual(['FreehandMarker']);
});

test('automatically saves when the annotation state changes', async () => {
    const ajax = jest.spyOn($, 'ajax').mockImplementation((options) => {
        options.success({ status: 'success' });
        return {};
    });

    window.addAnnotations();
    const editor = document.querySelector('#global-annotation-editor-canvas > *');
    editor.state = { width: 201, height: 100, markers: [] };
    editor.dispatchEvent(new Event('areastatechange'));

    await new Promise((resolve) => setTimeout(resolve, 650));

    expect(ajax).toHaveBeenCalledWith(expect.objectContaining({
        type: 'POST',
        data: expect.objectContaining({
            annotations: JSON.stringify(editor.state),
        }),
    }));
});
