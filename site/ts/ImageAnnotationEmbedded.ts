// Import utility functions
import { buildCourseUrl } from './utils/server';
import type { AnnotationState, MarkerView } from '@markerjs/markerjs3';
import type { AnnotationEditor } from '@markerjs/markerjs-ui';

declare global {
    interface Window {
        initImageAnnotation(gId: string, uId: string, grId: string, fname: string, fPath: string, token: string, isStud: boolean, allAnnotations?: Record<string, AnnotationState | string>): void;
        addAnnotations(): void;
        saveAnnotations(): void;
        flushPendingAnnotations(): Promise<boolean>;
        clearAnnotations(): void;
        toggleEraserMode(): void;
        downloadImage(): Promise<void>;
        cleanupAnnotationEditor(): void;
        quickDownload(gradeable_id: string, filename: string, path: string, anon_path: string): Promise<void>;
        generateDataURL(gradeable_id: string, filename: string, path: string, anon_path: string): Promise<AnnotatedView[] | null>;
        popupAnnotatedImage(gradeable_id: string, filename: string, path: string, anon_path: string): Promise<void>;
        zoomImage(delta: number): boolean;
        initImageZoom(): void;
    }
}

const ANNOTATION_EDITOR_OPEN_KEY = 'ta-grading-image-annotation-open';
const ANNOTATION_LAST_TOOL_KEY = 'ta-grading-image-annotation-last-tool';
const AUTO_SAVE_DELAY_MS = 500;

function getEditorOpenPreference(): boolean {
    try {
        return localStorage.getItem(ANNOTATION_EDITOR_OPEN_KEY) === 'true';
    }
    catch {
        return false;
    }
}

function setEditorOpenPreference(isOpen: boolean): void {
    try {
        localStorage.setItem(ANNOTATION_EDITOR_OPEN_KEY, isOpen ? 'true' : 'false');
    }
    catch {
        // Ignore when browser storage is unavailable.
    }
}

function getSavedLastTool(): string | null {
    try {
        const tool = localStorage.getItem(ANNOTATION_LAST_TOOL_KEY);
        return tool && tool !== 'CustomImageMarker' ? tool : null;
    }
    catch {
        return null;
    }
}

function setSavedLastTool(toolName: string): void {
    if (!toolName || toolName === 'CustomImageMarker') {
        return;
    }
    try {
        localStorage.setItem(ANNOTATION_LAST_TOOL_KEY, toolName);
    }
    catch {
        // Ignore when browser storage is unavailable.
    }
}

function cloneAnnotationState(state: AnnotationState | null): AnnotationState | null {
    if (!state) {
        return null;
    }
    return JSON.parse(JSON.stringify(state)) as AnnotationState;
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
    is_autosave?: string;
}

interface SaveRequest {
    imageKey: string;
    gradeableId: string;
    sessionId: number;
    editRevision: number;
    data: AnnotationData;
    annotationsSnapshot: AnnotationState | null;
    successMessage: string;
    isAutosave: boolean;
    isRollback: boolean;
}

function buildImageKey(gradeableId: string, userId: string, graderId: string, filePath: string, filename: string): string {
    return `${gradeableId}|${userId}|${graderId}|${filePath}|${filename}`;
}

// Track serialized single-flight saves and unacknowledged drafts across navigation
const inFlightSaveByKey = new Map<string, SaveRequest>();
const queuedSaveByKey = new Map<string, SaveRequest>();
const failedSavesByKey = new Map<string, SaveRequest>();
const pendingWaitersByKey = new Map<string, Array<(ok: boolean) => void>>();

function hasPendingOrInFlightSave(imageKey: string): boolean {
    return inFlightSaveByKey.has(imageKey) || queuedSaveByKey.has(imageKey);
}

function resolveWaiters(imageKey: string, ok: boolean): void {
    const waiters = pendingWaitersByKey.get(imageKey);
    if (!waiters || waiters.length === 0) {
        return;
    }
    pendingWaitersByKey.delete(imageKey);
    for (const resolve of waiters) {
        resolve(ok);
    }
}

function waitForImageSaves(imageKey: string): Promise<boolean> {
    if (!hasPendingOrInFlightSave(imageKey)) {
        return Promise.resolve(!failedSavesByKey.has(imageKey));
    }
    return new Promise((resolve) => {
        const list = pendingWaitersByKey.get(imageKey) ?? [];
        list.push(resolve);
        pendingWaitersByKey.set(imageKey, list);
    });
}

