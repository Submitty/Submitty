// Import utility functions
import { buildCourseUrl } from './utils/server';
import type { AnnotationState, MarkerView } from '@markerjs/markerjs3';
import type { AnnotationEditor } from '@markerjs/markerjs-ui';

declare global {
    interface Window {
        initImageAnnotation(gId: string, uId: string, grId: string, fname: string, fPath: string, token: string, isStud: boolean, allAnnotations?: Record<string, AnnotationState | string>): void;
        addAnnotations(): void;
        saveAnnotations(): Promise<boolean>;
        flushAnnotationSave(): Promise<boolean>;
        deleteSelectedAnnotationMarkers(): boolean;
        clearAnnotations(): void;
        downloadImage(): void;
        cleanupAnnotationEditor(): void;
        quickDownload(gradeable_id: string, filename: string, path: string, anon_path: string): Promise<void>;
        generateDataURL(gradeable_id: string, filename: string, path: string, anon_path: string): Promise<AnnotatedView[] | null>;
        popupAnnotatedImage(gradeable_id: string, filename: string, path: string, anon_path: string): Promise<void>;
        zoomImage(delta: number): boolean;
        initImageZoom(): void;
    }
}

// Interface for API response
interface ApiResponse {
    status: string;
    message?: string;
}

// Interface for annotation data
interface AnnotationData {
    user_id: string;
    grader_id: string;
    filename: string;
    file_path: string;
    annotations: string;
    csrf_token: string;
}

// Image annotation manager class to encapsulate all state
// TODO: Clean up what we store here, and evaluate if a global variable like this is even a good approach.
class AnnotationManager {
    currentAnnotations: AnnotationState | null;
    originalImg: HTMLImageElement | null;
    annotatedImageDataUrl: string | null;
    gradeableId: string;
    userId: string;
    graderId: string;
    filename: string;
    filePath: string;
    csrfToken: string;
    isStudent: boolean;
    globalAnnotationEditor: AnnotationEditor | null;
    savedAnnotations: AnnotationState | null;
    saveTimer: number | null;
    sessionId: number;
    editVersion: number;
    isDirty: boolean;
    hasUnsavedClear: boolean;
    isDiscarding: boolean;
    editorStateReady: boolean;
    eraserMode: boolean;
    suppressStateEvents: boolean;

    constructor() {
        this.currentAnnotations = null;
        this.originalImg = null;
        this.annotatedImageDataUrl = null;
        this.gradeableId = '';
        this.userId = '';
        this.graderId = '';
        this.filename = '';
        this.filePath = '';
        this.csrfToken = '';
        this.isStudent = false;
        this.globalAnnotationEditor = null;
        this.savedAnnotations = null;
        this.saveTimer = null;
        this.sessionId = 0;
        this.editVersion = 0;
        this.isDirty = false;
        this.hasUnsavedClear = false;
        this.isDiscarding = false;
        this.editorStateReady = false;
        this.eraserMode = false;
        this.suppressStateEvents = false;
    }

    reset(): void {
        if (this.saveTimer !== null) {
            window.clearTimeout(this.saveTimer);
        }
        this.currentAnnotations = null;
        this.originalImg = null;
        this.annotatedImageDataUrl = null;
        this.gradeableId = '';
        this.userId = '';
        this.graderId = '';
        this.filename = '';
        this.filePath = '';
        this.csrfToken = '';
        this.isStudent = false;
        this.globalAnnotationEditor = null;
        this.savedAnnotations = null;
        this.saveTimer = null;
        this.editVersion = 0;
        this.isDirty = false;
        this.hasUnsavedClear = false;
        this.isDiscarding = false;
        this.editorStateReady = false;
        this.eraserMode = false;
        this.suppressStateEvents = false;
    }
}

// Single instance to manage the current image annotation state
const annotationManager: AnnotationManager = new AnnotationManager();

// Serializes annotation POSTs so older snapshots cannot overwrite newer ones.
let saveQueue: Promise<boolean> = Promise.resolve(true);

const ANNOTATION_TOOL_KEY = 'image-annotation-tool';
const ANNOTATION_ACTIVE_KEY = 'image-annotation-active';
const AUTOSAVE_DELAY_MS = 600;

// Built-in marker types that can be recreated purely from their typeName.
// CustomImageMarker requires icon SVG metadata so it is intentionally excluded.
const RESTORABLE_ANNOTATION_TOOLS = new Set<string>([
    'FreehandMarker',
    'HighlighterMarker',
    'FrameMarker',
    'CoverMarker',
    'HighlightMarker',
    'EllipseFrameMarker',
    'EllipseMarker',
    'ArrowMarker',
    'LineMarker',
    'MeasurementMarker',
    'CurveMarker',
    'TextMarker',
    'CalloutMarker',
    'CaptionFrameMarker',
    'PolygonMarker',
]);

function createEmptyState(): AnnotationState {
    return {
        width: annotationManager.originalImg?.naturalWidth || 600,
        height: annotationManager.originalImg?.naturalHeight || 800,
        markers: [],
    };
}

function cloneState(state: AnnotationState | null): AnnotationState | null {
    if (!state) {
        return null;
    }
    return JSON.parse(JSON.stringify(state)) as AnnotationState;
}

function parseAnnotationState(raw: AnnotationState | string | undefined): AnnotationState {
    if (!raw) {
        return createEmptyState();
    }
    if (typeof raw === 'string') {
        return JSON.parse(raw) as AnnotationState;
    }
    return cloneState(raw) ?? createEmptyState();
}

function clearSaveTimer(): void {
    if (annotationManager.saveTimer !== null) {
        window.clearTimeout(annotationManager.saveTimer);
        annotationManager.saveTimer = null;
    }
}

function setAnnotationStatus(message: string, color: string): void {
    $('#annotation-status').text(message).css('color', color);
    $('#annotation-editor-status').text(message).css('color', color);
}

function setAnnotationActiveFlag(active: boolean): void {
    try {
        if (active) {
            localStorage.setItem(ANNOTATION_ACTIVE_KEY, 'true');
        }
        else {
            localStorage.removeItem(ANNOTATION_ACTIVE_KEY);
        }
    }
    catch {
        // Automatic reopening is a convenience; annotation still works without storage.
    }
}

function shouldReopenAnnotationEditor(): boolean {
    try {
        return localStorage.getItem(ANNOTATION_ACTIVE_KEY) === 'true';
    }
    catch {
        return false;
    }
}

