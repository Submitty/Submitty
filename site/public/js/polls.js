/* exported newDeletePollForm updatePollAcceptingAnswers updatePollVisible updateDropdownStates importPolls toggleTimerInputs togglePollFormOptions validateCustomResponse addCustomResponse removeCustomResponse toggle_section get_new_chart_width disableNoResponse clearResponses updateHistogram initializeInstructorSocketClient initializeIndexSocketClient initializePollCountdowns initializeStudentSocketClient initializeStudentIndexSocketClient */
/* global csrfToken displaySuccessMessage displayErrorMessage Plotly WebSocketClient */

$(document).ready(() => {
    $('.dropdown-bar').on('click', function () {
        $(this).siblings('table').toggle();
        $(this).find('i').toggleClass('down');
    });
});

function newDeletePollForm(pollid, pollname, base_url) {
    if (confirm(`This will delete poll '${pollname}'. Are you sure?`)) {
        const url = `${base_url}/deletePoll`;
        const fd = new FormData();
        fd.append('csrf_token', csrfToken);
        fd.append('poll_id', pollid);
        $.ajax({
            url: url,
            type: 'POST',
            data: fd,
            processData: false,
            cache: false,
            contentType: false,
            success: function (data) {
                try {
                    const msg = JSON.parse(data);
                    if (msg.status !== 'success') {
                        console.error(msg);
                        window.alert('Something went wrong. Please try again.');
                    }
                    else {
                        window.location.reload();
                    }
                }
                catch (err) {
                    console.error(err);
                    window.alert('Something went wrong. Please try again.');
                }
            },
            error: function (err) {
                console.error(err);
                window.alert('Something went wrong. Please try again.');
            },
        });
    }
}

function updatePollAcceptingAnswers(pollid, base_url) {
    const accepting_answers_checkbox = `#poll_${pollid}_view_results`;
    const visible_checkbox = `#poll_${pollid}_visible`;
    let url = base_url;
    const fd = new FormData();
    fd.append('csrf_token', csrfToken);
    fd.append('poll_id', pollid);
    let stopping = false;
    if ($(accepting_answers_checkbox).is(':checked')) {
        $(visible_checkbox).prop('checked', true);
        url += '/setOpen';
    }
    else {
        stopping = true;
        url += '/setEnded';
    }
    $.ajax({
        url: url,
        type: 'POST',
        data: fd,
        processData: false,
        cache: false,
        contentType: false,
        success: function () {
            if (stopping) {
                $(accepting_answers_checkbox).closest('tr').find('.poll-countdown').remove();
            }
        },
        error: function (err) {
            console.error(err);
            window.alert('Something went wrong. Please try again.');
        },
    });
}

function updatePollVisible(pollid, base_url) {
    const visible_checkbox = `#poll_${pollid}_visible`;
    const accepting_answers_checkbox = `#poll_${pollid}_view_results`;
    let url = base_url;
    const fd = new FormData();
    fd.append('csrf_token', csrfToken);
    fd.append('poll_id', pollid);
    let closing = false;
    if (!$(visible_checkbox).is(':checked')) {
        $(accepting_answers_checkbox).prop('checked', false);
        closing = true;
        url += '/setClosed';
    }
    else {
        url += '/setEnded';
    }
    $.ajax({
        url: url,
        type: 'POST',
        data: fd,
        processData: false,
        cache: false,
        contentType: false,
        success: function () {
            if (closing) {
                $(accepting_answers_checkbox).closest('tr').find('.poll-countdown').remove();
            }
        },
        error: function (err) {
            console.error(err);
            window.alert('Something went wrong. Please try again.');
        },
    });
}

function updateDropdownStates(curr_state, cookie_key) {
    const expiration_date = new Date(new Date().getFullYear(), new Date().getMonth(), new Date().getDate() + 7);
    Cookies.set(cookie_key, !curr_state, { expires: expiration_date, path: '/' });
}

function togglePollFormOptions() {
    const correct_options = $('.correct-box');

    correct_options.each(function () {
        $(this).prop('checked', $('#toggle-all').prop('checked'));
    });
}

function validateCustomResponse() {
    const custom_response = $('.custom-poll-response');
    const custom_response_submit = $('.custom-response-submit');

    const validate = () => {
        custom_response_submit.prop('disabled',
            custom_response.val().trim() === '' || custom_response_submit.attr('data-disabled') === 'true',
        );
    };

    custom_response.on('input', () => {
        validate();
    });

    validate();
}