// Image annotation manager class to encapsulate all state
// TODO: Clean up what we store here, and evaluate if a global variable like this is even a good approach.
class AnnotationManager {
    currentAnnotations: AnnotationState | null;
    sessionStartAnnotations: AnnotationState | null;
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
    autoSaveTimer: ReturnType<typeof setTimeout> | null;
    sessionId: number;
    editRevision: number;
    hasUnsavedChanges: boolean;
    hasSessionSavedChanges: boolean;
    hasUnconfirmedAutosave: boolean;
    isRestoringState: boolean;
    awaitingDeferredRestore: boolean;
    eraserMode: boolean;
    activeConfirmPopupClose: (() => void) | null;

    constructor() {
        this.currentAnnotations = null;
        this.sessionStartAnnotations = null;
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
        this.autoSaveTimer = null;
        this.sessionId = 0;
        this.editRevision = 0;
        this.hasUnsavedChanges = false;
        this.hasSessionSavedChanges = false;
        this.hasUnconfirmedAutosave = false;
        this.isRestoringState = false;
        this.awaitingDeferredRestore = false;
        this.eraserMode = false;
        this.activeConfirmPopupClose = null;
    }

    reset(): void {
        if (this.autoSaveTimer !== null) {
            clearTimeout(this.autoSaveTimer);
        }
        this.currentAnnotations = null;
        this.sessionStartAnnotations = null;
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
        this.autoSaveTimer = null;
        this.sessionId += 1;
        this.editRevision = 0;
        this.hasUnsavedChanges = false;
        this.hasSessionSavedChanges = false;
        this.hasUnconfirmedAutosave = false;
        this.isRestoringState = false;
        this.awaitingDeferredRestore = false;
        this.eraserMode = false;
        this.activeConfirmPopupClose = null;
    }
}

// Single instance to manage the current image annotation state
const annotationManager: AnnotationManager = new AnnotationManager();

const emptyState: AnnotationState = {
    width: annotationManager.originalImg?.naturalWidth || 600,
    height: annotationManager.originalImg?.naturalHeight || 800,
    markers: [],
};

function getCurrentImageKey(): string {
    return buildImageKey(
        annotationManager.gradeableId,
        annotationManager.userId,
        annotationManager.graderId,
        annotationManager.filePath,
        annotationManager.filename,
    );
}

function clearAutoSaveTimer(): void {
    if (annotationManager.autoSaveTimer !== null) {
        clearTimeout(annotationManager.autoSaveTimer);
        annotationManager.autoSaveTimer = null;
    }
}

function setEraserMode(enabled: boolean): void {
    annotationManager.eraserMode = enabled;
    const eraserBtn = document.getElementById('eraser-tool-btn');
    if (eraserBtn) {
        eraserBtn.classList.toggle('active', enabled);
        eraserBtn.setAttribute('aria-pressed', enabled ? 'true' : 'false');
    }
    const wrapper = document.getElementById('global-annotation-editor-wrapper');
    if (wrapper) {
        wrapper.classList.toggle('eraser-mode-active', enabled);
    }
    if (enabled && annotationManager.globalAnnotationEditor?.markerArea) {
        annotationManager.globalAnnotationEditor.markerArea.switchToSelectMode?.();
        annotationManager.globalAnnotationEditor.markerArea.setCurrentEditor?.();
        $('#annotation-status').text('Eraser active: click a mark to delete it').css('color', 'blue');
    }
}

function isEditorVisible(): boolean {
    const wrapper = document.getElementById('global-annotation-editor-wrapper');
    return Boolean(annotationManager.globalAnnotationEditor && wrapper && wrapper.style.display !== 'none');
}

function toggleEraserMode(): void {
    if (!isEditorVisible()) {
        addAnnotations();
        if (!isEditorVisible()) {
            return;
        }
    }
    const nextState = !annotationManager.eraserMode;
    setEraserMode(nextState);
    if (!nextState) {
        $('#annotation-status').text('Eraser disabled').css('color', 'blue');
    }
}

function setPreviewImageVisibility(visible: boolean): void {
    const markerView = document.getElementById('annotation-marker-view');
    if (markerView) {
        markerView.style.display = visible ? '' : 'none';
    }
    const img = document.getElementById('annotatable-image');
    if (img) {
        img.style.display = visible ? '' : 'none';
    }
}

function createEditorWrapper(): HTMLElement {
    const editorWrapper = document.createElement('div');
    editorWrapper.id = 'global-annotation-editor-wrapper';
    if (annotationManager.globalAnnotationEditor) {
        editorWrapper.appendChild(annotationManager.globalAnnotationEditor);
    }
    // Mount inline inside the image container so the rubric stays visible and interactive.
    const container = document.querySelector('.image-annotation-container') ?? document.getElementById('image-viewer') ?? document.body;
    container.appendChild(editorWrapper);
    editorWrapper.style.display = 'flex';
    setPreviewImageVisibility(false);
    return editorWrapper;
}