function getSavedAnnotationTool(): string | null {
    try {
        const savedTool = localStorage.getItem(ANNOTATION_TOOL_KEY);
        return savedTool && RESTORABLE_ANNOTATION_TOOLS.has(savedTool) ? savedTool : null;
    }
    catch {
        return null;
    }
}

function saveAnnotationTool(tool: string): void {
    if (!RESTORABLE_ANNOTATION_TOOLS.has(tool)) {
        return;
    }
    try {
        localStorage.setItem(ANNOTATION_TOOL_KEY, tool);
    }
    catch {
        // The editor remains usable when browser storage is unavailable.
    }
}

function setEraserMode(enabled: boolean): void {
    annotationManager.eraserMode = enabled;
    const eraserButton = document.querySelector<HTMLButtonElement>('[data-annotation-action="eraser"]');
    if (eraserButton) {
        eraserButton.classList.toggle('active', enabled);
        eraserButton.setAttribute('aria-pressed', enabled ? 'true' : 'false');
    }
    const wrapper = document.getElementById('global-annotation-editor-wrapper');
    wrapper?.classList.toggle('eraser-mode', enabled);

    if (enabled) {
        annotationManager.globalAnnotationEditor?.markerArea?.switchToSelectMode();
        setAnnotationStatus('Eraser active — click a mark to erase it', 'blue');
    }
}

function deleteSelectedAnnotationMarkers(): boolean {
    const markerArea = annotationManager.globalAnnotationEditor?.markerArea;
    if (!markerArea || markerArea.selectedMarkerEditors.length === 0) {
        return false;
    }
    markerArea.deleteSelectedMarkers();
    return true;
}

function hideEditorWrapper(also_remove = false): void {
    const editorWrapper = document.getElementById('global-annotation-editor-wrapper');
    if (editorWrapper) {
        editorWrapper.style.display = 'none';
        if (also_remove) {
            editorWrapper.remove();
        }
    }
}

function createToolbarButton(label: string, title: string, onClick: () => void, action?: string): HTMLButtonElement {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'annotation-editor-button';
    button.textContent = label;
    button.title = title;
    if (action) {
        button.dataset.annotationAction = action;
        button.setAttribute('aria-pressed', 'false');
    }
    button.addEventListener('click', onClick);
    return button;
}

function createEditorWrapper(): HTMLElement {
    const editorWrapper = document.createElement('div');
    editorWrapper.id = 'global-annotation-editor-wrapper';

    const editorPanel = document.createElement('section');
    editorPanel.id = 'global-annotation-editor-panel';
    editorPanel.setAttribute('aria-label', 'Image annotation editor');

    const header = document.createElement('div');
    header.className = 'annotation-editor-header';

    const headingGroup = document.createElement('div');
    headingGroup.className = 'annotation-editor-heading';
    const heading = document.createElement('strong');
    heading.textContent = 'Image annotations';
    const status = document.createElement('span');
    status.id = 'annotation-editor-status';
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    const existingStatus = document.getElementById('annotation-status');
    if (existingStatus && existingStatus.textContent) {
        status.textContent = existingStatus.textContent;
        status.style.color = existingStatus.style.color;
    }
    headingGroup.append(heading, status);

    const headerActions = document.createElement('div');
    headerActions.className = 'annotation-editor-header-actions';
    headerActions.append(
        createToolbarButton('Eraser', 'Click any annotation mark to erase it', () => {
            const nextEnabled = !annotationManager.eraserMode;
            setEraserMode(nextEnabled);
            if (!nextEnabled) {
                setAnnotationStatus('Eraser turned off', 'blue');
            }
        }, 'eraser'),
        createToolbarButton('Save', 'Save annotations', () => {
            void saveAnnotations();
        }),
        createToolbarButton('Discard', 'Discard unsaved annotation changes', () => {
            closeAnnotationEditor(true);
        }),
        createToolbarButton('Done', 'Save and close the annotation editor', () => {
            closeAnnotationEditor(false);
        }),
    );
    header.append(headingGroup, headerActions);

    editorPanel.append(header);
    if (annotationManager.globalAnnotationEditor) {
        editorPanel.appendChild(annotationManager.globalAnnotationEditor);
    }
    editorWrapper.appendChild(editorPanel);
    const imageViewer = document.getElementById('image-viewer');
    (imageViewer ?? document.body).appendChild(editorWrapper);
    editorWrapper.style.display = 'flex';
    return editorWrapper;
}

function finishCloseEditor(): void {
    clearSaveTimer();
    setEraserMode(false);
    annotationManager.editorStateReady = false;
    setAnnotationActiveFlag(false);
    // Hide rather than remove so the existing editor lifecycle stays intact until cleanup.
    hideEditorWrapper(false);
    annotationManager.globalAnnotationEditor = null;
    restoreOriginalImage();
    if (annotationManager.currentAnnotations) {
        renderAnnotationsOnImage();
    }
}

function closeAnnotationEditor(discard = false): void {
    if (annotationManager.isDiscarding) {
        return;
    }
    const requestSessionId = annotationManager.sessionId;

    if (discard) {
        clearSaveTimer();
        annotationManager.isDiscarding = true;
        setEraserMode(false);

        // Let any already-dispatched save settle so Discard restores the true server baseline.
        void saveQueue.then(() => {
            if (requestSessionId !== annotationManager.sessionId) {
                return;
            }
            const baseline = cloneState(annotationManager.savedAnnotations);
            annotationManager.currentAnnotations = baseline;
            annotationManager.isDirty = false;
            annotationManager.hasUnsavedClear = false;
            annotationManager.editVersion += 1;
            annotationManager.isDiscarding = false;

            const editor = annotationManager.globalAnnotationEditor;
            if (editor?.markerArea) {
                annotationManager.suppressStateEvents = true;
                try {
                    editor.markerArea.restoreState(baseline ?? createEmptyState(), false);
                }
                finally {
                    annotationManager.suppressStateEvents = false;
                }
            }

            finishCloseEditor();
            setAnnotationStatus('Unsaved annotation changes discarded', 'blue');
        });
        return;
    }

    void queueAnnotationSave({ onlyIfDirty: true }).then((saved) => {
        if (saved && requestSessionId === annotationManager.sessionId) {
            finishCloseEditor();
        }
    });
}

