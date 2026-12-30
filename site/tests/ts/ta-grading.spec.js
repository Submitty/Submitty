import { registerKeyHandler } from '../../ts/ta-grading-keymap';
import '../../ts/ta-grading';
import { closeComponent, getMarkIdFromOrder, onToggleEditMode, toggleComponent } from '../../ts/ta-grading-rubric';

jest.mock('../../ts/ta-grading-keymap', () => ({
    registerKeyHandler: jest.fn(),
}));
jest.mock('../../ts/ta-grading-toolbar', () => ({}));

const conflictMessage = 'Resolve version conflicts before saving in cluster grading mode.';
const component = (id) => ({ id, peer: false, marks: [{ id: 5 }] });
const gradedComponent = (id) => ({
    component_id: id,
    grader_id: '',
    verifier_id: '',
    graded_version: 1,
    mark_ids: [],
    comment: '',
    score: 0,
    custom_mark_selected: false,
});

function rubricMarkup(openComponent) {
    return `<div id="component-list">${[1, 2].map((id) => `
        <div class="component-container">
            <div class="component" id="component-${id}" data-component_id="${id}">
                <div class="save-tools">
                    <span class="save-tools-in-progress" style="display: none">Saving</span>
                    <span class="save-button">Save</span>
                </div>
                <div class="ta-rubric-table" data-component_id="${id}">
                    ${id === openComponent ? '<span class="mark-selected" data-mark_id="5"></span>' : ''}
                </div>
                <div class="graded-component-data" data-graded_version="1"></div>
            </div>
        </div>`).join('')}</div>`;
}

beforeAll(async () => {
    // The grading page registers its shortcuts in the jQuery ready handler.
    await new Promise((resolve) => $(resolve));
});

beforeEach(() => {
    document.body.innerHTML = `
        <div id="gradeable-rubric" data-gradeable_id="hw1"></div>
        <div id="anon-id" data-anon_id="anonymous-a"></div>
        <div id="gradeable-version-container" data-gradeable_version="1"></div>
        <input id="edit-mode-enabled" type="checkbox">
        <div id="grading-box"></div>`;
    window.Cookies = { get: jest.fn(), set: jest.fn() };
    window.buildCourseUrl = (parts) => parts.join('/');
    window.renderGradingComponent = jest.fn();
    window.resizeNoScrollTextareas = jest.fn();
    jest.spyOn(window, 'alert').mockImplementation(() => {});
    jest.spyOn(console, 'error').mockImplementation(() => {});
    window.OLD_GRADED_COMPONENT_LIST = {};
});

afterEach(() => {
    jest.restoreAllMocks();
});

async function setupOpenRubric(openComponent, saveResult, closeResult = { status: 'success', data: { active_graders: {}, active_graders_timestamps: {} } }) {
    window.renderGradingGradeable = jest.fn().mockResolvedValue(rubricMarkup(openComponent));
    const ajax = jest.spyOn($, 'ajax').mockImplementation(({ url }) => {
        if (url.endsWith('/rubric')) {
            return Promise.resolve({ status: 'success', data: { components: [component(1), component(2)] } });
        }
        if (url.includes('/graded_gradeable?')) {
            return Promise.resolve({ status: 'success', data: { active_graders: {}, graded_components: { 1: gradedComponent(1), 2: gradedComponent(2) } } });
        }
        if (url.endsWith('/close_component')) {
            return Promise.resolve(closeResult);
        }
        if (url.includes('/components?')) {
            return Promise.resolve({ status: 'success', data: component(openComponent) });
        }
        if (url.endsWith('/graded_component')) {
            return saveResult();
        }
        throw new Error(`Unexpected request: ${url}`);
    });

    await window.reloadGradingRubric('hw1', 'anonymous-a');
    // jsdom has no layout, so tell jQuery which component is visible.
    const openTable = document.querySelector(`#component-${openComponent} .ta-rubric-table`);
    if (openTable) {
        Object.defineProperty(openTable, 'offsetWidth', { value: 1 });
    }

    return ajax;
}

test.each([
    ['ArrowDown', 1],
    ['ArrowDown', 2],
    ['ArrowUp', 2],
    ['ArrowUp', 1],
])('%s from component %i displays cluster rejection and restores save controls', async (key, openComponent) => {
    const ajax = await setupOpenRubric(openComponent, () => Promise.resolve({ status: 'fail', message: conflictMessage }));
    const handler = registerKeyHandler.mock.calls.find(([entry]) => entry.code === key)[1];
    const event = { preventDefault: jest.fn() };
    handler(event);
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(event.preventDefault).toHaveBeenCalled();
    expect(ajax.mock.calls.map(([request]) => request.url)).toContain('gradeable/hw1/grading/graded_gradeable/graded_component');
    expect(ajax.mock.calls.map(([request]) => request.url)).not.toContain('gradeable/hw1/grading/graded_gradeable/close_component');
    expect(window.alert).toHaveBeenCalledTimes(1);
    expect(window.alert).toHaveBeenCalledWith(`Error opening/closing component! ${conflictMessage}`);
    expect(window.renderGradingComponent).not.toHaveBeenCalled();
    expect(document.querySelector(`#component-${openComponent} .mark-selected`)).not.toBeNull();
    expect(document.querySelector(`#component-${openComponent} .save-tools-in-progress`).style.display).toBe('none');
    expect(document.querySelector(`#component-${openComponent} .save-button`).style.display).not.toBe('none');
});

test.each([
    [{ status: 503, statusText: 'Service Unavailable' }, 'Service Unavailable'],
    [{ status: 0, statusText: '' }, 'Unable to complete the request.'],
])('keyboard navigation reports transport failure without losing unsaved edits', async (error, message) => {
    const ajax = await setupOpenRubric(1, () => Promise.reject(error));
    const handler = registerKeyHandler.mock.calls.find(([entry]) => entry.code === 'ArrowDown')[1];
    handler({ preventDefault: jest.fn() });
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(window.alert).toHaveBeenCalledWith(`Error opening/closing component! ${message}`);
    expect(ajax.mock.calls.map(([request]) => request.url)).not.toContain('gradeable/hw1/grading/graded_gradeable/close_component');
    expect(document.querySelector('#component-1 .mark-selected')).not.toBeNull();
});