function hideEditorWrapper(also_remove: boolean = false): void {
    const editorWrapper: HTMLElement | null = document.getElementById('global-annotation-editor-wrapper');
    if (editorWrapper) {
        editorWrapper.style.display = 'none';
        if (also_remove) {
            editorWrapper.remove();
        }
    }
    setPreviewImageVisibility(true);
    setEraserMode(false);
}

function scheduleAutoSave(): void {
    clearAutoSaveTimer();
    $('#annotation-status').text('Saving annotations...').css('color', 'blue');
    const scheduledSessionId = annotationManager.sessionId;
    const scheduledRevision = annotationManager.editRevision;
    annotationManager.autoSaveTimer = setTimeout(() => {
        annotationManager.autoSaveTimer = null;
        if (
            annotationManager.hasUnsavedChanges
            && annotationManager.sessionId === scheduledSessionId
            && annotationManager.editRevision === scheduledRevision
        ) {
            saveAnnotations('Annotations saved successfully!', { isAutosave: true });
        }
    }, AUTO_SAVE_DELAY_MS);
}

function restoreLastTool(): void {
    const lastTool = getSavedLastTool();
    if (!lastTool || !annotationManager.globalAnnotationEditor?.markerArea) {
        return;
    }
    try {
        annotationManager.globalAnnotationEditor.markerArea.createMarker(lastTool);
    }
    catch (error) {
        console.warn(`Unable to restore last annotation tool "${lastTool}":`, error);
    }
}

function addAnnotations(): void {
    if (!annotationManager.originalImg) {
        console.error('No target image provided to addAnnotations');
        $('#annotation-status').text('Error: No image available for annotation').css('color', 'red');
        return;
    }

    if (!annotationManager.originalImg.complete) {
        console.warn('Image not yet loaded, cannot add annotations');
        $('#annotation-status').text('Error: Image not loaded yet').css('color', 'red');
        return;
    }

    try {
        // Check if markerjsUI is available
        if (typeof window.markerjsUI === 'undefined' || !window.markerjsUI.AnnotationEditor) {
            console.error('markerjsUI AnnotationEditor is not loaded');
            $('#annotation-status').text('Error: MarkerJS-UI library not loaded').css('color', 'red');
            return;
        }

        // Always cleanup and reset everything
        cleanupAnnotationEditor();

        // Remove existing editor wrapper completely
        const existingWrapper = document.getElementById('global-annotation-editor-wrapper');
        if (existingWrapper) {
            existingWrapper.remove();
        }

        // Start a fresh editor session so stale acknowledgments cannot affect this session
        annotationManager.sessionId += 1;
        annotationManager.editRevision = 0;

        // Snapshot annotations at session start so Close (X) can discard this session's edits
        annotationManager.sessionStartAnnotations = cloneAnnotationState(annotationManager.currentAnnotations);
        annotationManager.hasSessionSavedChanges = false;
        annotationManager.hasUnsavedChanges = false;
        annotationManager.awaitingDeferredRestore = false;

        // Create fresh annotation editor matching Submitty's active theme
        annotationManager.globalAnnotationEditor = new window.markerjsUI.AnnotationEditor();
        annotationManager.globalAnnotationEditor.id = 'global-annotation-editor';
        annotationManager.globalAnnotationEditor.theme = document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';

        // Set up event listeners before restoring state so deferred restores are caught
        setupAnnotationEditor();

        // Configure editor for current image
        configureEditorForImage();

        // Create and show inline wrapper
        createEditorWrapper();

        // Remember that the editor is open so switching students auto-opens it
        setEditorOpenPreference(true);

        // If no deferred restore is pending, select the last-used tool immediately
        if (!annotationManager.awaitingDeferredRestore) {
            restoreLastTool();
        }
    }
    catch (error) {
        console.error('Error opening annotation editor:', error);
        $('#annotation-status').text(`Error opening annotation editor: ${(error as Error).message}`).css('color', 'red');
    }
}

