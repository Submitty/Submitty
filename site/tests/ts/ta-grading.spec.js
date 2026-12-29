import { registerKeyHandler } from '../../ts/ta-grading-keymap';
import '../../ts/ta-grading';

jest.mock('../../ts/ta-grading-keymap', () => ({
    registerKeyHandler: jest.fn(),
}));
jest.mock('../../ts/ta-grading-toolbar', () => ({}));

const conflictMessage = 'Resolve version conflicts before saving in cluster grading mode.';
const component = (id) => ({ id, peer: false, marks: [{ id: 5 }] });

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
        <div id="grading-box"></div>`;
    window.Cookies = { get: jest.fn(), set: jest.fn() };
    window.buildCourseUrl = (parts) => parts.join('/');
    window.renderGradingComponent = jest.fn();
    jest.spyOn(window, 'alert').mockImplementation(() => {});
    jest.spyOn(console, 'error').mockImplementation(() => {});
    window.OLD_GRADED_COMPONENT_LIST = {};
});

afterEach(() => {
    jest.restoreAllMocks();
});

test.each([
    ['ArrowDown', 1],
    ['ArrowDown', 2],
    ['ArrowUp', 2],
    ['ArrowUp', 1],
])('%s from component %i displays cluster rejection and restores save controls', async (key, openComponent) => {
    window.renderGradingGradeable = jest.fn().mockResolvedValue(rubricMarkup(openComponent));
    const ajax = jest.spyOn($, 'ajax').mockImplementation(({ url }) => {
        if (url.endsWith('/rubric')) {
            return Promise.resolve({ status: 'success', data: { components: [component(1), component(2)] } });
        }
        if (url.includes('/graded_gradeable?')) {
            return Promise.resolve({ status: 'success', data: { active_graders: {}, graded_components: {} } });
        }
        if (url.endsWith('/close_component')) {
            return Promise.resolve({ status: 'success', data: { active_graders: {}, active_graders_timestamps: {} } });
        }
        if (url.includes('/components?')) {
            return Promise.resolve({ status: 'success', data: component(openComponent) });
        }
        if (url.endsWith('/graded_component')) {
            return Promise.resolve({ status: 'fail', message: conflictMessage });
        }
        throw new Error(`Unexpected request: ${url}`);
    });

    await window.reloadGradingRubric('hw1', 'anonymous-a');
    // jsdom has no layout, so tell jQuery which component is visible.
    const openTable = document.querySelector(`#component-${openComponent} .ta-rubric-table`);
    Object.defineProperty(openTable, 'offsetWidth', { value: 1 });

    const handler = registerKeyHandler.mock.calls.find(([entry]) => entry.code === key)[1];
    const event = { preventDefault: jest.fn() };
    handler(event);
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(event.preventDefault).toHaveBeenCalled();
    expect(ajax.mock.calls.map(([request]) => request.url)).toContain('gradeable/hw1/grading/graded_gradeable/graded_component');
    expect(window.alert).toHaveBeenCalledTimes(1);
    expect(window.alert).toHaveBeenCalledWith(`Error opening/closing component! ${conflictMessage}`);
    expect(window.renderGradingComponent).not.toHaveBeenCalled();
    expect(document.querySelector(`#component-${openComponent} .mark-selected`)).not.toBeNull();
    expect(document.querySelector(`#component-${openComponent} .save-tools-in-progress`).style.display).toBe('none');
    expect(document.querySelector(`#component-${openComponent} .save-button`).style.display).not.toBe('none');
});
