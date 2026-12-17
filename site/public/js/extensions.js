/* global buildCourseUrl */
/* global luxon */
/* exported confirmExtension, clearDate, deleteHomeworkExtension, editHomeworkExtension, setLateDays, submitEditExtension */
const DateTime = luxon.DateTime;
let pendingExtensionFormData = null;

$(document).ready(() => {
    $('#gradeable-select').change(() => {
        const g_id = $('#gradeable-select').val();
        const expirationDate = DateTime.local().plus({ days: 1 });
        const expirationDateJS = expirationDate.toJSDate();
        Cookies.set('exception_gid', g_id, { expires: expirationDateJS });
        // eslint-disable-next-line no-self-assign
        window.location = window.location; // pseudo post/redirect/get pattern
    });
});

function updateHomeworkExtension(formSelectorOrData = '#extensions-form') {
    const fd = formSelectorOrData instanceof FormData
        ? formSelectorOrData
        : new FormData($(formSelectorOrData).get(0));
    const url = buildCourseUrl(['extensions', 'update']);
    $.ajax({
        url: url,
        type: 'POST',
        data: fd,
        processData: false,
        cache: false,
        contentType: false,
        success: function (data) {
            let json;
            try {
                json = JSON.parse(data);
            }
            catch (err) {
                window.alert('Error parsing data. Please try again.');
            }
            if (json['data'] && json['data']['is_team']) {
                pendingExtensionFormData = fd;
                extensionPopup(json);
            }
            else {
                // eslint-disable-next-line no-self-assign
                window.location = window.location; // pseudo post/redirect/get pattern
            }
        },
        error: function () {
            window.alert('Something went wrong. Please try again.');
        },
    });
}

function deleteHomeworkExtension(user) {
    $('#user_id').val(user);
    $('#late-days').val(0);
    $('#reason-for-exception').val('');
    updateHomeworkExtension('#extensions-form');
}

function editHomeworkExtension(button) {
    const userId = button.dataset.userId || '';
    const userName = button.dataset.userName || '';
    const lateDays = button.dataset.lateDays || '0';
    const reason = button.dataset.reason ?? 'unspecified';

    $('#edit-extension-user-id').val(userId);
    $('#edit-extension-student-display').text(`${userName} (${userId})`);
    $('#edit-extension-late-days').val(lateDays);

    const reasonSelect = document.getElementById('edit-reason-for-exception');
    if (reasonSelect) {
        const hasOption = Array.from(reasonSelect.options).some((opt) => opt.value === reason);
        if (!hasOption) {
            reasonSelect.append(new Option(reason, reason, true, true));
        }
        $('#edit-reason-for-exception').val(reason).trigger('change');
    }

    $('.popup-form').css('display', 'none');
    $('#edit-extension-popup').css('display', 'block');
    $('#edit-extension-late-days').focus();
}

function submitEditExtension() {
    const form = document.getElementById('edit-extension-form');
    if (form && !form.reportValidity()) {
        return;
    }
    updateHomeworkExtension('#edit-extension-form');
}

function clearDate() {
    document.getElementById('late-calendar').value = '';
}

function setLateDays() {
    const newDate = luxon.DateTime.fromISO($('#late-calendar').val());
    const oldDate = luxon.DateTime.fromISO($('#due-date').data('date'));
    const diff = newDate.diff(oldDate, 'days').days;
    if (!Number.isNaN(diff)) {
        document.getElementById('late-days').value = diff;
    }
}

function confirmExtension(option) {
    $('.popup-form').css('display', 'none');
    const fd = pendingExtensionFormData || new FormData($('#extensions-form').get(0));
    pendingExtensionFormData = null;
    fd.set('option', String(option));
    updateHomeworkExtension(fd);
}

function extensionPopup(json) {
    $('.popup-form').css('display', 'none');
    const form = $('#more_extension_popup');

    // This seems like it is somewhat needed. This opens MoreExtensions.twig
    // It is escaped in Twig which should mean its escaped in JS too.
    // eslint-disable-next-line no-unsanitized/property
    form[0].outerHTML = json['data']['popup'];
    $('#more_extension_popup').css('display', 'block');
    $('#team-extension-cancel').focus();
}