test('edit mode toggle restores the checkbox and unsaved marks when saving fails', async () => {
    const ajax = await setupOpenRubric(1, () => Promise.resolve({ status: 'fail', message: conflictMessage }));
    const checkbox = document.querySelector('#edit-mode-enabled');
    checkbox.checked = true;
    await onToggleEditMode();

    expect(window.alert).toHaveBeenCalledWith(`Error saving component! ${conflictMessage}`);
    expect(checkbox.checked).toBe(false);
    expect(checkbox.disabled).toBe(false);
    expect(window.renderGradingComponent).not.toHaveBeenCalled();
    expect(document.querySelector('#component-1 .mark-selected')).not.toBeNull();
    expect(document.querySelector('#component-1 .save-tools-in-progress').style.display).toBe('none');
    expect(document.querySelector('#component-1 .save-button').style.display).not.toBe('none');
    expect(ajax.mock.calls.map(([request]) => request.url)).not.toContain('gradeable/hw1/grading/graded_gradeable/close_component');
});

test('successful save removes the active-grader marker only after grading succeeds', async () => {
    const ajax = await setupOpenRubric(1, () => Promise.resolve({ status: 'success', data: {} }));
    window.renderGradingComponent.mockResolvedValue('<div></div>');
    await closeComponent(1, true, true);

    const urls = ajax.mock.calls.map(([request]) => request.url);
    const saveIndex = urls.indexOf('gradeable/hw1/grading/graded_gradeable/graded_component');
    const closeIndex = urls.indexOf('gradeable/hw1/grading/graded_gradeable/close_component');
    expect(saveIndex).toBeGreaterThanOrEqual(0);
    expect(closeIndex).toBeGreaterThan(saveIndex);
});

test('keyboard navigation stops when closing the current component fails', async () => {
    const ajax = await setupOpenRubric(1, () => Promise.resolve({ status: 'success', data: {} }), { status: 'fail', message: 'Unable to close component' });
    const handler = registerKeyHandler.mock.calls.find(([entry]) => entry.code === 'ArrowDown')[1];
    handler({ preventDefault: jest.fn() });
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(window.alert).toHaveBeenCalledWith('Error opening/closing component! Unable to close component');
    expect(ajax.mock.calls.map(([request]) => request.url)).not.toContain('gradeable/hw1/grading/graded_gradeable/open_component');
    expect(document.querySelector('#component-1 .mark-selected')).not.toBeNull();
});

test('failed reload restores the previous edit mode and leaves the component open', async () => {
    const ajax = await setupOpenRubric(1, () => Promise.resolve({ status: 'success', data: {} }));
    const originalAjax = ajax.getMockImplementation();
    ajax.mockImplementation((request) => {
        if (request.url.includes('/graded_component?')) {
            return Promise.resolve({ status: 'fail', message: 'Unable to reload component' });
        }
        return originalAjax(request);
    });
    const checkbox = document.querySelector('#edit-mode-enabled');
    checkbox.checked = true;
    await onToggleEditMode();

    expect(window.alert).toHaveBeenCalledWith('Error reloading component! Unable to reload component');
    expect(checkbox.checked).toBe(false);
    expect(checkbox.disabled).toBe(false);
    expect(document.querySelector('#component-1 .mark-selected')).not.toBeNull();
    expect(document.querySelector('#component-1 .save-tools-in-progress').style.display).toBe('none');
    // A subsequent save must still read grade-mode fields, not edit-mode inputs.
    await closeComponent(1, true, true);
    expect(ajax.mock.calls.map(([request]) => request.url)).not.toContain('gradeable/hw1/components/marks/save_order');
});

test('keyboard navigation reports an open rejection without scrolling or leaving a spinner', async () => {
    const ajax = await setupOpenRubric(null, () => Promise.resolve({ status: 'success', data: {} }));
    const originalAjax = ajax.getMockImplementation();
    ajax.mockImplementation((request) => {
        if (request.url.endsWith('/open_component')) {
            return Promise.resolve({ status: 'fail', message: 'Unable to open component' });
        }
        return originalAjax(request);
    });
    const target = document.querySelector('#component-1');
    target.scrollIntoView = jest.fn();
    const handler = registerKeyHandler.mock.calls.find(([entry]) => entry.code === 'ArrowDown')[1];
    handler({ preventDefault: jest.fn() });
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(window.alert).toHaveBeenCalledWith('Error opening/closing component! Unable to open component');
    expect(target.scrollIntoView).not.toHaveBeenCalled();
    expect(target.querySelector('.save-tools-in-progress').style.display).toBe('none');
    expect(window.renderGradingComponent).not.toHaveBeenCalled();
});

test('retrying a failed close does not add an already-saved rubric mark again', async () => {
    const ajax = await setupOpenRubric(null, () => Promise.resolve({ status: 'success', data: {} }));
    const originalAjax = ajax.getMockImplementation();
    const savedMarks = [];
    let failClose = true;
    ajax.mockImplementation((request) => {
        const { url } = request;
        if (url.endsWith('/open_component') || url.endsWith('/close_component')) {
            if (url.endsWith('/close_component') && failClose) {
                return Promise.resolve({ status: 'fail', message: 'Unable to close component' });
            }
            return Promise.resolve({ status: 'success', data: { active_graders: {}, active_graders_timestamps: {} } });
        }
        if (url.includes('/components?')) {
            return Promise.resolve({ status: 'success', data: { ...component(1), marks: savedMarks.map((mark) => ({ ...mark })) } });
        }
        if (url.includes('/graded_component?')) {
            return Promise.resolve({ status: 'success', data: null });
        }
        if (url.endsWith('/marks/add')) {
            savedMarks.push({ id: 21, title: request.data.title, points: request.data.points, publish: request.data.publish });
            return Promise.resolve({ status: 'success', data: { mark_id: 21 } });
        }
        if (url.endsWith('/marks/save_order')) {
            return Promise.resolve({ status: 'success', data: {} });
        }
        return originalAjax(request);
    });
    const checkbox = document.querySelector('#edit-mode-enabled');
    checkbox.checked = true;
    await onToggleEditMode();
    const markup = $(rubricMarkup(1)).find('#component-1');
    markup.find('.ta-rubric-table').html(`
        <div id="mark--1" class="mark-container" data-mark_id="-1">
            <span data-mark_id="-1"></span>
            <input type="number" value="2" id="mark-editor--1">
            <textarea>New feedback</textarea>
            <div class="mark-publish-container">
                <label for="show_all_marks_-1">Publish</label>
                <input type="checkbox" id="show_all_marks_-1">
            </div>
        </div>`);
    // The legacy rubric renderer supplies sortable edit-mode markup.
    $.fn.sortable = jest.fn().mockReturnThis();
    $.fn.disableSelection = jest.fn().mockReturnThis();
    window.renderGradingComponent.mockResolvedValue(markup[0].outerHTML);
    try {
        await toggleComponent(1, false, true);
        Object.defineProperty(document.querySelector('#component-1 .ta-rubric-table'), 'offsetWidth', { value: 1 });
        await expect(closeComponent(1, true, true)).rejects.toThrow('Unable to close component');
        expect(document.querySelector('#mark--1')).toBeNull();
        expect(document.querySelector('#mark-21').dataset.mark_id).toBe('21');
        expect(document.querySelector('#mark-21 span').dataset.mark_id).toBe('21');
        expect(document.querySelector('#mark-editor-21')).not.toBeNull();
        expect(document.querySelector('label[for="show_all_marks_21"]')).not.toBeNull();
        failClose = false;
        window.renderGradingComponent.mockResolvedValue('<div></div>');
        await closeComponent(1, true, true);
        expect(savedMarks).toHaveLength(1);
        const orderCalls = ajax.mock.calls.filter(([request]) => request.url.endsWith('/marks/save_order'));
        expect(orderCalls).toHaveLength(2);
        expect(orderCalls.map(([request]) => JSON.parse(request.data.order))).toEqual([{ 21: 0 }, { 21: 0 }]);
    }
    finally {
        checkbox.checked = false;
        await onToggleEditMode();
        delete $.fn.sortable;
        delete $.fn.disableSelection;
    }
});