function scheduleAutosave(markerArea: AnnotationEditor['markerArea']): void {
    if (annotationManager.suppressStateEvents || annotationManager.isDiscarding) {
        return;
    }
    annotationManager.currentAnnotations = markerArea.getState();
    annotationManager.editVersion += 1;
    annotationManager.isDirty = true;
    annotationManager.hasUnsavedClear = false;
    setAnnotationStatus('Changes will be saved automatically', 'blue');
    clearSaveTimer();
    annotationManager.saveTimer = window.setTimeout(() => {
        annotationManager.saveTimer = null;
        void queueAnnotationSave({ onlyIfDirty: true });
    }, AUTOSAVE_DELAY_MS);
}

function addAnnotations(): void {
    if (!annotationManager.originalImg) {
        console.error('No target image provided to addAnnotations');
        setAnnotationStatus('Error: No image available for annotation', 'red');
        return;
    }

    if (!annotationManager.originalImg.complete || !annotationManager.originalImg.naturalWidth) {
        console.warn('Image not yet loaded, cannot add annotations');
        setAnnotationStatus('Error: Image not loaded yet', 'red');
        return;
    }

    try {
        if (typeof window.markerjsUI === 'undefined' || !window.markerjsUI.AnnotationEditor) {
            console.error('markerjsUI AnnotationEditor is not loaded');
            setAnnotationStatus('Error: MarkerJS-UI library not loaded', 'red');
            return;
        }

        cleanupAnnotationEditor();

        const editorSessionId = annotationManager.sessionId;
        const editor = new window.markerjsUI.AnnotationEditor();
        editor.id = 'global-annotation-editor';
        editor.targetImage = annotationManager.originalImg;
        editor.settings.autoZoomIn = true;
        editor.settings.autoZoomOut = true;
        editor.settings.renderOnSave = true;
        editor.settings.rendererSettings.naturalSize = true;
        editor.settings.rendererSettings.imageType = 'image/png';
        editor.settings.rendererSettings.imageQuality = 1;
        editor.settings.rendererSettings.markersOnly = false;

        annotationManager.globalAnnotationEditor = editor;
        annotationManager.eraserMode = false;
        annotationManager.isDiscarding = false;

        const stateToRestore = cloneState(annotationManager.currentAnnotations);
        annotationManager.editorStateReady = stateToRestore === null;

        let isUndoRestore = false;
        let toolRestored = false;
        const markerArea = editor.markerArea;

        const restoreSavedTool = () => {
            if (toolRestored || annotationManager.globalAnnotationEditor !== editor || editorSessionId !== annotationManager.sessionId) {
                return;
            }
            toolRestored = true;
            const savedTool = getSavedAnnotationTool();
            if (savedTool) {
                markerArea.createMarker(savedTool);
            }
        };

        // markerjs3's undo() calls restoreState(prev, false), which emits 'arearestorestate'
        // instead of 'areastatechange'. Wrap undo so undone states still autosave.
        const originalUndo = markerArea.undo.bind(markerArea);
        markerArea.undo = () => {
            isUndoRestore = true;
            try {
                originalUndo();
            }
            finally {
                isUndoRestore = false;
            }
        };

        markerArea.addEventListener('areashow', () => {
            if (annotationManager.globalAnnotationEditor !== editor || editorSessionId !== annotationManager.sessionId) {
                return;
            }
            if (stateToRestore === null) {
                annotationManager.editorStateReady = true;
                restoreSavedTool();
            }
        });

        markerArea.addEventListener('arearestorestate', () => {
            if (annotationManager.globalAnnotationEditor !== editor || editorSessionId !== annotationManager.sessionId) {
                return;
            }
            if (isUndoRestore) {
                scheduleAutosave(markerArea);
                return;
            }
            if (!annotationManager.editorStateReady) {
                annotationManager.editorStateReady = true;
                restoreSavedTool();
            }
        });

        markerArea.addEventListener('areastatechange', () => {
            if (annotationManager.globalAnnotationEditor !== editor || editorSessionId !== annotationManager.sessionId) {
                return;
            }
            if (!annotationManager.editorStateReady) {
                return;
            }
            scheduleAutosave(markerArea);
        });

        markerArea.addEventListener('markercreating', (event) => {
            if (annotationManager.globalAnnotationEditor !== editor || editorSessionId !== annotationManager.sessionId) {
                return;
            }
            const markerType = event.detail?.markerEditor?.marker?.typeName;
            if (markerType) {
                setEraserMode(false);
                saveAnnotationTool(markerType);
            }
        });

        markerArea.addEventListener('markerselect', (event) => {
            if (
                !annotationManager.eraserMode
                || annotationManager.globalAnnotationEditor !== editor
                || editorSessionId !== annotationManager.sessionId
            ) {
                return;
            }
            const markerEditor = event.detail?.markerEditor;
            if (!markerEditor) {
                return;
            }
            // Defer deletion until MarkerArea finishes selecting the clicked marker.
            queueMicrotask(() => {
                if (
                    annotationManager.eraserMode
                    && annotationManager.globalAnnotationEditor === editor
                    && editorSessionId === annotationManager.sessionId
                    && markerArea.editors.includes(markerEditor)
                ) {
                    markerArea.deleteMarker(markerEditor);
                }
            });
        });

        editor.addEventListener('editorsave', (event) => {
            if (annotationManager.globalAnnotationEditor !== editor || editorSessionId !== annotationManager.sessionId) {
                return;
            }
            const detail = event.detail;
            if (detail.dataUrl && !annotationManager.isDirty && !annotationManager.isDiscarding) {
                annotationManager.annotatedImageDataUrl = detail.dataUrl;
            }
            closeAnnotationEditor(false);
        });

        editor.addEventListener('editorclose', () => {
            if (annotationManager.globalAnnotationEditor !== editor || editorSessionId !== annotationManager.sessionId) {
                return;
            }
            closeAnnotationEditor(true);
        });

        if (stateToRestore !== null) {
            markerArea.restoreState(stateToRestore, false);
        }

        createEditorWrapper();
        setAnnotationActiveFlag(true);
    }
    catch (error) {
        console.error('Error opening annotation editor:', error);
        setAnnotationStatus(`Error opening annotation editor: ${(error as Error).message}`, 'red');
    }
}