function setupAnnotationEditor(): void {
    const editor = annotationManager.globalAnnotationEditor;
    if (!editor) {
        console.error('setupAnnotationEditor: globalAnnotationEditor is null');
        return;
    }

    // Checkmark / OK saves immediately and closes the editor
    editor.addEventListener('editorsave', (event) => {
        clearAutoSaveTimer();
        const detail = event.detail;
        if (detail.state && detail.dataUrl) {
            annotationManager.currentAnnotations = detail.state;
            annotationManager.annotatedImageDataUrl = detail.dataUrl;
        }
        annotationManager.editRevision += 1;
        annotationManager.hasUnsavedChanges = true;

        setEditorOpenPreference(false);
        hideEditorWrapper();

        // Render the annotations on the image
        renderAnnotationsOnImage();

        // Persist immediately as an explicit save so the grader does not have to click Save
        saveAnnotations('Annotations saved successfully!', { isAutosave: false });
    });

    // Close (X) prompts with Save / Don't save if edits were made during this session
    editor.addEventListener('editorclose', () => {
        clearAutoSaveTimer();
        const imageKey = getCurrentImageKey();
        const hadChanges = annotationManager.hasUnsavedChanges || annotationManager.hasSessionSavedChanges;

        const finishSaveAndClose = () => {
            if (editor.markerArea) {
                annotationManager.currentAnnotations = editor.markerArea.getState();
            }
            annotationManager.editRevision += 1;
            annotationManager.hasUnsavedChanges = true;
            setEditorOpenPreference(false);
            hideEditorWrapper();
            restoreOriginalImage();
            if (annotationManager.currentAnnotations && annotationManager.currentAnnotations.markers.length > 0) {
                renderAnnotationsOnImage();
                void generateAnnotatedImageDataURL().catch(console.error);
            }
            saveAnnotations('Annotations saved successfully!', { isAutosave: false });
        };

        const finishDiscardAndClose = () => {
            const shouldRevertServer = annotationManager.hasSessionSavedChanges || hasPendingOrInFlightSave(imageKey);
            setEditorOpenPreference(false);

            annotationManager.currentAnnotations = cloneAnnotationState(annotationManager.sessionStartAnnotations);
            annotationManager.annotatedImageDataUrl = null;
            annotationManager.editRevision += 1;
            annotationManager.hasUnsavedChanges = false;
            annotationManager.hasSessionSavedChanges = false;

            hideEditorWrapper();
            restoreOriginalImage();

            // Render the annotations on the image if any existed before this session
            if (annotationManager.currentAnnotations && annotationManager.currentAnnotations.markers.length > 0) {
                renderAnnotationsOnImage();
                void generateAnnotatedImageDataURL().catch(console.error);
            }

            if (shouldRevertServer) {
                saveAnnotations('Changes discarded', { isAutosave: true, isRollback: true });
            }
            else if (hadChanges) {
                failedSavesByKey.delete(imageKey);
                $('#annotation-status').text('Changes discarded').css('color', 'blue');
            }
            else {
                $('#annotation-status').text('Annotation editor closed').css('color', 'blue');
            }
        };

        if (hadChanges) {
            promptSaveOrDiscard(finishSaveAndClose, finishDiscardAndClose, () => {
                if (annotationManager.hasUnsavedChanges) {
                    scheduleAutoSave();
                }
            });
        }
        else {
            finishDiscardAndClose();
        }
    });

    const markerArea = editor.markerArea;
    if (markerArea) {
        markerArea.addEventListener('markercreating', (event) => {
            const typeName = event.detail?.markerEditor?.marker?.typeName;
            if (typeName) {
                setSavedLastTool(typeName);
            }
            if (annotationManager.eraserMode) {
                setEraserMode(false);
            }
        });

        markerArea.addEventListener('markerselect', (event) => {
            if (annotationManager.eraserMode && event.detail?.markerEditor) {
                markerArea.deleteMarker(event.detail.markerEditor);
            }
        });

        markerArea.addEventListener('areastatechange', () => {
            if (annotationManager.isRestoringState) {
                return;
            }
            if (annotationManager.awaitingDeferredRestore) {
                annotationManager.awaitingDeferredRestore = false;
                if (!annotationManager.eraserMode) {
                    restoreLastTool();
                }
                return;
            }
            annotationManager.currentAnnotations = markerArea.getState();
            annotationManager.editRevision += 1;
            annotationManager.hasUnsavedChanges = true;
            scheduleAutoSave();
        });
    }

    // Configure editor settings. TODO: Are all of these settings needed?
    editor.settings.renderOnSave = true;
    editor.settings.rendererSettings.naturalSize = true;
    editor.settings.rendererSettings.imageType = 'image/png';
    editor.settings.rendererSettings.imageQuality = 1;
    editor.settings.rendererSettings.markersOnly = false;
}