test.each([
    ['Original feedback', false],
    ['Third revision', false],
    ['Second revision', true],
])('retrying saves the existing mark edited to %s (initial save fails: %s)', async (retryTitle, initialSaveFails) => {
    const ajax = await setupOpenRubric(null, () => Promise.resolve({ status: 'success', data: {} }));
    const originalAjax = ajax.getMockImplementation();
    let savedMark = { id: 21, title: 'Original feedback', points: 2, publish: false };
    let failClose = !initialSaveFails;
    let failSave = initialSaveFails;
    ajax.mockImplementation((request) => {
        const { url } = request;
        if (url.endsWith('/open_component') || url.endsWith('/close_component')) {
            if (url.endsWith('/close_component') && failClose) {
                return Promise.resolve({ status: 'fail', message: 'Unable to close component' });
            }
            return Promise.resolve({ status: 'success', data: { active_graders: {}, active_graders_timestamps: {} } });
        }
        if (url.includes('/components?')) {
            return Promise.resolve({ status: 'success', data: { ...component(1), marks: [{ ...savedMark }] } });
        }
        if (url.includes('/graded_component?')) {
            return Promise.resolve({ status: 'success', data: null });
        }
        if (url.endsWith('/marks/save')) {
            if (failSave) {
                failSave = false;
                return Promise.resolve({ status: 'fail', message: 'Unable to save mark' });
            }
            savedMark = { id: request.data.mark_id, title: request.data.title, points: request.data.points, publish: request.data.publish };
            return Promise.resolve({ status: 'success', data: {} });
        }
        if (url.endsWith('/marks/save_order')) {
            return Promise.resolve({ status: 'success', data: {} });
        }
        return originalAjax(request);
    });
    const checkbox = document.querySelector('#edit-mode-enabled');
    checkbox.checked = true;
    await onToggleEditMode();
    const markup = $(rubricMarkup(1)).find('#component-1');
    markup.find('.ta-rubric-table').html(`
        <div id="mark-21" class="mark-container" data-mark_id="21">
            <input type="number" value="2" id="mark-editor-21">
            <textarea>Second revision</textarea>
            <div class="mark-publish-container">
                <input type="checkbox" id="show_all_marks_21">
            </div>
        </div>`);
    $.fn.sortable = jest.fn().mockReturnThis();
    $.fn.disableSelection = jest.fn().mockReturnThis();
    window.renderGradingComponent.mockResolvedValue(markup[0].outerHTML);
    try {
        await toggleComponent(1, false, true);
        Object.defineProperty(document.querySelector('#component-1 .ta-rubric-table'), 'offsetWidth', { value: 1 });
        await expect(closeComponent(1, true, true)).rejects.toThrow(initialSaveFails ? 'Unable to save mark' : 'Unable to close component');
        expect(savedMark.title).toBe(initialSaveFails ? 'Original feedback' : 'Second revision');

        // The failed close must not leave the previous revision as the comparison baseline.
        document.querySelector('#mark-21 textarea').value = retryTitle;
        failClose = false;
        window.renderGradingComponent.mockResolvedValue('<div></div>');
        await closeComponent(1, true, true);
        expect(savedMark.title).toBe(retryTitle);
        const saveCalls = ajax.mock.calls.filter(([request]) => request.url.endsWith('/marks/save'));
        expect(saveCalls.map(([request]) => request.data.title)).toEqual(['Second revision', retryTitle]);
    }
    finally {
        checkbox.checked = false;
        await onToggleEditMode();
        delete $.fn.sortable;
        delete $.fn.disableSelection;
    }
});

function gradeMarkMarkup(id, selected) {
    return `<div id="mark-${id}" class="mark-container" data-mark_id="${id}" data-publish="false">
        <div id="selector-${id}">
            <span class="mark-selector-container" data-mark_id="${id}">
                <span class="mark-selector ${selected ? 'mark-selected' : ''}" data-mark_id="${id}">1</span>
            </span>
        </div>
        <span class="mark-points" data-points="2"></span>
        <span class="mark-title" data-title="Feedback"></span>
    </div>`;
}

test('reverting a grade after a failed close saves the newly selected original mark', async () => {
    const save = jest.fn((request) => Promise.resolve({ status: 'success', data: {}, marks: request.data.mark_ids }));
    const ajax = await setupOpenRubric(1, () => Promise.resolve({ status: 'success', data: {} }));
    const originalAjax = ajax.getMockImplementation();
    let failClose = true;
    ajax.mockImplementation((request) => {
        if (request.url.includes('/components?')) {
            return Promise.resolve({ status: 'success', data: { ...component(1), marks: [{ id: 5 }, { id: 6 }] } });
        }
        if (request.url.endsWith('/graded_component')) {
            return save(request);
        }
        if (request.url.endsWith('/close_component') && failClose) {
            return Promise.resolve({ status: 'fail', message: 'Unable to close component' });
        }
        return originalAjax(request);
    });
    window.OLD_GRADED_COMPONENT_LIST[1] = { ...gradedComponent(1), mark_ids: [5] };
    const table = document.querySelector('#component-1 .ta-rubric-table');
    table.replaceChildren($(gradeMarkMarkup(5, false))[0], $(gradeMarkMarkup(6, true))[0]);
    await expect(closeComponent(1, true, true)).rejects.toThrow('Unable to close component');
    expect(save.mock.calls.map(([request]) => request.data.mark_ids)).toEqual([[6]]);
    expect(window.OLD_GRADED_COMPONENT_LIST[1].mark_ids).toEqual([6]);

    document.querySelector('#mark-6 .mark-selector').classList.remove('mark-selected');
    document.querySelector('#mark-5 .mark-selector').classList.add('mark-selected');
    failClose = false;
    window.renderGradingComponent.mockResolvedValue('<div></div>');
    await closeComponent(1, true, true);
    expect(save.mock.calls.map(([request]) => request.data.mark_ids)).toEqual([[6], [5]]);
    expect(window.OLD_GRADED_COMPONENT_LIST[1].mark_ids).toEqual([5]);
});