function queueAnnotationSave(options: { onlyIfDirty?: boolean } = {}): Promise<boolean> {
    clearSaveTimer();

    if (annotationManager.globalAnnotationEditor?.markerArea && annotationManager.editorStateReady) {
        annotationManager.currentAnnotations = annotationManager.globalAnnotationEditor.markerArea.getState();
    }

    if (options.onlyIfDirty && !annotationManager.isDirty) {
        return saveQueue;
    }

    if (!annotationManager.currentAnnotations) {
        return Promise.resolve(false);
    }

    const requestSessionId = annotationManager.sessionId;
    const requestEditVersion = annotationManager.editVersion;
    const stateToSave = JSON.parse(JSON.stringify(annotationManager.currentAnnotations)) as AnnotationState;
    const annotationData: AnnotationData = {
        user_id: annotationManager.userId,
        grader_id: annotationManager.graderId,
        filename: annotationManager.filename,
        file_path: annotationManager.filePath,
        annotations: JSON.stringify(stateToSave),
        csrf_token: annotationManager.csrfToken,
    };
    const saveUrl = buildCourseUrl(['gradeable', annotationManager.gradeableId, 'img', 'annotations']);

    const send = () => new Promise<boolean>((resolve) => {
        $.ajax({
            url: saveUrl,
            type: 'POST',
            data: annotationData,
            dataType: 'json',
            success: function (response: ApiResponse) {
                const isCurrentSession = requestSessionId === annotationManager.sessionId;
                if (response.status === 'success') {
                    if (isCurrentSession) {
                        annotationManager.savedAnnotations = stateToSave;
                        const isLatestEdit = requestEditVersion === annotationManager.editVersion;
                        if (isLatestEdit) {
                            annotationManager.isDirty = false;
                            annotationManager.hasUnsavedClear = false;
                        }
                        if (!annotationManager.hasUnsavedClear && isLatestEdit) {
                            if (stateToSave.markers.length > 0) {
                                void generateAnnotatedImageDataURL(requestSessionId, stateToSave, requestEditVersion);
                            }
                            else {
                                annotationManager.annotatedImageDataUrl = null;
                            }
                            setAnnotationStatus('Annotations saved successfully!', 'green');
                        }
                    }
                    resolve(true);
                }
                else {
                    if (isCurrentSession && !annotationManager.hasUnsavedClear) {
                        setAnnotationStatus(`Error saving annotations: ${response.message || 'Unknown error'}`, 'red');
                    }
                    resolve(false);
                }
            },
            error: function (xhr: unknown, status: string, error: string) {
                if (requestSessionId === annotationManager.sessionId && !annotationManager.hasUnsavedClear) {
                    setAnnotationStatus(`Error saving annotations: ${error}`, 'red');
                }
                resolve(false);
            },
        });
    });

    const requestPromise = saveQueue.then(send, send);
    saveQueue = requestPromise.then(() => true, () => true);
    return requestPromise;
}

function saveAnnotations(): Promise<boolean> {
    return queueAnnotationSave({ onlyIfDirty: false });
}

function flushAnnotationSave(): Promise<boolean> {
    if (annotationManager.saveTimer !== null || (annotationManager.isDirty && !annotationManager.hasUnsavedClear)) {
        return queueAnnotationSave({ onlyIfDirty: true });
    }
    return saveQueue;
}

function clearAnnotations(): void {
    if (confirm('Are you sure you want to clear all annotations?')) {
        // Cancel any pending autosave so clearing stays unsaved until Save or Done/OK.
        clearSaveTimer();

        const clearedState = createEmptyState();
        annotationManager.currentAnnotations = clearedState;
        annotationManager.annotatedImageDataUrl = null;
        annotationManager.hasUnsavedClear = true;
        annotationManager.isDirty = true;
        annotationManager.editVersion += 1;

        const editor = annotationManager.globalAnnotationEditor;
        if (editor?.markerArea) {
            annotationManager.suppressStateEvents = true;
            try {
                editor.markerArea.restoreState(clearedState, false);
            }
            finally {
                annotationManager.suppressStateEvents = false;
            }
        }

        setEraserMode(false);
        annotationManager.editorStateReady = false;
        annotationManager.globalAnnotationEditor = null;
        hideEditorWrapper();
        setAnnotationActiveFlag(false);
        restoreOriginalImage();

        setAnnotationStatus('Annotations cleared (not saved)', 'red');
    }
}

function downloadImage(): void {
    if (!annotationManager.originalImg) {
        console.error('No image available for download');
        alert('Error: No image available for download');
        return;
    }

    if (annotationManager.annotatedImageDataUrl && annotationManager.currentAnnotations && annotationManager.currentAnnotations.markers && annotationManager.currentAnnotations.markers.length > 0) {
        // Download annotated version
        const downloadFilename = generateAnnotatedFilename(annotationManager.filename);
        triggerDownload(annotationManager.annotatedImageDataUrl, downloadFilename);
    }
    else {
        // No annotations, download original image
        triggerDownload(annotationManager.originalImg.src, annotationManager.filename);
    }
}

// Todo: If we get rid of our global variable, we can also probably refactor this and move some of it to ta-grading.ts
function cleanupAnnotationEditor(): void {
    // Flush any pending debounced edit before clearing the editor and metadata.
    if (annotationManager.saveTimer !== null) {
        void queueAnnotationSave({ onlyIfDirty: true });
    }

    // Clear the global annotation editor reference and transient mode flags
    annotationManager.globalAnnotationEditor = null;
    annotationManager.eraserMode = false;
    annotationManager.editorStateReady = false;
    annotationManager.isDiscarding = false;

    // Hide and remove any existing annotation editor wrapper to ensure fresh start
    hideEditorWrapper(true);

    restoreOriginalImage();
}

// Swaps the MarkerView back out for the original image, keeping the current zoom
function restoreOriginalImage(): void {
    const markerView = document.getElementById('annotation-marker-view') as MarkerView | null;
    if (markerView && 'targetImage' in markerView && markerView.targetImage) {
        const originalImgElement: HTMLImageElement = markerView.targetImage;

        // Restore original properties
        if (originalImgElement.dataset.originalId) {
            originalImgElement.id = originalImgElement.dataset.originalId;
            originalImgElement.className = originalImgElement.dataset.originalClass || '';

            // Restore original size properties
            if (originalImgElement.dataset.originalWidth) {
                originalImgElement.style.width = originalImgElement.dataset.originalWidth;
            }
            if (originalImgElement.dataset.originalHeight) {
                originalImgElement.style.height = originalImgElement.dataset.originalHeight;
            }
        }

        // Replace MarkerView back with original image
        if (markerView.parentElement) {
            markerView.parentElement.replaceChild(originalImgElement, markerView);
        }

        // Update manager reference
        annotationManager.originalImg = originalImgElement;
        applyImageZoom();
    }
}