function configureEditorForImage(): void {
    if (!annotationManager.globalAnnotationEditor || !annotationManager.originalImg) {
        return;
    }

    const hasMarkersToRestore = Boolean(
        annotationManager.currentAnnotations
        && annotationManager.currentAnnotations.markers
        && annotationManager.currentAnnotations.markers.length > 0,
    );

    annotationManager.isRestoringState = true;
    try {
        // Clear editor state first
        annotationManager.globalAnnotationEditor.restoreState(emptyState);

        annotationManager.globalAnnotationEditor.targetImage = annotationManager.originalImg;

        // marker.js 3 defers restoreState() (including emptyState) until its internal image loads
        // and emits areastatechange once restoration finishes.
        const internalArea = annotationManager.globalAnnotationEditor.markerArea as unknown as { _targetImageLoaded?: boolean } | undefined;
        annotationManager.awaitingDeferredRestore = Boolean(internalArea && internalArea._targetImageLoaded === false);

        // Load existing annotations if available
        if (hasMarkersToRestore && annotationManager.currentAnnotations) {
            annotationManager.globalAnnotationEditor.restoreState(annotationManager.currentAnnotations);
        }
    }
    finally {
        annotationManager.isRestoringState = false;
    }
}

function dispatchSaveRequest(request: SaveRequest): void {
    inFlightSaveByKey.set(request.imageKey, request);

    const finalize = (succeeded: boolean) => {
        if (inFlightSaveByKey.get(request.imageKey) === request) {
            inFlightSaveByKey.delete(request.imageKey);
        }

        const nextRequest = queuedSaveByKey.get(request.imageKey);
        if (nextRequest) {
            queuedSaveByKey.delete(request.imageKey);
            dispatchSaveRequest(nextRequest);
            return;
        }

        resolveWaiters(request.imageKey, succeeded);
    };

    $.ajax({
        url: buildCourseUrl(['gradeable', request.gradeableId, 'img', 'annotations']),
        type: 'POST',
        data: request.data,
        dataType: 'json',
        success: function (response: ApiResponse) {
            if (response.status === 'success') {
                failedSavesByKey.delete(request.imageKey);
                const isCurrentSession = getCurrentImageKey() === request.imageKey
                    && annotationManager.sessionId === request.sessionId;
                if (isCurrentSession) {
                    if (annotationManager.editRevision === request.editRevision) {
                        annotationManager.hasUnsavedChanges = false;
                        if (request.isRollback) {
                            annotationManager.hasUnconfirmedAutosave = false;
                        }
                        else {
                            annotationManager.hasUnconfirmedAutosave = request.isAutosave;
                        }
                    }
                    if (!request.isRollback) {
                        annotationManager.hasSessionSavedChanges = true;
                    }
                    $('#annotation-status').text(request.successMessage).css('color', 'green');
                }
                finalize(true);
            }
            else {
                if (!queuedSaveByKey.has(request.imageKey)) {
                    failedSavesByKey.set(request.imageKey, request);
                }
                if (getCurrentImageKey() === request.imageKey) {
                    $('#annotation-status').text(`Error saving annotations: ${response.message || 'Unknown error'}`).css('color', 'red');
                }
                finalize(false);
            }
        },
        error: function (xhr: unknown, status: string, error: string) {
            if (!queuedSaveByKey.has(request.imageKey)) {
                failedSavesByKey.set(request.imageKey, request);
            }
            if (getCurrentImageKey() === request.imageKey) {
                $('#annotation-status').text(`Error saving annotations: ${error}`).css('color', 'red');
            }
            finalize(false);
        },
    });
}

function saveAnnotations(
    successMessage: string = 'Annotations saved successfully!',
    options: { isAutosave?: boolean; isRollback?: boolean } = {},
): void {
    clearAutoSaveTimer();
    const imageKey = getCurrentImageKey();
    const snapshot = cloneAnnotationState(annotationManager.currentAnnotations);
    const annotationData: AnnotationData = {
        user_id: annotationManager.userId,
        grader_id: annotationManager.graderId,
        filename: annotationManager.filename,
        file_path: annotationManager.filePath,
        annotations: JSON.stringify(snapshot),
        csrf_token: annotationManager.csrfToken,
    };
    if (options.isAutosave) {
        annotationData.is_autosave = 'true';
    }

    const request: SaveRequest = {
        imageKey,
        gradeableId: annotationManager.gradeableId,
        sessionId: annotationManager.sessionId,
        editRevision: annotationManager.editRevision,
        data: annotationData,
        annotationsSnapshot: snapshot,
        successMessage,
        isAutosave: Boolean(options.isAutosave),
        isRollback: Boolean(options.isRollback),
    };

    if (inFlightSaveByKey.has(imageKey)) {
        // Coalesce overlapping writes so only the newest snapshot is sent after the current POST finishes
        queuedSaveByKey.set(imageKey, request);
        return;
    }

    dispatchSaveRequest(request);
}