test.each([false, true])('replacement mark identity survives a failed save or close (grade save fails: %s)', async (gradeSaveFails) => {
    const ajax = await setupOpenRubric(1, () => Promise.resolve({ status: 'success', data: {} }));
    const originalAjax = ajax.getMockImplementation();
    const savedMarks = [];
    const gradeRequests = [];
    let failSave = gradeSaveFails;
    let failClose = !gradeSaveFails;
    ajax.mockImplementation((request) => {
        const { url } = request;
        if (url.includes('/components?')) {
            return Promise.resolve({ status: 'success', data: { ...component(1), marks: savedMarks.map((mark) => ({ ...mark })) } });
        }
        if (url.endsWith('/marks/add')) {
            savedMarks.push({ id: 21, title: request.data.title, points: request.data.points, publish: request.data.publish });
            return Promise.resolve({ status: 'success', data: { mark_id: 21 } });
        }
        if (url.endsWith('/graded_component')) {
            gradeRequests.push([...request.data.mark_ids]);
            if (failSave) {
                failSave = false;
                return Promise.resolve({ status: 'fail', message: conflictMessage });
            }
            return Promise.resolve({ status: 'success', data: {} });
        }
        if (url.endsWith('/close_component') && failClose) {
            return Promise.resolve({ status: 'fail', message: 'Unable to close component' });
        }
        return originalAjax(request);
    });
    window.OLD_GRADED_COMPONENT_LIST[1] = { ...gradedComponent(1), mark_ids: [] };
    const table = document.querySelector('#component-1 .ta-rubric-table');
    table.replaceChildren($(gradeMarkMarkup(5, true))[0]);
    const rerender = jest.fn().mockResolvedValue(undefined);
    document.querySelector('#selector-5').reRender = rerender;

    await expect(closeComponent(1, true, true)).rejects.toThrow(gradeSaveFails ? conflictMessage : 'Unable to close component');
    expect(savedMarks).toHaveLength(1);
    expect(gradeRequests).toEqual([[21]]);
    expect(window.OLD_GRADED_COMPONENT_LIST[1].mark_ids).toEqual(gradeSaveFails ? [] : [21]);
    expect(document.querySelector('#mark-5')).toBeNull();
    expect(document.querySelector('#mark-21 .mark-selected').dataset.mark_id).toBe('21');
    expect(rerender).toHaveBeenCalledWith(expect.objectContaining({ markId: 21, componentId: 1, isChecked: true }));

    failClose = false;
    window.renderGradingComponent.mockResolvedValue('<div></div>');
    await closeComponent(1, true, true);
    expect(savedMarks).toHaveLength(1);
    expect(gradeRequests).toEqual(gradeSaveFails ? [[21], [21]] : [[21]]);
    expect(window.OLD_GRADED_COMPONENT_LIST[1].mark_ids).toEqual([21]);
});

test('overlapping closes serialize grade saves and keep the latest successful baseline', async () => {
    let resolveFirstSave;
    let notifyStarted;
    const firstSaveStarted = new Promise((resolve) => {
        notifyStarted = resolve;
    });
    const firstSave = new Promise((resolve) => {
        resolveFirstSave = resolve;
    });
    const gradeRequests = [];
    const ajax = await setupOpenRubric(1, () => Promise.resolve({ status: 'success', data: {} }));
    const originalAjax = ajax.getMockImplementation();
    let failClose = true;
    ajax.mockImplementation((request) => {
        if (request.url.includes('/components?')) {
            return Promise.resolve({ status: 'success', data: { ...component(1), marks: [{ id: 5 }, { id: 6 }, { id: 7 }] } });
        }
        if (request.url.endsWith('/graded_component')) {
            gradeRequests.push([...request.data.mark_ids]);
            if (gradeRequests.length === 1) {
                notifyStarted();
                return firstSave;
            }
            return Promise.resolve({ status: 'success', data: {} });
        }
        if (request.url.endsWith('/close_component') && failClose) {
            return Promise.resolve({ status: 'fail', message: 'Unable to close component' });
        }
        return originalAjax(request);
    });
    window.OLD_GRADED_COMPONENT_LIST[1] = { ...gradedComponent(1), mark_ids: [5] };
    const table = document.querySelector('#component-1 .ta-rubric-table');
    table.replaceChildren($(gradeMarkMarkup(5, false))[0], $(gradeMarkMarkup(6, true))[0], $(gradeMarkMarkup(7, false))[0]);

    const firstClose = closeComponent(1, true, true).catch((error) => error);
    await firstSaveStarted;
    document.querySelector('#mark-6 .mark-selector').classList.remove('mark-selected');
    document.querySelector('#mark-7 .mark-selector').classList.add('mark-selected');
    const secondClose = closeComponent(1, true, true).catch((error) => error);
    await new Promise((resolve) => setTimeout(resolve, 0));
    const requestsWhilePending = [...gradeRequests];
    resolveFirstSave({ status: 'success', data: {} });
    const closeErrors = await Promise.all([firstClose, secondClose]);
    expect(closeErrors.map((error) => error.message)).toEqual(['Unable to close component', 'Unable to close component']);
    expect(requestsWhilePending).toEqual([[6]]);
    expect(gradeRequests).toEqual([[6], [7]]);
    expect(window.OLD_GRADED_COMPONENT_LIST[1].mark_ids).toEqual([7]);

    // Reverting to the first saved grade must now issue a new request.
    document.querySelector('#mark-7 .mark-selector').classList.remove('mark-selected');
    document.querySelector('#mark-6 .mark-selector').classList.add('mark-selected');
    failClose = false;
    window.renderGradingComponent.mockResolvedValue('<div></div>');
    await closeComponent(1, true, true);
    expect(gradeRequests).toEqual([[6], [7], [6]]);
});