// Matches minScale/maxScale for PDFs in PDFEmbedded.js, which shares the zoom controls
const MIN_IMAGE_ZOOM = 1;
const MAX_IMAGE_ZOOM = 5;

// The original <img> holds the zoom state because it survives swaps with the MarkerView.
// Only the submission panel has zoom controls, so lookups are scoped to its #file-content.
function getZoomableImage(): { img: HTMLImageElement | null; markerView: MarkerView | null } {
    const markerView = document.querySelector<MarkerView>('#file-content #annotation-marker-view');
    const img = markerView?.targetImage ?? document.querySelector<HTMLImageElement>('#file-content #annotatable-image');
    return { img, markerView };
}

// The stylesheet fits the image into its box with object-fit: contain, so the box can be
// wider or taller than the image. The MarkerView would stretch the image to fill its box,
// so it gets the size of the image inside the box instead.
function getImageSizeInBox(img: HTMLImageElement, boxWidth: number, boxHeight: number): { width: number; height: number } {
    const scale = Math.min(boxWidth / img.naturalWidth, boxHeight / img.naturalHeight);
    return { width: img.naturalWidth * scale, height: img.naturalHeight * scale };
}

function getSavedImageZoom(): number {
    try {
        const zoom = Number(localStorage.getItem('image-scale'));
        if (Number.isFinite(zoom) && zoom >= MIN_IMAGE_ZOOM && zoom <= MAX_IMAGE_ZOOM) {
            return zoom;
        }
    }
    catch {
        // Use the default when browser storage is unavailable.
    }
    return MIN_IMAGE_ZOOM;
}

// The stylesheet only fits the plain image to the panel, so the MarkerView and a zoomed
// image are refitted when the panel is resized
let panelResizeObserver: ResizeObserver | null = null;

function initImageZoom(): void {
    const { img } = getZoomableImage();
    if (!img) {
        return;
    }

    panelResizeObserver?.disconnect();
    panelResizeObserver = new ResizeObserver(refitImage);
    panelResizeObserver.observe(document.getElementById('file-content')!);

    $('#file-zoom-display').text('100%');
    const restoreZoom = () => {
        // A previous image may finish loading after another file has been opened.
        if (getZoomableImage().img === img) {
            zoomImage(0);
        }
    };
    if (img.complete && img.naturalWidth) {
        restoreZoom();
    }
    else {
        img.addEventListener('load', restoreZoom, { once: true });
    }
}

// Returns false when no image is open, so the caller can zoom a PDF instead.
function zoomImage(delta: number): boolean {
    const { img, markerView } = getZoomableImage();
    if (!img) {
        return false;
    }
    // The fit size can't be measured until the image loads
    if (!img.naturalWidth) {
        return true;
    }

    // Record the size the image fits the panel at before the first zoom
    if (!img.dataset.fitWidth) {
        const computedStyle = getComputedStyle(markerView ?? img);
        img.dataset.fitWidth = computedStyle.width;
        img.dataset.fitHeight = computedStyle.height;
    }

    const zoom = Math.round((Number(img.dataset.zoom ?? getSavedImageZoom()) + delta) * 100) / 100;
    img.dataset.zoom = `${Math.min(MAX_IMAGE_ZOOM, Math.max(MIN_IMAGE_ZOOM, zoom))}`;
    applyImageZoom();
    try {
        localStorage.setItem('image-scale', img.dataset.zoom);
    }
    catch {
        // Zoom still works when browser storage is unavailable.
    }
    return true;
}

function applyImageZoom(): void {
    const { img, markerView } = getZoomableImage();
    if (!img?.dataset.fitWidth) {
        return;
    }

    const zoom = parseFloat(img.dataset.zoom!);
    const width = parseFloat(img.dataset.fitWidth) * zoom;
    const height = parseFloat(img.dataset.fitHeight!) * zoom;

    // At 100% the stylesheet fits the image to the panel
    const zoomed = zoom !== 1;
    img.style.maxWidth = img.style.maxHeight = zoomed ? 'none' : '';
    img.style.flex = zoomed ? 'none' : '';
    img.style.width = zoomed ? `${width}px` : '';
    img.style.height = zoomed ? `${height}px` : '';

    if (markerView) {
        const size = getImageSizeInBox(img, width, height);
        markerView.style.width = `${size.width}px`;
        markerView.style.height = `${size.height}px`;
        markerView.targetWidth = size.width;
        markerView.targetHeight = size.height;
        // Markers keep their old positions until the view is shown again
        if (annotationManager.currentAnnotations) {
            markerView.show(annotationManager.currentAnnotations);
        }
    }

    $('#file-zoom-display').text(`${Math.round(zoom * 100)}%`);
}

function refitImage(): void {
    const { img, markerView } = getZoomableImage();
    if (!img?.dataset.fitWidth) {
        return;
    }

    // Measure the size the stylesheet fits the plain image to, putting it in
    // place of the MarkerView for a moment
    img.removeAttribute('style');
    let width, height;
    if (markerView) {
        const display = markerView.style.display;
        markerView.style.display = 'none';
        markerView.before(img);
        ({ width, height } = getComputedStyle(img));
        img.remove();
        markerView.style.display = display;
    }
    else {
        ({ width, height } = getComputedStyle(img));
    }

    // A hidden panel has nothing to measure
    if (parseFloat(width) > 0) {
        img.dataset.fitWidth = width;
        img.dataset.fitHeight = height;
    }
    applyImageZoom();
}

