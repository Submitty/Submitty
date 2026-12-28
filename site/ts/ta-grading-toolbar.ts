import { closeAllComponents, getFirstOpenComponentId, getGradeableId, NO_COMPONENT_ID } from './ta-grading-rubric';

function waitForAllAjaxToComplete(callback: { (): void }) {
    const checkAjax = () => {
        if ($.active > 0) {
            setTimeout(checkAjax, 100);
        }
        else {
            callback();
        }
    };
    checkAjax();
}

function navigateAfterSaves(windowLocation: string, actionLabel: string) {
    if (getGradeableId() === '') {
        window.location.href = windowLocation;
        return;
    }

    const flushPromise = typeof window.flushPendingAnnotations === 'function'
        ? window.flushPendingAnnotations()
        : Promise.resolve(true);

    void Promise.allSettled([closeAllComponents(true), flushPromise]).then(async ([componentResult, flushResult]) => {
        if (componentResult.status === 'rejected') {
            if (!confirm(`Could not save open component, ${actionLabel} anyway?`)) {
                return;
            }
        }

        const annotationsOk = flushResult.status === 'fulfilled' && flushResult.value;
        if (!annotationsOk) {
            if (!confirm(`Could not save image annotations, ${actionLabel} anyway?`)) {
                return;
            }
        }
        else if (typeof window.flushPendingAnnotations === 'function') {
            // Re-drain in case new annotation edits were made while awaiting saves or dialogs
            const finalOk = await window.flushPendingAnnotations();
            if (!finalOk && !confirm(`Could not save image annotations, ${actionLabel} anyway?`)) {
                return;
            }
        }

        waitForAllAjaxToComplete(() => {
            window.location.href = windowLocation;
        });
    });
}

export function gotoMainPage() {
    const window_location = $('#main-page')[0].dataset.href!;
    navigateAfterSaves(window_location, 'go to main page');
};

export function gotoPrevStudent() {
    let filter;
    const navigate_assigned_students_only
        = localStorage.getItem(
            'general-setting-navigate-assigned-students-only',
        ) !== 'false';

    const inquiry_status = window.Cookies.get('inquiry_status');
    if (inquiry_status === 'on') {
        filter = 'active-inquiry';
    }
    else {
        if (
            localStorage.getItem('general-setting-arrow-function')
            !== 'active-inquiry'
        ) {
            filter
                = localStorage.getItem('general-setting-arrow-function')
                    || 'default';
        }
        else {
            filter = 'default';
        }
    }
    const selector = '#prev-student';
    let window_location = `${$(selector)[0].dataset.href}&filter=${filter}`;

    switch (filter) {
        case 'ungraded':
            window_location += `&component_id=${getFirstOpenComponentId()}`;
            break;
        case 'itempool':
            window_location += `&component_id=${getFirstOpenComponentId(true)}`;
            break;
        case 'ungraded-itempool':
            // TODO: ???
            // eslint-disable-next-line no-var
            var component_id = getFirstOpenComponentId(true);
            if (component_id === NO_COMPONENT_ID) {
                // eslint-disable-next-line no-useless-assignment
                component_id = getFirstOpenComponentId();
            }
            break;
        case 'inquiry':
            window_location += `&component_id=${getFirstOpenComponentId()}`;
            break;
        case 'active-inquiry':
            window_location += `&component_id=${getFirstOpenComponentId()}`;
            break;
    }

    if (!navigate_assigned_students_only) {
        window_location += '&navigate_assigned_students_only=false';
    }

    navigateAfterSaves(window_location, 'change student');
};

export function gotoNextStudent() {
    let filter;
    const navigate_assigned_students_only
        = localStorage.getItem(
            'general-setting-navigate-assigned-students-only',
        ) !== 'false';

    const inquiry_status = window.Cookies.get('inquiry_status');
    if (inquiry_status === 'on') {
        filter = 'active-inquiry';
    }
    else {
        if (
            localStorage.getItem('general-setting-arrow-function')
            !== 'active-inquiry'
        ) {
            filter
                = localStorage.getItem('general-setting-arrow-function')
                    || 'default';
        }
        else {
            filter = 'default';
        }
    }
    const selector = '#next-student';
    let window_location = `${$(selector)[0].dataset.href}&filter=${filter}`;

    switch (filter) {
        case 'ungraded':
            window_location += `&component_id=${getFirstOpenComponentId()}`;
            break;
        case 'itempool':
            window_location += `&component_id=${getFirstOpenComponentId(true)}`;
            break;
        case 'ungraded-itempool':
            // TODO: ???
            // eslint-disable-next-line no-var
            var component_id = getFirstOpenComponentId(true);
            if (component_id === NO_COMPONENT_ID) {
                // eslint-disable-next-line no-useless-assignment
                component_id = getFirstOpenComponentId();
            }
            break;
        case 'inquiry':
            window_location += `&component_id=${getFirstOpenComponentId()}`;
            break;
        case 'active-inquiry':
            window_location += `&component_id=${getFirstOpenComponentId()}`;
            break;
    }

    if (!navigate_assigned_students_only) {
        window_location += '&navigate_assigned_students_only=false';
    }

    navigateAfterSaves(window_location, 'change student');
}