async function flushPendingAnnotations(): Promise<boolean> {
    while (true) {
        clearAutoSaveTimer();
        const keysToWait = new Set<string>();
        inFlightSaveByKey.forEach((_req, key) => keysToWait.add(key));
        queuedSaveByKey.forEach((_req, key) => keysToWait.add(key));
        failedSavesByKey.forEach((_req, key) => keysToWait.add(key));

        if (annotationManager.gradeableId) {
            const currentKey = getCurrentImageKey();
            if (annotationManager.hasUnsavedChanges) {
                saveAnnotations('Annotations saved successfully!', { isAutosave: false });
                keysToWait.add(currentKey);
            }
            else if (annotationManager.hasUnconfirmedAutosave) {
                // Finalize accepted draft autosaves so viewed state is updated when leaving the image
                saveAnnotations('Annotations saved successfully!', { isAutosave: false });
                keysToWait.add(currentKey);
            }
        }

        // Retry retained failed writes for ALL images (not just the currently displayed one)
        for (const [key, failedRequest] of Array.from(failedSavesByKey.entries())) {
            if (!hasPendingOrInFlightSave(key)) {
                failedSavesByKey.delete(key);
                dispatchSaveRequest(failedRequest);
            }
            keysToWait.add(key);
        }

        if (keysToWait.size === 0) {
            return true;
        }

        const results = await Promise.all(Array.from(keysToWait, (key) => waitForImageSaves(key)));
        const allSucceeded = results.every(Boolean);
        if (!allSucceeded) {
            return false;
        }

        // Re-loop if the grader added new edits while waiting for the previous flush
        const stillDirty = Boolean(annotationManager.gradeableId && (annotationManager.hasUnsavedChanges || annotationManager.hasUnconfirmedAutosave));
        const stillPending = inFlightSaveByKey.size > 0 || queuedSaveByKey.size > 0 || failedSavesByKey.size > 0;
        if (!stillDirty && !stillPending) {
            return true;
        }
    }
}

function clearAnnotations(): void {
    if (confirm('Are you sure you want to clear all annotations?')) {
        clearAutoSaveTimer();
        annotationManager.currentAnnotations = null;
        annotationManager.sessionStartAnnotations = null;
        annotationManager.annotatedImageDataUrl = null;
        annotationManager.editRevision += 1;
        annotationManager.hasUnsavedChanges = false;
        annotationManager.hasSessionSavedChanges = false;
        annotationManager.hasUnconfirmedAutosave = false;

        // Hide any open annotation editor instead of removing it
        setEditorOpenPreference(false);
        hideEditorWrapper();

        restoreOriginalImage();

        saveAnnotations('Annotations cleared and saved', { isAutosave: false });
    }
}

async function downloadImage(): Promise<void> {
    if (!annotationManager.originalImg) {
        console.error('No image available for download');
        alert('Error: No image available for download');
        return;
    }

    const requestedFilename = annotationManager.filename;
    const requestedImgSrc = annotationManager.originalImg.src;

    if (annotationManager.currentAnnotations && annotationManager.currentAnnotations.markers && annotationManager.currentAnnotations.markers.length > 0) {
        try {
            // Always rasterize from the latest in-memory marks and bind result to requested filename
            const dataUrl = await generateAnnotatedImageDataURL();
            if (!dataUrl) {
                throw new Error('Failed to generate annotated image');
            }
            const downloadFilename = generateAnnotatedFilename(requestedFilename);
            triggerDownload(dataUrl, downloadFilename);
        }
        catch (error) {
            console.error('Error generating annotated image for download:', error);
            alert(`Error generating annotated image: ${(error as Error).message}`);
        }
    }
    else {
        // No annotations, download original image
        triggerDownload(requestedImgSrc, requestedFilename);
    }
}

