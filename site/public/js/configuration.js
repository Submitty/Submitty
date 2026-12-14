/* global csrfToken, buildCourseUrl */

$(document).ready(() => {
    const inputAreas = $('input,textarea,select');

    inputAreas.each(function () {
        addLabelsForSaveIndicators(this.id);
    });
    createSaveIndicators();

    inputAreas.on('change', function () {
        // Skip elements with the no-autosave class
        if ($(this).hasClass('no-autosave')) {
            return;
        }

        const saveIndicatorToUse = this.getAttribute('data-usesaveindicator');
        const saveDiv = $(`#${saveIndicatorToUse}-save-div`).get(0);
        const saveText = $(`#${saveIndicatorToUse}-save-text`).get(0);
        const saveIcon = $(`#${saveIndicatorToUse}-save-icon`).get(0);
        const hasSaveIndicator = saveDiv && saveText && saveIcon;
        if (hasSaveIndicator) {
            saveDiv.classList.remove('save-indicator-unchanged', 'save-indicator-saved', 'save-indicator-fail');
            saveDiv.classList.add('save-indicator-unsaved');
            saveText.textContent = 'Saving...';
            saveIcon.classList.add('fas', 'fa-circle-notch', 'fa-spin');
            saveIcon.classList.remove('fa-solid', 'fa-check', 'fa-x');
        }

        const elem = this;
        const formData = new FormData();
        formData.append('csrf_token', csrfToken);
        let entry;
        let default_section;
        if (this.type === 'checkbox') {
            entry = $(elem).is(':checked');
            if (this.id === 'all-self-registration') {
                default_section = $('#default-section-id').val();
                formData.append('default_section', default_section);
            }
        }
        else {
            entry = elem.value;
        }
        formData.append('name', elem.name);
        formData.append('entry', entry);
        $.ajax({
            url: buildCourseUrl(['config']),
            data: formData,
            type: 'POST',
            processData: false,
            contentType: false,
            success: function (response) {
                try {
                    response = JSON.parse(response);
                }
                catch (exc) {
                    response = {
                        status: 'fail',
                        message: 'invalid response received from server',
                    };
                }
                const failed = response['status'] === 'fail';
                if (failed) {
                    alert(response['message']);
                    $(elem).focus();
                    elem.value = $(elem).attr('value');

                    // Ensure auto_rainbow_grades checkbox reverts to unchecked if it failed validation
                    if ($(elem).attr('name') === 'auto_rainbow_grades') {
                        $(elem).prop('checked', false);
                    }
                }

                if (hasSaveIndicator) {
                    saveDiv.classList.remove('save-indicator-unsaved');
                    saveIcon.classList.remove('fas', 'fa-circle-notch', 'fa-spin');
                    if (!failed) {
                        saveDiv.classList.add('save-indicator-saved');
                        saveIcon.classList.add('fa-solid', 'fa-check');
                    }
                    else {
                        saveDiv.classList.add('save-indicator-fail');
                        saveIcon.classList.add('fa-solid', 'fa-x');
                    }
                    saveText.textContent = !failed ? 'Saved!' : 'Failed to save.';
                }

                $(elem).attr('value', elem.value);
            },
        });
    });

    function updateForumMessage() {
        $('#forum-enabled-message').toggle();
    }

    $(document).on('change', '#forum-enabled', updateForumMessage);

    function showEmailSeatingOption() {
        $('#email-seating-assignment').show();
        $('#email-seating-assignment_label').show();
    }

    function hideEmailSeatingOption() {
        $('#email-seating-assignment').hide();
        $('#email-seating-assignment-label').hide();
    }

    function updateEmailSeatingOption() {
        if ($('#room-seating-gradeable-id').val()) {
            showEmailSeatingOption();
        }
        else {
            hideEmailSeatingOption();
        }
    }

    updateEmailSeatingOption();

    $(document).on('change', '#room-seating-gradeable-id', updateEmailSeatingOption);

    function updateRainbowCustomizationWarning() {
        const warningMessage = $('#customization-exists-warning');
        const checked = $('#auto-rainbow-grades').is(':checked');
        const customizationNotExists = warningMessage.data('value');
        warningMessage.toggle(checked && customizationNotExists);
    }

    $(document).on('change', '#auto-rainbow-grades', updateRainbowCustomizationWarning);

    const pullButton = $('#pull-course-repository');
    const stateElem = $('#course-repo-sync-state');
    const messageElem = $('#course-repo-sync-message');
    let pollingHandle = null;

    function renderRepoStatus(data) {
        const queueStatus = data.queue_status;
        const lastSync = data.last_sync;
        let stateText = '';
        if (queueStatus === 'processing') {
            stateText = 'Sync in progress...';
            pullButton.prop('disabled', true);
        }
        else if (queueStatus === 'queued') {
            stateText = 'Sync queued...';
            pullButton.prop('disabled', true);
        }
        else {
            pullButton.prop('disabled', false);
            if (lastSync && lastSync.status) {
                stateText = `Last sync: ${lastSync.status}`;
            }
            else {
                stateText = 'No sync has run yet.';
            }
        }
        stateElem.text(stateText);

        if (lastSync && lastSync.message) {
            let message = lastSync.message;
            if (lastSync.last_updated) {
                message += ` (updated ${lastSync.last_updated})`;
            }
            if (lastSync.commit) {
                message += ` commit ${lastSync.commit}`;
            }
            if (Array.isArray(lastSync.created_gradeables) || Array.isArray(lastSync.updated_gradeables)) {
                const createdCount = Array.isArray(lastSync.created_gradeables) ? lastSync.created_gradeables.length : 0;
                const updatedCount = Array.isArray(lastSync.updated_gradeables) ? lastSync.updated_gradeables.length : 0;
                message += ` | gradeables created: ${createdCount}, updated: ${updatedCount}`;
            }
            if (Array.isArray(lastSync.warnings) && lastSync.warnings.length > 0) {
                message += ` | warnings: ${lastSync.warnings.length}`;
            }
            messageElem.text(message);
        }
        else {
            messageElem.text('');
        }

        if (queueStatus === 'queued' || queueStatus === 'processing') {
            scheduleStatusCheck(3000);
        }
        else {
            cancelStatusCheck();
        }
    }

    const MAX_STATUS_RETRIES = 3;
    let statusRetries = 0;

    // A single pending timer at all times, so a retry and a poll can never both
    // be outstanding and a cancelled poll stays cancelled.
    function cancelStatusCheck() {
        if (pollingHandle !== null) {
            clearTimeout(pollingHandle);
            pollingHandle = null;
        }
    }

    function scheduleStatusCheck(delay) {
        cancelStatusCheck();
        pollingHandle = setTimeout(fetchRepoStatus, delay);
    }

    // Every failure path lands here. Polling is a single one-shot timer, so a
    // response we cannot read must either schedule the next check or surface an
    // error; otherwise the poll stalls with the button stuck disabled.
    function handleStatusFailure() {
        statusRetries += 1;
        if (statusRetries < MAX_STATUS_RETRIES) {
            scheduleStatusCheck(3000 * statusRetries);
            return;
        }
        // Give up rather than leave the page looking like a sync is
        // still running, and let the instructor try again.
        statusRetries = 0;
        cancelStatusCheck();
        stateElem.text('Could not read sync status.');
        messageElem.text('The last request failed. Reload the page or try again.');
        pullButton.prop('disabled', false);
    }

    function fetchRepoStatus() {
        pollingHandle = null;
        $.ajax({
            url: buildCourseUrl(['config', 'course_repository', 'status']),
            type: 'GET',
            success: function (response) {
                let parsed = null;
                try {
                    parsed = JSON.parse(response);
                }
                catch (exc) {
                    handleStatusFailure();
                    return;
                }
                if (parsed === null || typeof parsed !== 'object'
                    || parsed.status !== 'success' || typeof parsed.data !== 'object'
                    || parsed.data === null) {
                    handleStatusFailure();
                    return;
                }
                statusRetries = 0;
                renderRepoStatus(parsed.data);
            },
            error: function () {
                handleStatusFailure();
            },
        });
    }

    pullButton.on('click', () => {
        const formData = new FormData();
        formData.append('csrf_token', csrfToken);
        formData.append('course_repo_url', $('#course-repo-url').val());
        formData.append('course_repo_branch', $('#course-repo-branch').val());
        formData.append('course_repo_subdirectory', $('#course-repo-subdirectory').val());
        pullButton.prop('disabled', true);
        $.ajax({
            url: buildCourseUrl(['config', 'course_repository', 'pull']),
            data: formData,
            type: 'POST',
            processData: false,
            contentType: false,
            success: function (response) {
                try {
                    response = JSON.parse(response);
                }
                catch (exc) {
                    response = {
                        status: 'fail',
                        message: 'invalid response received from server',
                    };
                }
                if (response.status === 'fail') {
                    alert(response.message);
                    pullButton.prop('disabled', false);
                    return;
                }
                fetchRepoStatus();
            },
            error: function () {
                alert('Unable to queue course repository pull right now.');
                pullButton.prop('disabled', false);
            },
        });
    });

    fetchRepoStatus();
});