function addCustomResponse(pollid, base_url) {
    const custom_response_text = document.querySelector('.custom-poll-response').value;
    const url = `${base_url}/addCustomResponse`;
    const fd = new FormData();
    fd.append('csrf_token', csrfToken);
    fd.append('poll_id', pollid);
    fd.append('custom-response', custom_response_text);
    $.ajax({
        url: url,
        type: 'POST',
        data: fd,
        processData: false,
        cache: false,
        contentType: false,
        error: (err) => {
            console.error(err);
            window.alert('Something went wrong. Please try again.');
        },
        success: (data) => {
            try {
                const msg = JSON.parse(data);
                if (msg.status !== 'success') {
                    displayErrorMessage(msg.message);
                }
                else {
                    window.location.reload();
                }
            }
            catch (err) {
                console.error(err);
                window.alert('Something went wrong. Please try again.');
            }
        },
    });
}

function removeCustomResponse(pollid, optionid, base_url) {
    const url = `${base_url}/removeCustomResponse`;
    const fd = new FormData();
    fd.append('csrf_token', csrfToken);
    fd.append('poll_id', pollid);
    fd.append('option_id', optionid);
    $.ajax({
        url: url,
        type: 'POST',
        data: fd,
        processData: false,
        cache: false,
        contentType: false,
        error: (err) => {
            console.error(err);
            window.alert('Something went wrong. Please try again.');
        },
        success: (data) => {
            try {
                const msg = JSON.parse(data);
                if (msg.status !== 'success') {
                    displayErrorMessage(msg.message);
                }
                else {
                    document.getElementById(`option-row-${optionid}`).remove();
                    displaySuccessMessage(msg.data.message);
                }
            }
            catch (err) {
                console.error(err);
                window.alert('Something went wrong. Please try again.');
            }
        },
    });
}

function importPolls() {
    $('#import-polls-form').submit();
}

function toggleTimerInputs() {
    if ($('#enable-timer').prop('checked')) {
        $('#timer-inputs').show();
    }
    else {
        $('#timer-inputs').hide();
    }
}

function updateTimer(endDate) {
    const timerDisplayElement = $('#timerDisplay');
    const timerElement = $('#timer');

    function tick() {
        const now = new Date();
        const timeRemaining = endDate - now;

        // Show the timer element once we're ready to start updating it
        timerElement.show();

        if (timeRemaining <= 0) {
            timerElement.text('Poll Ended');
            clearInterval(timerId);
            return;
        }

        const seconds = Math.floor((timeRemaining / 1000) % 60);
        const minutes = Math.floor((timeRemaining / (1000 * 60)) % 60);
        const hours = Math.floor((timeRemaining / (1000 * 60 * 60)) % 24);

        const hoursUpdated = (hours < 10) ? `0${hours}` : hours;
        const minutesUpdated = (minutes < 10) ? `0${minutes}` : minutes;
        const secondsUpdated = (seconds < 10) ? `0${seconds}` : seconds;

        timerDisplayElement.text(`${hoursUpdated}:${minutesUpdated}:${secondsUpdated}`);
    }

    const timerId = setInterval(tick, 500);
}

function initializePollCountdowns() {
    function tick() {
        const now = new Date();

        // Query on every tick so countdown spans added later (e.g. by the
        // student index socket when a poll opens) are picked up. The
        // interval intentionally runs for the life of the page: on the
        // student list page there may be no running countdown at load.
        $('.poll-countdown').each(function () {
            const timeRemaining = new Date($(this).attr('data-end-time')) - now;
            if (timeRemaining <= 0) {
                const row = $(this).closest('tr[data-poll-id]');
                if (row.length > 0) {
                    // Student list row: ended polls render as View Poll
                    // (matching the server-side template), not a live countdown.
                    row.find('.poll-action-cell').html(`<a href="${row.data('poll-url')}"><button type="submit" class="btn btn-primary">View Poll</button></a>`);
                    $(this).remove();
                }
                else {
                    $(this).text('Poll Ended');
                }
                return;
            }

            const seconds = Math.floor((timeRemaining / 1000) % 60);
            const minutes = Math.floor((timeRemaining / (1000 * 60)) % 60);
            const hours = Math.floor(timeRemaining / (1000 * 60 * 60));
            $(this).text(`${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`);
        });
    }

    const timerId = setInterval(tick, 500);
    tick();
}