test('a mark re-added through the conflict popup retains the replacement ID on close retry', async () => {
    const ajax = await setupOpenRubric(null, () => Promise.resolve({ status: 'success', data: {} }));
    const originalAjax = ajax.getMockImplementation();
    let serverMarks = [{ id: 7, title: 'Original feedback', points: 2, publish: false }];
    let failClose = true;
    let addCalls = 0;
    let notifyPopup;
    const popupOpened = new Promise((resolve) => {
        notifyPopup = resolve;
    });
    const popup = document.createElement('div');
    popup.className = 'js-mark-conflict-popup';
    popup.reRender = jest.fn((props) => {
        if (Object.keys(props.conflicts).length !== 0) {
            notifyPopup();
        }
        return Promise.resolve();
    });
    document.body.append(popup);
    ajax.mockImplementation((request) => {
        const { url } = request;
        if (url.endsWith('/open_component') || url.endsWith('/close_component')) {
            if (url.endsWith('/close_component') && failClose) {
                return Promise.resolve({ status: 'fail', message: 'Unable to close component' });
            }
            return Promise.resolve({ status: 'success', data: { active_graders: {}, active_graders_timestamps: {} } });
        }
        if (url.includes('/components?')) {
            return Promise.resolve({ status: 'success', data: { ...component(1), marks: serverMarks.map((mark) => ({ ...mark })) } });
        }
        if (url.includes('/graded_component?')) {
            return Promise.resolve({ status: 'success', data: null });
        }
        if (url.endsWith('/marks/add')) {
            addCalls++;
            serverMarks.push({ id: 21, title: request.data.title, points: request.data.points, publish: request.data.publish });
            return Promise.resolve({ status: 'success', data: { mark_id: 21 } });
        }
        if (url.endsWith('/marks/save_order')) {
            return Promise.resolve({ status: 'success', data: {} });
        }
        return originalAjax(request);
    });
    const checkbox = document.querySelector('#edit-mode-enabled');
    checkbox.checked = true;
    await onToggleEditMode();
    const markup = $(rubricMarkup(1)).find('#component-1');
    markup.find('.ta-rubric-table').html(`
        <div id="mark-7" class="mark-container" data-mark_id="7">
            <input type="number" value="2" id="mark-editor-7">
            <textarea>Edited feedback</textarea>
            <div class="mark-publish-container"><input type="checkbox" id="show_all_marks_7"></div>
        </div>`);
    $.fn.sortable = jest.fn().mockReturnThis();
    $.fn.disableSelection = jest.fn().mockReturnThis();
    window.renderGradingComponent.mockResolvedValue(markup[0].outerHTML);
    try {
        await toggleComponent(1, false, true);
        Object.defineProperty(document.querySelector('#component-1 .ta-rubric-table'), 'offsetWidth', { value: 1 });
        serverMarks = [];
        const close = closeComponent(1, true, true).catch((error) => error);
        await popupOpened;
        await window.onMarkConflictResolve({ markId: 7, resolution: 'dom' });
        expect((await close).message).toBe('Unable to close component');
        expect(addCalls).toBe(1);
        expect(document.querySelector('#mark-7')).toBeNull();
        expect(document.querySelector('#mark-editor-21')).not.toBeNull();

        failClose = false;
        window.renderGradingComponent.mockResolvedValue('<div></div>');
        await closeComponent(1, true, true);
        expect(addCalls).toBe(1);
        const orderCalls = ajax.mock.calls.filter(([request]) => request.url.endsWith('/marks/save_order'));
        expect(orderCalls.map(([request]) => JSON.parse(request.data.order))).toEqual([{ 21: 0 }, { 21: 0 }]);
    }
    finally {
        checkbox.checked = false;
        await onToggleEditMode();
        delete $.fn.sortable;
        delete $.fn.disableSelection;
    }
});

test.each([false, true])('pending close locks mark edits until completion (close fails: %s)', async (closeFails) => {
    let resolveSave;
    let notifyStarted;
    const started = new Promise((resolve) => {
        notifyStarted = resolve;
    });
    const response = new Promise((resolve) => {
        resolveSave = resolve;
    });
    const gradeRequests = [];
    const ajax = await setupOpenRubric(1, () => Promise.resolve({ status: 'success', data: {} }));
    const originalAjax = ajax.getMockImplementation();
    ajax.mockImplementation((request) => {
        if (request.url.includes('/components?')) {
            return Promise.resolve({ status: 'success', data: { ...component(1), marks: [{ id: 5 }, { id: 6 }, { id: 7 }] } });
        }
        if (request.url.endsWith('/graded_component')) {
            gradeRequests.push([...request.data.mark_ids]);
            notifyStarted();
            return response;
        }
        if (request.url.endsWith('/close_component') && closeFails) {
            return Promise.resolve({ status: 'fail', message: 'Unable to close component' });
        }
        return originalAjax(request);
    });
    window.OLD_GRADED_COMPONENT_LIST[1] = { ...gradedComponent(1), mark_ids: [5] };
    const table = document.querySelector('#component-1 .ta-rubric-table');
    table.replaceChildren($(gradeMarkMarkup(5, false))[0], $(gradeMarkMarkup(6, true))[0], $(gradeMarkMarkup(7, false))[0]);
    // The first save will eventually replace the open table with closed markup.
    const closedMarkup = $(rubricMarkup(null)).find('#component-1');
    closedMarkup.find('.ta-rubric-table').attr('hidden', '');
    window.renderGradingComponent.mockResolvedValue(closedMarkup[0].outerHTML);

    const firstClose = closeComponent(1, true, true).catch((error) => error);
    await started;
    const wasLocked = table.hasAttribute('inert');
    // A global shortcut bypasses inert, so test it as well as the Vue callback.
    const selectMark = registerKeyHandler.mock.calls.find(([entry]) => entry.code === 'Digit2')[1];
    selectMark({ preventDefault: jest.fn() });
    const keyboardWasBlocked = table.querySelector('#mark-7 .mark-selected') === null;
    await window.onToggleMarkById({ componentId: 1, markId: 7 });
    const selectionWasPreserved = table.querySelector('#mark-6 .mark-selected') !== null
        && table.querySelector('#mark-7 .mark-selected') === null;
    const secondClose = closeComponent(1, true, true).catch((error) => error);
    resolveSave({ status: 'success', data: {} });
    const results = await Promise.all([firstClose, secondClose]);

    expect(wasLocked).toBe(true);
    expect(keyboardWasBlocked).toBe(true);
    expect(selectionWasPreserved).toBe(true);
    expect(gradeRequests).toEqual([[6]]);
    expect(document.querySelector('#component-1 .ta-rubric-table').hasAttribute('inert')).toBe(false);
    expect(results.map((result) => result?.message)).toEqual(closeFails ? ['Unable to close component', 'Unable to close component'] : [undefined, undefined]);

    // After a failure, the user can change the mark again; after success, it is closed.
    if (closeFails) {
        window.renderGradingComponent.mockResolvedValue(document.querySelector('#component-1').outerHTML);
        await window.onToggleMarkById({ componentId: 1, markId: 7 });
    }
    expect(window.renderGradingComponent.mock.calls.at(-1)[2].mark_ids).toEqual(closeFails ? [6, 7] : [6]);
});