function confirmSelfRegistration(element, needs_reg_sections) {
    if (needs_reg_sections) {
        alert('You need to create at least one registration section first');
        return false;
    }
    if ($('#default-section-id').val() === '') {
        alert('You need to select a registration section first');
        return false;
    }

    return !element.checked ? true : confirm('Are you sure you want to enable self registration to this course? This allows ALL users (even those manually removed from the course) to register for this course.');
}

function addLabelsForSaveIndicators(elementId) {
    /*
    This adds 'data-saveindicator="fieldId"' to the title of a field,
    and 'data-usesaveindicator="fieldId"' to the actual input field.
    This ends up missing fields that share an indicator with something else,
    or fields that don't use "for='fieldId'" in their title span.
    Those have to be labelled manually in Configuration.twig.
    */
    let title = $(`label[for='${elementId}'] .option-title`);
    if (title.length === 0 && elementId) {
        title = $(`#${elementId} .option-title`);
    }
    if (title.length === 0) {
        return;
    }
    title = title.get(0);
    const field = $(`#${elementId}`);

    title.setAttribute('data-saveindicator', `${elementId}`);
    field.get(0).setAttribute('data-usesaveindicator', `${elementId}`);
}

function createSaveIndicators() {
    const requiresSaveIndicators = $('*[data-saveindicator]');
    requiresSaveIndicators.each(function () {
        const titleQuery = $(this);
        const title = titleQuery.get(0);
        const indicatorId = title.getAttribute('data-saveindicator');

        const titleRow = document.createElement('span');
        titleRow.classList.add('title-row');
        title.parentNode.insertBefore(titleRow, title);
        titleRow.appendChild(title);

        const saveDiv = document.createElement('span');
        saveDiv.id = `${indicatorId}-save-div`;
        saveDiv.classList.add('save-indicator', 'save-indicator-unchanged');
        saveDiv.setAttribute('data-testid', `${indicatorId}-save-indicator`);
        const saveIcon = document.createElement('i');
        saveIcon.id = `${indicatorId}-save-icon`;
        const saveText = document.createElement('span');
        saveText.id = `${indicatorId}-save-text`;
        saveText.setAttribute('data-testid', `${indicatorId}-save-text`);
        saveText.classList.add('subtitle');
        saveDiv.appendChild(saveIcon);
        saveDiv.appendChild(saveText);
        titleRow.appendChild(saveDiv);
    });
}