function toggle_section(section_id) {
    $(`#${section_id}`).toggle('fast');
}

function get_new_chart_width() {
    const MIN_CHART_WIDTH = 400;
    const DESIRED_CHART_FACTOR = 0.75;
    const table_size = $('#info-histogram-table').width();
    const desired_size = table_size * DESIRED_CHART_FACTOR;
    // if the width of the viewport is small enough
    if (desired_size < MIN_CHART_WIDTH) {
        // set the width of poll-info to 100%
        $('#poll-info').css('max-width', '100%');
        return Math.max(MIN_CHART_WIDTH, table_size);
    }
    // reset width of poll-info
    $('#poll-info').css('max-width', '');
    return desired_size;
}

function disableNoResponse() {
    $('.no-response-radio').prop('checked', false);
}

function clearResponses() {
    if ($('.no-response-radio').is(':checked')) {
        $('.response-radio').prop('checked', false);
    }
}

function updateHistogram(updates) {
    // Fetch the global histogram variables and corresponding element
    const { data, layout, responseIndices } = window.histogram;
    const container = $('#chartContainer')[0];

    for (const option of Object.keys(updates)) {
        // Update the current y value for the option based on the updates (-1, 0, 1)
        data[0].y[responseIndices[option]] += Number(updates[option]);
    }

    // Re-render the histogram based on the current layout
    // Keep the Plotly Cloud upload button disabled, as in ViewPoll.twig
    Plotly.newPlot(container, data, layout, { showSendToCloud: false });
}

function initializeInstructorSocketClient(poll_id) {
    window.socketClient = new WebSocketClient();
    window.socketClient.onmessage = (msg) => {
        switch (msg.type) {
            case 'update_histogram':
                updateHistogram(msg.message);
                break;
            default:
                console.error('Unknown web socket message received:', msg);
                break;
        }
    };
    window.socketClient.open('polls', {
        instructor: true,
        poll_id: poll_id,
    });
}

function initializeIndexSocketClient() {
    window.socketClient = new WebSocketClient();
    window.socketClient.onmessage = (msg) => {
        switch (msg.type) {
            case 'update_num_responses':
                $(`#poll_${msg.poll_id}_responses`).text(msg.message);
                break;
            default:
                console.error('Unknown web socket message received:', msg);
                break;
        }
    };
    window.socketClient.open('polls_index');
}

function initializeStudentSocketClient(poll_id) {
    window.socketClient = new WebSocketClient();
    window.socketClient.onmessage = (msg) => {
        const submit_button = $('.student-submit');
        const custom_response_submit = $('.custom-response-submit');

        switch (msg.type) {
            case 'poll_opened':
            case 'poll_updated':
                submit_button.prop('disabled', false);

                if (custom_response_submit.length > 0) {
                    custom_response_submit.attr('data-disabled', 'false');
                    validateCustomResponse();
                }

                displaySuccessMessage(msg.message);
                break;
            case 'poll_closed':
            case 'poll_ended':
                submit_button.prop('disabled', true);

                if (custom_response_submit.length > 0) {
                    custom_response_submit.prop('disabled', true);
                    custom_response_submit.attr('data-disabled', 'true');
                }

                displayErrorMessage(msg.message);
                break;
            default:
                console.error('Unknown web socket message received:', msg);
                break;
        }
    };
    window.socketClient.open('polls', {
        instructor: false,
        poll_id: poll_id,
    });
}