function renderAnnotationsOnImage(): void {
    if (!annotationManager.originalImg) {
        console.error('No target image provided to renderAnnotationsOnImage');
        $('#annotation-status').text('Error: No image available for rendering').css('color', 'red');
        return;
    }

    if (!annotationManager.currentAnnotations || annotationManager.currentAnnotations.markers.length === 0) {
        return;
    }

    try {
        // Check if we already replaced the image with MarkerView
        const existingMarkerView: HTMLElement | null = document.getElementById('annotation-marker-view');
        if (existingMarkerView) {
            return;
        }

        // Store original image properties before replacing
        if (!annotationManager.originalImg.dataset.originalId) {
            annotationManager.originalImg.dataset.originalId = annotationManager.originalImg.id;
            annotationManager.originalImg.dataset.originalSrc = annotationManager.originalImg.src;
            annotationManager.originalImg.dataset.originalAlt = annotationManager.originalImg.alt;
            annotationManager.originalImg.dataset.originalClass = annotationManager.originalImg.className;
            annotationManager.originalImg.dataset.originalWidth = annotationManager.originalImg.style.width || '';
            annotationManager.originalImg.dataset.originalHeight = annotationManager.originalImg.style.height || '';
        }
        // Create MarkerView instance
        const markerView = new window.markerjs3.MarkerView();
        markerView.id = 'annotation-marker-view';
        markerView.className = annotationManager.originalImg.className; // Copy original classes
        markerView.targetImage = annotationManager.originalImg;

        // Get computed style dimensions to ensure proper scaling
        const computedStyle: CSSStyleDeclaration = getComputedStyle(annotationManager.originalImg);
        const size = getImageSizeInBox(annotationManager.originalImg, parseFloat(computedStyle.width), parseFloat(computedStyle.height));
        const displayWidth: number = size.width || annotationManager.originalImg.width || annotationManager.originalImg.naturalWidth;
        const displayHeight: number = size.height || annotationManager.originalImg.height || annotationManager.originalImg.naturalHeight;

        // Set target dimensions to match the displayed image size
        markerView.targetWidth = displayWidth;
        markerView.targetHeight = displayHeight;

        // Set zoom level to 1 to show image at natural scale within the target dimensions
        markerView.zoomLevel = 1;

        // Apply the original image's size to MarkerView container
        markerView.style.width = `${displayWidth}px`;
        markerView.style.height = `${displayHeight}px`;

        // Copy any additional inline styles for width/height if they exist
        if (annotationManager.originalImg.style.width) {
            markerView.style.width = annotationManager.originalImg.style.width;
        }
        if (annotationManager.originalImg.style.height) {
            markerView.style.height = annotationManager.originalImg.style.height;
        }

        // Replace the image with MarkerView
        if (annotationManager.originalImg.parentElement) {
            annotationManager.originalImg.parentElement.replaceChild(markerView, annotationManager.originalImg);
        }

        // Show the annotations
        markerView.show(annotationManager.currentAnnotations);
    }
    catch (error) {
        console.error('Error in renderAnnotationsOnImage:', error);
        $('#annotation-status').text(`Error rendering annotations: ${(error as Error).message}`).css('color', 'red');
    }
}

async function generateAnnotatedImageDataURL(
    expectedSessionId = annotationManager.sessionId,
    state = annotationManager.currentAnnotations,
    expectedEditVersion = annotationManager.editVersion,
): Promise<void> {
    if (!annotationManager.originalImg || !state) {
        return;
    }

    try {
        // Create a Renderer instance to generate the annotated image
        const renderer = new window.markerjs3.Renderer();
        renderer.targetImage = annotationManager.originalImg;

        // Generate the annotated image dataURL using the snapshot state
        const dataUrl: string = await renderer.rasterize(state);

        // Store the annotated image data URL only if the originating image/state is still active
        if (
            expectedSessionId === annotationManager.sessionId
            && expectedEditVersion === annotationManager.editVersion
            && !annotationManager.hasUnsavedClear
        ) {
            annotationManager.annotatedImageDataUrl = dataUrl;
        }
    }
    catch (error) {
        console.error('Error generating annotated image dataURL:', error);
    }
}
// Utility function to generate annotated filename
function generateAnnotatedFilename(originalFilename: string, suffix = ''): string {
    const nameParts = originalFilename.split('.');
    if (nameParts.length > 1) {
        const extension = nameParts.pop()!;
        return `${nameParts.join('.')}_annotated${suffix}.${extension}`;
    }
    else {
        return `${originalFilename}_annotated${suffix}.png`;
    }
}

// Utility function to trigger download with a data URL
function triggerDownload(dataUrl: string, filename: string): void {
    const link = document.createElement('a');
    link.href = dataUrl;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}

// One grader's annotations, labeled with the name the student may see
interface GraderAnnotations {
    label: string;
    annotations: string;
}

interface ImageData {
    image_url: string;
    annotations: GraderAnnotations[];
}

function fetchImageData(gradeable_id: string, filename: string, path: string, anon_path: string): ImageData | null {
    let result: ImageData | null = null;
    $.ajax({
        url: buildCourseUrl(['gradeable', gradeable_id, 'img']),
        type: 'GET',
        data: {
            gradeable_id: gradeable_id,
            filename: filename,
            path: path,
            anon_path: anon_path,
        },
        dataType: 'json',
        async: false,
        success: function (response: { status: string; message?: string; data?: ImageData }) {
            if (response.status === 'success') {
                result = response.data || null;
            }
            else {
                console.error('Failed to get image data:', response.message || 'Unknown error');
                result = null;
            }
        },
        error: function (xhr: unknown, status: string, error: string) {
            console.error('Error fetching image data:', error);
            result = null;
        },
    });

    return result;
}

// The image rendered with one grader's annotations, or all graders' combined
interface AnnotatedView {
    label: string;
    suffix: string;
    combined: boolean;
    dataUrl: string;
}

async function rasterizeAnnotations(targetImage: HTMLImageElement, annotationState: AnnotationState): Promise<string> {
    const renderer = new window.markerjs3.Renderer();
    renderer.targetImage = targetImage;
    renderer.naturalSize = true;
    return renderer.rasterize(annotationState);
}