// Todo: If we get rid of our global variable, we can also probably refactor this and move some of it to ta-grading.ts
function cleanupAnnotationEditor(): void {
    // Flush any pending edit or finalize accepted draft autosave before switching files
    if (annotationManager.hasUnsavedChanges && annotationManager.gradeableId) {
        saveAnnotations('Annotations saved successfully!', { isAutosave: false });
    }
    else if (annotationManager.hasUnconfirmedAutosave && annotationManager.gradeableId) {
        saveAnnotations('Annotations saved successfully!', { isAutosave: false });
    }
    clearAutoSaveTimer();
    annotationManager.hasUnsavedChanges = false;
    annotationManager.hasSessionSavedChanges = false;
    annotationManager.hasUnconfirmedAutosave = false;
    annotationManager.awaitingDeferredRestore = false;

    // Clear the global annotation editor reference
    annotationManager.globalAnnotationEditor = null;

    // Close any open Save / Don't save confirmation popup and remove its keydown listener
    if (annotationManager.activeConfirmPopupClose) {
        annotationManager.activeConfirmPopupClose();
    }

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

async function generateAnnotatedImageDataURL(): Promise<string | null> {
    if (!annotationManager.originalImg || !annotationManager.currentAnnotations) {
        return null;
    }

    const expectedSessionId = annotationManager.sessionId;
    const expectedImageKey = getCurrentImageKey();
    const targetImg = annotationManager.originalImg;
    const annotationsSnapshot = cloneAnnotationState(annotationManager.currentAnnotations);
    if (!annotationsSnapshot) {
        return null;
    }

    try {
        // Create a Renderer instance to generate the annotated image
        const renderer = new window.markerjs3.Renderer();
        renderer.targetImage = targetImg;

        // Generate the annotated image dataURL using the captured annotations
        const dataUrl: string = await renderer.rasterize(annotationsSnapshot);

        // Only update the shared cache if the same image session is still active
        if (annotationManager.sessionId === expectedSessionId && getCurrentImageKey() === expectedImageKey) {
            annotationManager.annotatedImageDataUrl = dataUrl;
        }
        return dataUrl;
    }
    catch (error) {
        console.error('Error generating annotated image dataURL:', error);
        return null;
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

// Uses the same structure and classes as Popup.twig
function promptSaveOrDiscard(onSave: () => void, onDiscard: () => void, onDismiss?: () => void): void {
    // Ensure any previous popup and its document keydown listener are cleanly removed first
    if (annotationManager.activeConfirmPopupClose) {
        annotationManager.activeConfirmPopupClose();
    }

    const popupId = 'annotation-close-confirm-popup';
    document.getElementById(popupId)?.remove();

    const popupForm = document.createElement('div');
    const popupBox = document.createElement('div');
    const popupWindow = document.createElement('div');
    const formTitle = document.createElement('div');
    const heading = document.createElement('h1');
    const formBody = document.createElement('div');
    const message = document.createElement('p');
    const formButtons = document.createElement('div');
    const buttonContainer = document.createElement('div');
    const saveButton = document.createElement('button');
    const discardButton = document.createElement('button');

    const closePopup = () => {
        if (annotationManager.activeConfirmPopupClose === closePopup) {
            annotationManager.activeConfirmPopupClose = null;
        }
        popupForm.remove();
        document.removeEventListener('keydown', onKeydown);
        document.body.classList.remove('no-scroll');
    };
    const dismissPopup = () => {
        closePopup();
        onDismiss?.();
    };
    const onKeydown = (event: KeyboardEvent) => {
        if (event.key === 'Escape') {
            dismissPopup();
        }
    };
    annotationManager.activeConfirmPopupClose = closePopup;

    popupForm.id = popupId;
    popupForm.className = 'popup-form';
    popupBox.className = 'popup-box';
    popupBox.addEventListener('click', dismissPopup);
    popupWindow.className = 'popup-window';
    popupWindow.addEventListener('click', (event) => event.stopPropagation());
    formTitle.className = 'form-title';
    heading.textContent = 'Save Annotation Changes?';
    formBody.className = 'form-body';
    message.textContent = 'You have annotation changes from this editing session. Would you like to save them or discard them?';
    formButtons.className = 'form-buttons';
    buttonContainer.className = 'form-button-container';

    saveButton.type = 'button';
    saveButton.id = 'annotation-confirm-save-btn';
    saveButton.className = 'btn btn-success';
    saveButton.textContent = 'Save';
    saveButton.addEventListener('click', () => {
        closePopup();
        onSave();
    });

    discardButton.type = 'button';
    discardButton.id = 'annotation-confirm-discard-btn';
    discardButton.className = 'btn btn-danger';
    discardButton.textContent = 'Don\'t save';
    discardButton.addEventListener('click', () => {
        closePopup();
        onDiscard();
    });

    formTitle.appendChild(heading);
    buttonContainer.appendChild(discardButton);
    buttonContainer.appendChild(saveButton);
    formButtons.appendChild(buttonContainer);
    formBody.appendChild(message);
    formBody.appendChild(formButtons);
    popupWindow.appendChild(formTitle);
    popupWindow.appendChild(formBody);
    popupBox.appendChild(popupWindow);
    popupForm.appendChild(popupBox);
    document.body.appendChild(popupForm);
    document.body.classList.add('no-scroll');
    document.addEventListener('keydown', onKeydown);
    saveButton.focus();
}

function initImageAnnotation(gId: string, uId: string, grId: string, fname: string, fPath: string, token: string, isStud: boolean, allAnnotations?: Record<string, string>) {
    // Set variables from parameters and advance session ID so stale saves cannot affect this image
    annotationManager.sessionId += 1;
    annotationManager.editRevision = 0;
    annotationManager.hasUnsavedChanges = false;
    annotationManager.hasSessionSavedChanges = false;
    annotationManager.hasUnconfirmedAutosave = false;
    annotationManager.awaitingDeferredRestore = false;
    annotationManager.gradeableId = gId;
    annotationManager.userId = uId;
    annotationManager.graderId = grId;
    annotationManager.filename = fname;
    annotationManager.filePath = fPath;
    annotationManager.csrfToken = token;
    annotationManager.isStudent = isStud;

    // Wait for DOM to be ready
    $(document).ready(() => {
        const imageKey = getCurrentImageKey();
        const expectedSessionId = annotationManager.sessionId;
        const serverAnnotations = JSON.parse(allAnnotations?.[grId] || JSON.stringify(emptyState)) as AnnotationState;
        const retainedDraft = queuedSaveByKey.get(imageKey) ?? inFlightSaveByKey.get(imageKey) ?? failedSavesByKey.get(imageKey);
        // Preserve null snapshots from retained Clear All operations instead of falling back to old server marks
        const existingAnnotations = retainedDraft
            ? (cloneAnnotationState(retainedDraft.annotationsSnapshot) ?? emptyState)
            : serverAnnotations;
        const targetImg = document.getElementById('annotatable-image') as HTMLImageElement | null;
        annotationManager.originalImg = targetImg;

        // Handle image load errors
        if (targetImg) {
            targetImg.onerror = function () {
                console.error('Failed to load image:', fPath);
                $('#image-error-message').text(`Error loading image: ${fname}`).show();
            };
        }

        // Load existing annotations (or retained unsaved draft / clear) if available
        if (retainedDraft && retainedDraft.annotationsSnapshot === null) {
            annotationManager.currentAnnotations = null;
        }
        else if (existingAnnotations && existingAnnotations.markers) {
            annotationManager.currentAnnotations = existingAnnotations;
        }
        else {
            annotationManager.currentAnnotations = null;
        }
        if (retainedDraft && failedSavesByKey.has(imageKey)) {
            annotationManager.hasUnsavedChanges = true;
            $('#annotation-status').text('Recovered unsaved draft (click Save to retry)').css('color', 'red');
        }

        // Wait for image to load before rendering annotations
        // TODO: Clean this up, it works but I hate it.
        // The goal is to make sure that the image is loaded from our source before rendering, because otherwise it renders nothing.
        const onImageReady = () => {
            renderAnnotationsOnImage();
            // Generate annotated image dataURL if annotations exist
            if (annotationManager.currentAnnotations && annotationManager.currentAnnotations.markers && annotationManager.currentAnnotations.markers.length > 0) {
                void generateAnnotatedImageDataURL().catch(console.error);
            }
            // Auto-open editor if grader had it open on the previous student
            if (!isStud && getEditorOpenPreference()) {
                addAnnotations();
            }
        };

        if (targetImg && (targetImg.complete && targetImg.naturalHeight !== 0) && existingAnnotations) {
            onImageReady();
        }
        else if (targetImg && existingAnnotations) {
            // Wait for this specific image element to load
            const imageLoadHandler = function () {
                targetImg.removeEventListener('load', imageLoadHandler);
                if (annotationManager.originalImg !== targetImg || annotationManager.sessionId !== expectedSessionId) {
                    return;
                }
                onImageReady();
            };
            targetImg.addEventListener('load', imageLoadHandler);
        }
    });
}

// Make all functions available globally
window.initImageAnnotation = initImageAnnotation;
window.addAnnotations = addAnnotations;
window.saveAnnotations = saveAnnotations;
window.flushPendingAnnotations = flushPendingAnnotations;
window.clearAnnotations = clearAnnotations;
window.toggleEraserMode = toggleEraserMode;
window.downloadImage = downloadImage;
window.cleanupAnnotationEditor = cleanupAnnotationEditor;
window.quickDownload = quickDownload;
window.generateDataURL = generateDataURL;
window.popupAnnotatedImage = popupAnnotatedImage;
window.zoomImage = zoomImage;
window.initImageZoom = initImageZoom;