function initializeStudentIndexSocketClient(pollsBaseUrl) {
    window.socketClient = new WebSocketClient();

    function applyPollState(msg) {
        const row = $(`tr[data-poll-id="${msg.poll_id}"]`);
        if (row.length === 0) {
            return;
        }

        const actionCell = row.find('.poll-action-cell');
        const countdownCell = row.find('.poll-countdown-cell');

        // Server is the source of truth for state; apply it to the row.
        if (msg.is_open) {
            if (msg.has_response) {
                actionCell.html(`<a href="${row.data('poll-url')}"><button type="submit" class="btn btn-primary">Edit Answer</button></a>`);
            }
            else {
                actionCell.html(`<a href="${row.data('poll-url')}"><button type="submit" class="btn btn-success">Answer</button></a>`);
            }
        }
        else if (msg.is_ended) {
            actionCell.html(`<a href="${row.data('poll-url')}"><button type="submit" class="btn btn-primary">View Poll</button></a>`);
        }
        else {
            actionCell.html('<a style="color:inherit ; pointer-events: none ; cursor: default;">Closed</a>');
        }
        countdownCell.empty();
        if (msg.is_open && msg.end_time) {
            countdownCell.html(`<span class="poll-countdown" data-end-time="${msg.end_time}"></span>`);
        }
    }

    function reconcilePollRows() {
        if (!pollsBaseUrl) {
            return;
        }
        const fd = new FormData();
        fd.append('csrf_token', csrfToken);
        $.ajax({
            url: `${pollsBaseUrl}/getPollStates`,
            type: 'POST',
            data: fd,
            processData: false,
            contentType: false,
            dataType: 'json',
            success: (data) => {
                if (data.status !== 'success' || !Array.isArray(data.data)) {
                    return;
                }
                data.data.forEach(applyPollState);
            },
            error: () => {},
        });
    }

    window.socketClient.onopen = () => {
        // Broadcasts missed while disconnected are not replayed; reconcile
        // against current server state on every (re)connect.
        reconcilePollRows();
    };
    window.socketClient.onmessage = (msg) => {
        const row = $(`tr[data-poll-id="${msg.poll_id}"]`);
        if (row.length === 0) {
            // Poll created/opened (or newly released) after this page
            // loaded has no row yet: fetch its rendered row, then fall
            // through to apply this event like any other row update.
            if (!msg.poll_id || !pollsBaseUrl) {
                return;
            }
            const fd = new FormData();
            fd.append('csrf_token', csrfToken);
            fd.append('poll_id', String(msg.poll_id));
            $.ajax({
                url: `${pollsBaseUrl}/getPollRow`,
                type: 'POST',
                data: fd,
                processData: false,
                contentType: false,
                dataType: 'json',
                success: (data) => {
                    if (data.status !== 'success' || !data.data?.html) {
                        return;
                    }
                    const tableId = data.data.release_date === 'today' ? '#today-table' : '#older-table';
                    $(`${tableId} tbody`).append(data.data.html);
                    // The fetched row already reflects current server
                    // state; applying the event again would duplicate
                    // the countdown/action updates.
                },
                error: () => {},
            });
            return;
        }

        const actionCell = row.find('.poll-action-cell');
        const countdownCell = row.find('.poll-countdown-cell');

        switch (msg.type) {
            case 'poll_opened':
                if (row.data('has-response')) {
                    actionCell.html(`<a href="${row.data('poll-url')}"><button type="submit" class="btn btn-primary">Edit Answer</button></a>`);
                }
                else {
                    actionCell.html(`<a href="${row.data('poll-url')}"><button type="submit" class="btn btn-success">Answer</button></a>`);
                }
                countdownCell.empty();
                if (msg.end_time) {
                    countdownCell.html(`<span class="poll-countdown" data-end-time="${msg.end_time}"></span>`);
                }
                break;
            case 'poll_updated':
                // Timer edits on an open poll: refresh the countdown and,
                // if local expiry already switched the row to View Poll,
                // restore the answer action (the server still accepts answers).
                if (actionCell.find('button').length > 0) {
                    if (row.data('has-response')) {
                        actionCell.html(`<a href="${row.data('poll-url')}"><button type="submit" class="btn btn-primary">Edit Answer</button></a>`);
                    }
                    else {
                        actionCell.html(`<a href="${row.data('poll-url')}"><button type="submit" class="btn btn-success">Answer</button></a>`);
                    }
                    countdownCell.empty();
                    if (msg.end_time) {
                        countdownCell.html(`<span class="poll-countdown" data-end-time="${msg.end_time}"></span>`);
                    }
                }
                break;
            case 'poll_closed':
                actionCell.html('<a style="color:inherit ; pointer-events: none ; cursor: default;">Closed</a>');
                countdownCell.empty();
                break;
            case 'poll_ended':
                actionCell.html(`<a href="${row.data('poll-url')}"><button type="submit" class="btn btn-primary">View Poll</button></a>`);
                countdownCell.empty();
                break;
            default:
                break;
        }
    };
    window.socketClient.open('polls_student_index');
}