// Returns one view per grader, plus a combined view when there are multiple graders.
async function generateDataURL(gradeable_id: string, filename: string, path: string, anon_path: string): Promise<AnnotatedView[] | null> {
    try {
        // Fetch image data from the API
        const imageData = fetchImageData(gradeable_id, filename, path, anon_path);
        if (!imageData) {
            console.error('Failed to fetch image data from API');
            return null;
        }

        const { image_url, annotations } = imageData;

        // Create a new image element to load the image from the provided URL
        const img = new Image();

        // Return a promise that resolves when the image is loaded and annotations are rendered
        return new Promise((resolve, reject) => {
            img.onload = async () => {
                try {
                    // Collect each grader's non-empty annotations, already sorted by grader ID in ImageController::showStudentImg
                    const graderStates: { label: string; state: AnnotationState }[] = [];
                    for (const { label, annotations: annotationsJson } of annotations) {
                        if (!annotationsJson || typeof annotationsJson !== 'string' || annotationsJson.trim() === '') {
                            continue;
                        }
                        try {
                            const annotationState = JSON.parse(annotationsJson) as AnnotationState;
                            if (Array.isArray(annotationState.markers) && annotationState.markers.length > 0) {
                                graderStates.push({ label, state: annotationState });
                            }
                        }
                        catch (parseError) {
                            console.warn(`Skipping annotations from ${label} that failed to parse:`, parseError);
                        }
                    }

                    if (graderStates.length === 0) {
                        reject(new Error('No annotations found.'));
                        return;
                    }

                    // File suffixes stay numbered since grader names can repeat or be unsafe in filenames
                    const views: AnnotatedView[] = [];
                    for (let index = 0; index < graderStates.length; index++) {
                        views.push({
                            label: graderStates[index].label,
                            suffix: graderStates.length > 1 ? `_grader${index + 1}` : '',
                            combined: false,
                            dataUrl: await rasterizeAnnotations(img, graderStates[index].state),
                        });
                    }

                    if (graderStates.length > 1) {
                        // Layer each grader's annotations onto the previous result
                        // Rendered separately since markers are positioned relative to their own state's width/height
                        let targetImage = img;
                        let dataUrl = '';
                        for (const { state: annotationState } of graderStates) {
                            dataUrl = await rasterizeAnnotations(targetImage, annotationState);

                            targetImage = new Image();
                            targetImage.src = dataUrl;
                            await targetImage.decode();
                        }
                        views.push({ label: 'All Graders', suffix: '_all', combined: true, dataUrl });
                    }
                    resolve(views);
                }
                catch (error) {
                    reject(error instanceof Error ? error : new Error(String(error)));
                }
            };

            img.onerror = () => {
                reject(new Error(`Failed to load image from URL: ${image_url}`));
            };

            // Set the image source to the URL provided by the API
            img.src = image_url;
        });
    }
    catch (error) {
        console.error('Error in generateDataURL:', error);
        return null;
    }
}

async function quickDownload(gradeable_id: string, filename: string, path: string, anon_path: string): Promise<void> {
    try {
        const views = await generateDataURL(gradeable_id, filename, path, anon_path);

        if (!views) {
            console.error('Failed to generate annotated image data URL');
            alert('Error: Failed to generate annotated image');
            return;
        }

        // Extract filename from file path
        const pathParts = path.split('/');
        const originalFilename = pathParts[pathParts.length - 1] || filename;

        if (views.length > 1) {
            openDownloadChooser(views, originalFilename);
            return;
        }

        // Generate annotated filename and trigger download
        const downloadFilename = generateAnnotatedFilename(originalFilename);
        triggerDownload(views[0].dataUrl, downloadFilename);
    }
    catch (error) {
        console.error('Error in quickDownload:', error);
        const errorMessage = error instanceof Error ? error.message : String(error);
        alert(`Error downloading annotated image: ${errorMessage}`);
    }
}

// Popup function for annotated images. We assemble the popup here because the popup used by Attachments.twig doesn't get the assembled dataUrl.
// Potentially refactoring to combine these usages could be useful.
async function popupAnnotatedImage(gradeable_id: string, filename: string, path: string, anon_path: string): Promise<void> {
    try {
        const views = await generateDataURL(gradeable_id, filename, path, anon_path);

        if (!views) {
            console.error('Failed to generate annotated image data URL');
            alert('Error: Failed to generate annotated image');
            return;
        }

        openAnnotatedPopup(views, filename);
    }
    catch (error) {
        console.error('Error in popupAnnotatedImage:', error);
        alert(`Error opening annotated image: ${(error as Error).message}`);
    }
}

// View only; downloads go through quickDownload.
function openAnnotatedPopup(views: AnnotatedView[], filename: string): void {
    const popup = window.open('', '_blank', 'width=800,height=600,scrollbars=yes,resizable=yes');
    if (!popup) {
        alert('Popup blocked. Please allow popups for this site.');
        return;
    }

    const html = popup.document.createElement('html');
    const head = popup.document.createElement('head');
    const title = popup.document.createElement('title');
    const body = popup.document.createElement('body');
    const img = popup.document.createElement('img');

    title.textContent = `Annotated Image: ${filename}`;
    body.className = 'annotated-image-popup';
    img.src = views[0].dataUrl;
    img.alt = `Annotated ${filename}`;

    head.appendChild(title);
    // Link popup style sheets
    for (const stylesheet of ['colors.css', 'image/image_annotation.css']) {
        const pageLink = document.querySelector<HTMLLinkElement>(`link[rel="stylesheet"][href*="/css/${stylesheet}"]`);
        if (pageLink) {
            const link = popup.document.createElement('link');
            link.rel = 'stylesheet';
            link.href = pageLink.href;
            head.appendChild(link);
        }
    }

    if (views.length > 1) {
        const toolbar = popup.document.createElement('div');
        const warning = popup.document.createElement('p');

        toolbar.className = 'annotated-image-toolbar';
        warning.className = 'annotated-image-warning';
        warning.textContent = 'Warning: annotations from different graders may overlap and be illegible.';

        const buttons = views.map((view) => {
            const button = popup.document.createElement('button');
            button.textContent = view.label;
            button.addEventListener('click', () => {
                img.src = view.dataUrl;
                img.alt = `${view.label} annotations on ${filename}`;
                warning.hidden = !view.combined;
                buttons.forEach((other) => other.classList.toggle('active', other === button));
            });
            toolbar.appendChild(button);
            return button;
        });

        body.appendChild(toolbar);
        body.appendChild(warning);
        buttons[0].click();
    }
    else {
        const caption = popup.document.createElement('p');
        caption.className = 'annotated-image-grader';
        caption.textContent = `Annotated by ${views[0].label}`;
        body.appendChild(caption);
    }

    body.appendChild(img);
    html.appendChild(head);
    html.appendChild(body);

    popup.document.documentElement.remove();
    popup.document.appendChild(html);
}

