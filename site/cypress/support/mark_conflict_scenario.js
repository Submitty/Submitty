import $ from 'jquery';

function waitForElement(selector) {
    return new Promise((resolve, reject) => {
        const observer = new MutationObserver(check);
        const timeout = setTimeout(() => {
            observer.disconnect();
            reject(new Error(`Timed out waiting for ${selector}`));
        }, 5000);
        function check() {
            const element = document.querySelector(selector);
            if (element) {
                clearTimeout(timeout);
                observer.disconnect();
                resolve(element);
            }
        }
        observer.observe(document.body, { subtree: true, childList: true });
        check();
    });
}

// Exercise the grading conflict handler with real Vue mounts and a mock server.
export async function exerciseRemoteMarkDeletion() {
    const rubric = await import('../../ts/ta-grading-rubric');
    await import('../../vue/src/main');
    const originalAjax = $.ajax;
    const originalGlobals = {
        renderGradingGradeable: window.renderGradingGradeable,
        renderGradingComponent: window.renderGradingComponent,
        buildCourseUrl: window.buildCourseUrl,
        Cookies: window.Cookies,
        resizeNoScrollTextareas: window.resizeNoScrollTextareas,
        onSelectorTestClick: window.onSelectorTestClick,
    };
    const oldSortable = $.fn.sortable;
    const oldDisableSelection = $.fn.disableSelection;
    const marks = [
        { id: 5, title: 'No Credit', points: 0, publish: false },
        { id: 7, title: 'Original feedback', points: 2, publish: false },
        { id: 9, title: 'Other feedback', points: 1, publish: false },
    ];
    let serverMarks = marks;
    const selectorClicks = [];
    const grade = {
        component_id: 1, grader_id: '', verifier_id: '', graded_version: 1,
        mark_ids: [], comment: '', score: 0, custom_mark_selected: false,
    };
    const component = () => ({ id: 1, title: 'Rubric', peer: false, marks: serverMarks.map((mark) => ({ ...mark })) });
    const shell = (contents, display) => `<div class="component-container">
        <div class="component" id="component-1" data-component_id="1" data-title="Rubric">
            <div class="save-tools"><span class="save-tools-in-progress" style="display:none">Saving</span><span class="save-button">Save</span></div>
            <div class="ta-rubric-table" data-component_id="1" style="display:${display}">${contents}</div>
            <div class="graded-component-data" data-graded_version="1"></div>
        </div>
    </div>`;
    const fixture = document.createElement('div');
    fixture.innerHTML = `<div id="gradeable-rubric" data-gradeable_id="hw1"></div>
        <div id="anon-id" data-anon_id="anonymous-a"></div>
        <div id="gradeable-version-container" data-gradeable_version="1"></div>
        <input id="edit-mode-enabled" type="checkbox">
        <div id="grading-box"></div>
        <div id="scenario-popup" class="js-mark-conflict-popup"></div>`;
    document.body.append(fixture);
    const checkbox = document.querySelector('#edit-mode-enabled');
    const popupMount = document.querySelector('#scenario-popup');
    const renderSelector = (mark, order, isChecked, editMarksEnabled) => window.submitty.render(
        `#selector-${mark.id}`, 'component', 'ta_grading/MarkSelector',
        { markId: mark.id, componentId: 1, order, isChecked, editMarksEnabled, markDisabled: false },
        { 'toggle-mark': 'window.onSelectorTestClick' },
    );
    const ajax = ({ url }) => {
        if (url.endsWith('/rubric')) {
            return Promise.resolve({ status: 'success', data: { components: [component()] } });
        }
        if (url.includes('/graded_gradeable?')) {
            return Promise.resolve({ status: 'success', data: { active_graders: {}, graded_components: { 1: grade } } });
        }
        if (url.endsWith('/open_component') || url.endsWith('/close_component')) {
            return Promise.resolve(url.endsWith('/close_component')
                ? { status: 'fail', message: 'Unable to close component' }
                : { status: 'success', data: { active_graders: {}, active_graders_timestamps: {} } });
        }
        if (url.includes('/components?')) {
            return Promise.resolve({ status: 'success', data: component() });
        }
        if (url.includes('/graded_component?')) {
            return Promise.resolve({ status: 'success', data: null });
        }
        if (url.endsWith('/marks/save_order')) {
            return Promise.resolve({ status: 'success', data: {} });
        }
        throw new Error(`Unexpected request: ${url}`);
    };
    let close;
    try {
        window.Cookies = { get: () => undefined, set: () => {} };
        window.buildCourseUrl = (parts) => parts.join('/');
        window.resizeNoScrollTextareas = () => {};
        window.onSelectorTestClick = (detail) => selectorClicks.push(detail);
        window.renderGradingGradeable = () => Promise.resolve(`<div id="component-list">${shell('', 'none')}</div>`);
        window.renderGradingComponent = () => Promise.resolve(shell(marks.map((mark) => `
            <div id="mark-${mark.id}" class="mark-container" data-mark_id="${mark.id}">
                <div id="selector-${mark.id}"></div>
                <input type="number" value="${mark.points}">
                <textarea>${mark.id === 7 ? 'Edited feedback' : mark.title}</textarea>
                <div class="mark-publish-container"><input type="checkbox"></div>
            </div>`).join(''), 'block'));
        $.ajax = ajax;
        $.fn.sortable = function () {
            return this;
        };
        $.fn.disableSelection = function () {
            return this;
        };
        await window.submitty.render(popupMount, 'component', 'ta_grading/MarkConflictPopup',
            { conflicts: {}, componentTitle: '', currentIndex: 0 },
            { resolve: 'window.onMarkConflictResolve', close: 'window.onMarkConflictClose' });
        await window.reloadGradingRubric('hw1', 'anonymous-a');
        checkbox.checked = true;
        await rubric.onToggleEditMode();
        await rubric.toggleComponent(1, false, true);
        await Promise.all(marks.map((mark, order) => renderSelector(mark, order, mark.id === 9, true)));

        // The server removes the middle mark while the instructor is editing.
        serverMarks = [marks[0], marks[2]];
        close = rubric.closeComponent(1, true, true).catch((error) => error);
        const deleteButton = await Promise.race([
            waitForElement('[data-testid="mark-conflict-server-btn"]'),
            close.then((error) => { throw new Error(`Conflict popup did not open: ${error?.message}`); }),
        ]);
        deleteButton.click();
        const closeError = await close;

        const last = document.querySelector('#selector-9 .mark-selector');
        const result = {
            closeError: closeError.message,
            removed: document.querySelector('#mark-7') === null,
            displayedOrder: last.textContent.trim(),
            selected: last.classList.contains('mark-selected'),
            shortcutMark: rubric.getMarkIdFromOrder(1, 1),
        };
        last.click();
        result.clicksInEditMode = selectorClicks.length;
        // After leaving edit mode the same real mount still forwards clicks.
        await document.querySelector('#selector-9').reRender({
            markId: 9, componentId: 1, order: 1, isChecked: true,
            editMarksEnabled: false, markDisabled: false,
        });
        document.querySelector('#selector-9 .mark-selector').click();
        result.clicks = [...selectorClicks];
        return result;
    }
    finally {
        window.onMarkConflictClose();
        await close;
        for (const mark of marks) {
            document.querySelector(`#selector-${mark.id}`)?.unmount?.();
        }
        popupMount.unmount?.();
        fixture.remove();
        await rubric.onToggleEditMode();
        Object.assign(window, originalGlobals);
        $.ajax = originalAjax;
        $.fn.sortable = oldSortable;
        $.fn.disableSelection = oldDisableSelection;
    }
}