test.each([
    ['dom', false],
    ['dom', true],
    ['old-server', false],
    ['old-server', true],
])('conflict popup %s resolution survives a failed close and retry (first resolution save fails: %s)', async (resolution, initialSaveFails) => {
    const originalMark = { id: 7, title: 'Original feedback', points: 2, publish: false };
    const localMark = { id: 7, title: 'Edited feedback', points: 3, publish: true };
    let serverMark = { ...originalMark };
    let failClose = true;
    let failSave = initialSaveFails;
    const savedMarks = [];
    const ajax = await setupOpenRubric(null, () => Promise.resolve({ status: 'success', data: {} }));
    const originalAjax = ajax.getMockImplementation();
    let notifyPopup;
    const popupOpened = new Promise((resolve) => {
        notifyPopup = resolve;
    });
    const popup = document.createElement('div');
    popup.className = 'js-mark-conflict-popup';
    popup.reRender = jest.fn((props) => {
        if (Object.keys(props.conflicts).length !== 0) {
            notifyPopup();
        }
        return Promise.resolve();
    });
    document.body.append(popup);
    ajax.mockImplementation((request) => {
        const { url } = request;
        if (url.endsWith('/open_component') || url.endsWith('/close_component')) {
            if (url.endsWith('/close_component') && failClose) {
                return Promise.resolve({ status: 'fail', message: 'Unable to close component' });
            }
            return Promise.resolve({ status: 'success', data: { active_graders: {}, active_graders_timestamps: {} } });
        }
        if (url.includes('/components?')) {
            return Promise.resolve({ status: 'success', data: { ...component(1), marks: [{ ...serverMark }] } });
        }
        if (url.includes('/graded_component?')) {
            return Promise.resolve({ status: 'success', data: null });
        }
        if (url.endsWith('/marks/save')) {
            if (failSave) {
                failSave = false;
                return Promise.resolve({ status: 'fail', message: 'Unable to save mark' });
            }
            serverMark = { id: request.data.mark_id, title: request.data.title, points: request.data.points, publish: request.data.publish };
            savedMarks.push({ ...serverMark });
            return Promise.resolve({ status: 'success', data: {} });
        }
        if (url.endsWith('/marks/save_order')) {
            return Promise.resolve({ status: 'success', data: {} });
        }
        return originalAjax(request);
    });
    const checkbox = document.querySelector('#edit-mode-enabled');
    checkbox.checked = true;
    await onToggleEditMode();
    const markup = $(rubricMarkup(1)).find('#component-1');
    markup.find('.ta-rubric-table').html(`
        <div id="mark-7" class="mark-container mark-publish" data-mark_id="7">
            <input type="number" value="3" id="mark-editor-7">
            <textarea>Edited feedback</textarea>
            <div class="mark-publish-container"><input type="checkbox" id="show_all_marks_7" checked></div>
        </div>`);
    $.fn.sortable = jest.fn().mockReturnThis();
    $.fn.disableSelection = jest.fn().mockReturnThis();
    window.renderGradingComponent.mockResolvedValue(markup[0].outerHTML);
    try {
        await toggleComponent(1, false, true);
        Object.defineProperty(document.querySelector('#component-1 .ta-rubric-table'), 'offsetWidth', { value: 1 });
        serverMark = { id: 7, title: 'Server feedback', points: 4, publish: false };
        const close = closeComponent(1, true, true).catch((error) => error);
        await popupOpened;
        await window.onMarkConflictResolve({ markId: 7, resolution });
        const afterFirstResolution = { ...serverMark };
        const titleAfterFirstResolution = document.querySelector('#mark-7 textarea').value;
        if (initialSaveFails) {
            await window.onMarkConflictResolve({ markId: 7, resolution });
        }
        expect(afterFirstResolution).toEqual(initialSaveFails
            ? { id: 7, title: 'Server feedback', points: 4, publish: false }
            : resolution === 'dom' ? localMark : originalMark);
        expect(titleAfterFirstResolution).toBe(initialSaveFails || resolution === 'dom' ? localMark.title : originalMark.title);
        expect((await close).message).toBe('Unable to close component');
        expect(serverMark).toEqual(resolution === 'dom' ? localMark : originalMark);

        const title = document.querySelector('#mark-7 textarea');
        const points = document.querySelector('#mark-editor-7');
        const publish = document.querySelector('#show_all_marks_7');
        if (resolution === 'dom') {
            // Returning to the original values is a real edit relative to the saved local revision.
            title.value = originalMark.title;
            points.value = String(originalMark.points);
            publish.checked = originalMark.publish;
        }
        const retainedDOM = { title: title.value, points: Number(points.value), publish: publish.checked };
        failClose = false;
        window.renderGradingComponent.mockResolvedValue('<div></div>');
        await closeComponent(1, true, true);
        expect(retainedDOM).toEqual({ title: originalMark.title, points: originalMark.points, publish: originalMark.publish });
        expect(serverMark).toEqual(originalMark);
        expect(savedMarks).toEqual(resolution === 'dom' ? [localMark, originalMark] : [originalMark]);
    }
    finally {
        checkbox.checked = false;
        await onToggleEditMode();
        delete $.fn.sortable;
        delete $.fn.disableSelection;
    }
});