// Uses the same structure and classes as Popup.twig
function openDownloadChooser(views: AnnotatedView[], originalFilename: string): void {
    const popupId = 'annotation-download-popup';
    document.getElementById(popupId)?.remove();

    const popupForm = document.createElement('div');
    const popupBox = document.createElement('div');
    const popupWindow = document.createElement('div');
    const formTitle = document.createElement('div');
    const heading = document.createElement('h1');
    const formBody = document.createElement('div');
    const message = document.createElement('p');
    const optionList = document.createElement('div');
    const formButtons = document.createElement('div');
    const buttonContainer = document.createElement('div');
    const cancel = document.createElement('a');

    const closeChooser = () => {
        popupForm.remove();
        document.removeEventListener('keydown', onKeydown);
        document.body.classList.remove('no-scroll');
    };
    const onKeydown = (event: KeyboardEvent) => {
        if (event.key === 'Escape') {
            closeChooser();
        }
    };

    popupForm.id = popupId;
    popupForm.className = 'popup-form';
    popupBox.className = 'popup-box';
    popupBox.addEventListener('click', closeChooser);
    popupWindow.className = 'popup-window';
    popupWindow.addEventListener('click', (event) => event.stopPropagation());
    formTitle.className = 'form-title';
    heading.textContent = 'Download Annotated Image';
    formBody.className = 'form-body';
    // Built as an element so the student's filename can't inject HTML
    const filenameText = document.createElement('strong');
    filenameText.textContent = originalFilename;
    message.append('Multiple graders annotated ', filenameText, '. Choose which annotations to download:');
    optionList.className = 'btn-wrapper';
    formButtons.className = 'form-buttons';
    buttonContainer.className = 'form-button-container';
    cancel.className = 'btn btn-default close-button key_to_click';
    cancel.tabIndex = 0;
    cancel.textContent = 'Cancel';
    cancel.addEventListener('click', closeChooser);

    for (const view of views) {
        const option = document.createElement('button');
        option.type = 'button';
        option.className = view.combined ? 'btn btn-default' : 'btn btn-primary';
        option.textContent = `${view.combined ? 'All Graders Combined' : view.label} `;
        const icon = document.createElement('i');
        icon.className = 'fas fa-download';
        option.appendChild(icon);
        if (view.combined) {
            option.title = 'Annotations from different graders may overlap and be illegible.';
        }
        option.addEventListener('click', () => {
            triggerDownload(view.dataUrl, generateAnnotatedFilename(originalFilename, view.suffix));
            closeChooser();
        });
        optionList.appendChild(option);
    }

    formTitle.appendChild(heading);
    buttonContainer.appendChild(cancel);
    formButtons.appendChild(buttonContainer);
    formBody.appendChild(message);
    formBody.appendChild(optionList);
    formBody.appendChild(formButtons);
    popupWindow.appendChild(formTitle);
    popupWindow.appendChild(formBody);
    popupBox.appendChild(popupWindow);
    popupForm.appendChild(popupBox);
    document.body.appendChild(popupForm);
    document.body.classList.add('no-scroll');
    document.addEventListener('keydown', onKeydown);
    (optionList.firstElementChild as HTMLElement | null)?.focus();
}

function initImageAnnotation(gId: string, uId: string, grId: string, fname: string, fPath: string, token: string, isStud: boolean, allAnnotations?: Record<string, AnnotationState | string>) {
    // Flush any pending edit from the previous image before switching session identity.
    if (annotationManager.saveTimer !== null) {
        void queueAnnotationSave({ onlyIfDirty: true });
    }

    // Set variables from parameters for a fresh image session
    const initSessionId = ++annotationManager.sessionId;
    annotationManager.gradeableId = gId;
    annotationManager.userId = uId;
    annotationManager.graderId = grId;
    annotationManager.filename = fname;
    annotationManager.filePath = fPath;
    annotationManager.csrfToken = token;
    annotationManager.isStudent = isStud;
    annotationManager.editVersion = 0;
    annotationManager.isDirty = false;
    annotationManager.hasUnsavedClear = false;
    annotationManager.isDiscarding = false;
    annotationManager.editorStateReady = false;
    annotationManager.eraserMode = false;
    annotationManager.suppressStateEvents = false;
    annotationManager.annotatedImageDataUrl = null;
    annotationManager.savedAnnotations = null;
    annotationManager.currentAnnotations = null;

    // Wait for DOM to be ready
    $(document).ready(() => {
        if (annotationManager.sessionId !== initSessionId) {
            return;
        }

        // Get the original image element
        annotationManager.originalImg = document.getElementById('annotatable-image') as HTMLImageElement | null;
        const existingAnnotations = parseAnnotationState(allAnnotations?.[grId]);

        // Handle image load errors
        if (annotationManager.originalImg) {
            annotationManager.originalImg.onerror = function () {
                console.error('Failed to load image:', fPath);
                $('#image-error-message').text(`Error loading image: ${fname}`).show();
            };
        }

        // Load existing annotations if available
        if (existingAnnotations && existingAnnotations.markers) {
            annotationManager.currentAnnotations = existingAnnotations;
        }
        annotationManager.savedAnnotations = cloneState(existingAnnotations);

        const onImageReady = () => {
            if (annotationManager.sessionId !== initSessionId) {
                return;
            }
            renderAnnotationsOnImage();
            // Generate annotated image dataURL if annotations exist
            if (annotationManager.currentAnnotations && annotationManager.currentAnnotations.markers && annotationManager.currentAnnotations.markers.length > 0) {
                void generateAnnotatedImageDataURL(initSessionId, annotationManager.currentAnnotations, annotationManager.editVersion).catch(console.error);
            }
            if (shouldReopenAnnotationEditor()) {
                addAnnotations();
            }
        };

        // Wait for image to load before rendering annotations
        if (annotationManager.originalImg && annotationManager.originalImg.complete && annotationManager.originalImg.naturalHeight !== 0) {
            onImageReady();
        }
        else if (annotationManager.originalImg) {
            const img = annotationManager.originalImg;
            const imageLoadHandler = function () {
                img.removeEventListener('load', imageLoadHandler);
                onImageReady();
            };
            img.addEventListener('load', imageLoadHandler);
        }
    });
}

// Make all functions available globally
window.initImageAnnotation = initImageAnnotation;
window.addAnnotations = addAnnotations;
window.saveAnnotations = saveAnnotations;
window.flushAnnotationSave = flushAnnotationSave;
window.deleteSelectedAnnotationMarkers = deleteSelectedAnnotationMarkers;
window.clearAnnotations = clearAnnotations;
window.downloadImage = downloadImage;
window.cleanupAnnotationEditor = cleanupAnnotationEditor;
window.quickDownload = quickDownload;
window.generateDataURL = generateDataURL;
window.popupAnnotatedImage = popupAnnotatedImage;
window.zoomImage = zoomImage;
window.initImageZoom = initImageZoom;