test.each([
    'unchanged',
    'edit-again',
    'cancel-deletion',
    'server-deleted',
])('accepting the server revision survives a failed close and retry (%s)', async (scenario) => {
    const firstMark = { id: 5, title: 'No Credit', points: 0, publish: false };
    const originalMark = { id: 7, title: 'Original feedback', points: 2, publish: true };
    const remoteMark = { id: 7, title: 'Server feedback', points: 4, publish: false };
    const lastMark = { id: 9, title: 'Other feedback', points: 1, publish: false };
    let serverMarks = [{ ...firstMark }, { ...originalMark }, { ...lastMark }];
    let failClose = true;
    const writes = [];
    const orders = [];
    const ajax = await setupOpenRubric(null, () => Promise.resolve({ status: 'success', data: {} }));
    const originalAjax = ajax.getMockImplementation();
    let notifyPopup;
    const popupOpened = new Promise((resolve) => {
        notifyPopup = resolve;
    });
    let popupCount = 0;
    const popup = document.createElement('div');
    popup.className = 'js-mark-conflict-popup';
    popup.reRender = jest.fn((props) => {
        if (Object.keys(props.conflicts).length !== 0) {
            popupCount++;
            notifyPopup();
            if (popupCount > 1) {
                // Fail deterministically on an unexpected repeated conflict rather
                // than leaving the retry waiting for a popup response.
                window.onMarkConflictClose();
            }
        }
        return Promise.resolve();
    });
    document.body.append(popup);
    ajax.mockImplementation((request) => {
        const { url } = request;
        if (url.endsWith('/open_component') || url.endsWith('/close_component')) {
            if (url.endsWith('/close_component') && failClose) {
                return Promise.resolve({ status: 'fail', message: 'Unable to close component' });
            }
            return Promise.resolve({ status: 'success', data: { active_graders: {}, active_graders_timestamps: {} } });
        }
        if (url.includes('/components?')) {
            return Promise.resolve({ status: 'success', data: { ...component(1), marks: serverMarks.map((mark) => ({ ...mark })) } });
        }
        if (url.includes('/graded_component?')) {
            return Promise.resolve({ status: 'success', data: null });
        }
        if (url.endsWith('/marks/save')) {
            const mark = { id: request.data.mark_id, title: request.data.title, points: request.data.points, publish: request.data.publish };
            writes.push(mark);
            serverMarks = serverMarks.map((entry) => entry.id === mark.id ? mark : entry);
            return Promise.resolve({ status: 'success', data: {} });
        }
        if (url.endsWith('/marks/save_order')) {
            orders.push(JSON.parse(request.data.order));
            return Promise.resolve({ status: 'success', data: {} });
        }
        return originalAjax(request);
    });
    const checkbox = document.querySelector('#edit-mode-enabled');
    checkbox.checked = true;
    await onToggleEditMode();
    const markup = $(rubricMarkup(1)).find('#component-1');
    const selectorMarkup = (id, order) => `<div id="selector-${id}">
        <span class="mark-selector-container" data-mark_id="${id}">
            <span class="mark-selector" data-mark_id="${id}">${order}</span>
        </span>
    </div>`;
    markup.find('.ta-rubric-table').html(`
        <div id="mark-5" class="mark-container" data-mark_id="5">
            ${selectorMarkup(5, 0)}
            <input type="number" value="0"><textarea>No Credit</textarea>
            <div class="mark-publish-container"><input type="checkbox"></div>
        </div>
        <div id="mark-7" class="mark-container mark-publish ${scenario === 'cancel-deletion' ? 'mark-deleted' : ''}" data-mark_id="7" data-publish="true">
            ${selectorMarkup(7, 1)}
            <span class="mark-points" data-points="3"><input type="number" value="3" id="mark-editor-7"></span>
            <span class="mark-title" data-title="Edited feedback"><textarea>Edited feedback</textarea></span>
            <div class="mark-publish-container"><input type="checkbox" id="show_all_marks_7" checked></div>
        </div>
        <div id="mark-9" class="mark-container" data-mark_id="9">
            ${selectorMarkup(9, 2)}
            <input type="number" value="1"><textarea>Other feedback</textarea>
            <div class="mark-publish-container"><input type="checkbox"></div>
        </div>`);
    $.fn.sortable = jest.fn().mockReturnThis();
    $.fn.disableSelection = jest.fn().mockReturnThis();
    window.renderGradingComponent.mockResolvedValue(markup[0].outerHTML);
    try {
        await toggleComponent(1, false, true);
        Object.defineProperty(document.querySelector('#component-1 .ta-rubric-table'), 'offsetWidth', { value: 1 });
        const deletedSelector = document.querySelector('#selector-7');
        deletedSelector.unmount = jest.fn();
        const lastSelector = document.querySelector('#selector-9');
        lastSelector.reRender = jest.fn(async ({ order }) => {
            lastSelector.querySelector('.mark-selector').textContent = String(order);
        });
        serverMarks = scenario === 'server-deleted' ? [firstMark, lastMark] : [firstMark, remoteMark, lastMark];
        const close = closeComponent(1, true, true).catch((error) => error);
        await popupOpened;
        await window.onMarkConflictResolve({ markId: 7, resolution: 'server' });
        expect((await close).message).toBe('Unable to close component');
        expect(writes).toEqual([]);
        const displayedOrder = scenario === 'server-deleted' ? 1 : 2;
        expect(lastSelector.querySelector('.mark-selector').textContent).toBe(String(displayedOrder));
        expect(getMarkIdFromOrder(1, displayedOrder)).toBe(lastMark.id);
        expect(deletedSelector.unmount).toHaveBeenCalledTimes(scenario === 'server-deleted' ? 1 : 0);
        expect(lastSelector.reRender.mock.calls).toEqual(scenario === 'server-deleted'
            ? [[{ markId: 9, componentId: 1, order: 1, isChecked: false, editMarksEnabled: true, markDisabled: false }]]
            : []);

        const editor = document.querySelector('#mark-7');
        const retainedMark = editor === null
            ? null
            : {
                    title: editor.querySelector('textarea').value,
                    points: Number(editor.querySelector('input[type=number]').value),
                    publish: editor.querySelector('input[type=checkbox]').checked,
                    deleted: editor.classList.contains('mark-deleted'),
                    publishClass: editor.classList.contains('mark-publish'),
                    dataPublish: editor.dataset.publish,
                    dataTitle: editor.querySelector('.mark-title').dataset.title,
                    dataPoints: Number(editor.querySelector('.mark-points').dataset.points),
                };
        expect(retainedMark).toEqual(scenario === 'server-deleted'
            ? null
            : {
                    title: remoteMark.title, points: remoteMark.points, publish: remoteMark.publish,
                    deleted: false, publishClass: false, dataPublish: 'false',
                    dataTitle: remoteMark.title, dataPoints: remoteMark.points,
                });
        if (scenario === 'edit-again') {
            // A subsequent edit back to the original version is a real edit
            // relative to the accepted server revision.
            editor.querySelector('textarea').value = originalMark.title;
            editor.querySelector('input[type=number]').value = String(originalMark.points);
            editor.querySelector('input[type=checkbox]').checked = originalMark.publish;
        }

        failClose = false;
        window.renderGradingComponent.mockResolvedValue('<div></div>');
        await closeComponent(1, true, true);
        expect(popupCount).toBe(1);
        expect(deletedSelector.unmount).toHaveBeenCalledTimes(scenario === 'server-deleted' ? 1 : 0);
        expect(writes).toEqual(scenario === 'edit-again' ? [originalMark] : []);
        expect(serverMarks).toEqual(scenario === 'server-deleted'
            ? [firstMark, lastMark]
            : [firstMark, scenario === 'edit-again' ? originalMark : remoteMark, lastMark]);
        const expectedOrder = scenario === 'server-deleted' ? { 5: 0, 9: 1 } : { 5: 0, 7: 1, 9: 2 };
        expect(orders).toEqual([expectedOrder, expectedOrder]);
    }
    finally {
        checkbox.checked = false;
        await onToggleEditMode();
        delete $.fn.sortable;
        delete $.fn.disableSelection;
    }
});

test.each([false, true])('serializes conflict resolution and allows retry (first add fails: %s)', async (firstAddFails) => {
    const originalMarks = [
        { id: 7, title: 'Original first', points: 2, publish: false },
        { id: 9, title: 'Original second', points: 1, publish: false },
    ];
    let serverMarks = originalMarks.map((mark) => ({ ...mark }));
    let completeAdd;
    const addResponse = new Promise((resolve) => {
        completeAdd = resolve;
    });
    let addCalls = 0;
    const orders = [];
    const ajax = await setupOpenRubric(null, () => Promise.resolve({ status: 'success', data: {} }));
    const originalAjax = ajax.getMockImplementation();
    const popup = document.createElement('div');
    popup.className = 'js-mark-conflict-popup';
    let notifyPopup;
    const popupOpened = new Promise((resolve) => {
        notifyPopup = resolve;
    });
    popup.reRender = jest.fn((props) => {
        if (Object.keys(props.conflicts).length !== 0) {
            notifyPopup();
        }
        return Promise.resolve();
    });
    document.body.append(popup);
    ajax.mockImplementation((request) => {
        const { url } = request;
        if (url.endsWith('/open_component')) {
            return Promise.resolve({ status: 'success', data: { active_graders: {}, active_graders_timestamps: {} } });
        }
        if (url.endsWith('/close_component')) {
            return Promise.resolve({ status: 'fail', message: 'Unable to close component' });
        }
        if (url.includes('/components?')) {
            return Promise.resolve({ status: 'success', data: { ...component(1), marks: serverMarks.map((mark) => ({ ...mark })) } });
        }
        if (url.includes('/graded_component?')) {
            return Promise.resolve({ status: 'success', data: null });
        }
        if (url.endsWith('/marks/add')) {
            addCalls++;
            const id = 20 + addCalls;
            const finish = (response) => {
                if (response.status === 'success') {
                    serverMarks.push({ id, title: request.data.title, points: request.data.points, publish: request.data.publish });
                    return { status: 'success', data: { mark_id: id } };
                }
                return response;
            };
            return addCalls === 1 ? addResponse.then(finish) : Promise.resolve(finish({ status: 'success' }));
        }
        if (url.endsWith('/marks/save_order')) {
            orders.push(JSON.parse(request.data.order));
            return Promise.resolve({ status: 'success', data: {} });
        }
        return originalAjax(request);
    });
    const checkbox = document.querySelector('#edit-mode-enabled');
    checkbox.checked = true;
    await onToggleEditMode();
    const markup = $(rubricMarkup(1)).find('#component-1');
    markup.find('.ta-rubric-table').html(originalMarks.map((mark) => `
        <div id="mark-${mark.id}" class="mark-container" data-mark_id="${mark.id}">
            <input type="number" value="${mark.points}" id="mark-editor-${mark.id}">
            <textarea>Edited ${mark.id}</textarea>
            <div class="mark-publish-container"><input type="checkbox"></div>
        </div>`).join(''));
    $.fn.sortable = jest.fn().mockReturnThis();
    $.fn.disableSelection = jest.fn().mockReturnThis();
    window.renderGradingComponent.mockResolvedValue(markup[0].outerHTML);
    let close;
    try {
        await toggleComponent(1, false, true);
        Object.defineProperty(document.querySelector('#component-1 .ta-rubric-table'), 'offsetWidth', { value: 1 });
        serverMarks = [{ ...originalMarks[1], title: 'Remote second' }];
        close = closeComponent(1, true, true).catch((error) => error);
        await Promise.race([popupOpened, close.then((error) => {
            throw new Error(`Close finished before conflict popup: ${error?.message}`);
        })]);

        const first = window.onMarkConflictResolve({ markId: 7, resolution: 'dom' });
        const repeated = window.onMarkConflictResolve({ markId: 7, resolution: 'dom' });
        window.onMarkConflictClose();
        const callsWhilePending = addCalls;
        const popupWhilePending = popup.reRender.mock.calls.at(-1)[0];

        completeAdd(firstAddFails ? { status: 'fail', message: 'Unable to add mark' } : { status: 'success' });
        await Promise.all([first, repeated]);
        expect(callsWhilePending).toBe(1);
        expect(popupWhilePending.currentIndex).toBe(0);
        expect(Object.keys(popupWhilePending.conflicts)).toEqual(['7', '9']);
        expect(popup.reRender.mock.calls.at(-1)[0].currentIndex).toBe(firstAddFails ? 0 : 1);
        if (firstAddFails) {
            await window.onMarkConflictResolve({ markId: 7, resolution: 'dom' });
        }
        expect(popup.reRender.mock.calls.at(-1)[0].currentIndex).toBe(1);
        expect(orders).toEqual([]);

        // A delayed event for the previous conflict must not advance the popup.
        await window.onMarkConflictResolve({ markId: 7, resolution: 'dom' });
        expect(popup.reRender.mock.calls.at(-1)[0].currentIndex).toBe(1);
        expect(addCalls).toBe(firstAddFails ? 2 : 1);
        expect(orders).toEqual([]);

        await window.onMarkConflictResolve({ markId: 9, resolution: 'server' });
        expect((await close).message).toBe('Unable to close component');
        const replacementId = firstAddFails ? 22 : 21;
        expect(serverMarks.map((mark) => mark.id)).toEqual([9, replacementId]);
        expect(orders).toEqual([{ [replacementId]: 0, 9: 1 }]);
        expect(document.querySelector('#mark-9 textarea').value).toBe('Remote second');
    }
    finally {
        window.onMarkConflictClose();
        await close;
        document.querySelector('#component-list').remove();
        checkbox.checked = false;
        await onToggleEditMode();
        delete $.fn.sortable;
        delete $.fn.disableSelection;
    }
});
