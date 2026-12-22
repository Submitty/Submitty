import { registerKeyHandler } from './ta-grading-keymap';
import {
    closeComponent,
    CUSTOM_MARK_ID,
    getAnonId,
    getComponentIdByOrder,
    getFirstOpenComponentId,
    getGradeableId,
    getMarkIdFromOrder,
    getNextComponentId,
    getPrevComponentId,
    isSilentEditModeEnabled,
    NO_COMPONENT_ID,
    onToggleEditMode,
    scrollToComponent,
    scrollToOverallComment,
    toggleCommonMark,
    toggleComponent as oldToggleComponent,
} from './ta-grading-rubric';
import { gotoNextStudent, gotoPrevStudent } from './ta-grading-toolbar';

declare global {
    interface Window {
        deleteAttachment(target: string, file_name: string): void;
        openAll (click_class: string, class_modifier: string): void;
        changeCurrentPeer(): void;
        peerComponentMarksChanged (peer_id: string, component_id: string): void;
        clearPeerMarks (submitter_id: string, gradeable_id: string, peer_id: string, csrf_token: string): void;
        savePeerComponent (submitter_id: string, gradeable_id: string, peer_id: string, component_id: string, csrf_token: string): void;
        resolvePeerVersionConflicts (submitter_id: string, gradeable_id: string, peer_id: string, csrf_token: string): void;
        clearAllPeerVersionConflicts (submitter_id: string, gradeable_id: string, anon_id: string, csrf_token: string): void;
        reloadPeerRubric (gradeable_id: string, anon_id: string): Promise<void>;
        newEditPeerComponentsForm(): void;
        imageRotateIcons (iframe: string): void;
        collapseFile (panel: string): void;
        zoomFile(delta: number): void;
        triggerPDFScale?(delta: number): void;
        uploadAttachment(): void;
        // eslint-disable-next-line @typescript-eslint/no-unsafe-function-type
        registerKeyHandler(parameters: object, fn: Function): void;
        updateCookies (): void;
        openFrame(html_file: string, url_file: string, num: string, pdf_full_panel: boolean, panel: string): void;
        changeImagePage(delta: number): void;
        rotateImage(url: string | undefined, rotateBy: string): void;
        viewFileFullPanel(name: string, path: string, page_num: number, panelStr: string): JQueryXHR | undefined;
    }
    interface JQueryStatic {
        active: number;
    }
}

// Used to reset users cookies
const cookie_version = 1;

export function changeStudentArrowTooltips(data: string) {
    const inquiry_status = window.Cookies.get('inquiry_status');
    if (inquiry_status === 'on') {
        data = 'active-inquiry';
    }
    else {
        // if inquiry_status is off, and data equals active inquiry means the user set setting to active-inquiry manually
        // and need to set back to default since user also manually changed inquiry_status to off.
        if (data === 'active-inquiry') {
            data = 'default';
        }
    }
    // eslint-disable-next-line no-useless-assignment
    let component_id = NO_COMPONENT_ID;
    switch (data) {
        case 'ungraded':
            component_id = getFirstOpenComponentId(false);
            if (component_id === NO_COMPONENT_ID) {
                $('#prev-student-navlink')
                    .find('i')
                    .first()
                    .attr('title', 'Previous ungraded student');
                $('#next-student-navlink')
                    .find('i')
                    .first()
                    .attr('title', 'Next ungraded student');
            }
            else {
                $('#prev-student-navlink')
                    .find('i')
                    .first()
                    .attr(
                        'title',
                        `Previous ungraded student (${$(`#component-${component_id}`).find('.component-title').text().trim()})`,
                    );
                $('#next-student-navlink')
                    .find('i')
                    .first()
                    .attr(
                        'title',
                        `Next ungraded student (${$(`#component-${component_id}`).find('.component-title').text().trim()})`,
                    );
            }
            break;
        case 'itempool':
            component_id = getFirstOpenComponentId(true);
            if (component_id === NO_COMPONENT_ID) {
                $('#prev-student-navlink')
                    .find('i')
                    .first()
                    .attr('title', 'Previous student');
                $('#next-student-navlink')
                    .find('i')
                    .first()
                    .attr('title', 'Next student');
            }
            else {
                $('#prev-student-navlink')
                    .find('i')
                    .first()
                    .attr(
                        'title',
                        `Previous student (item ${$(`#component-${component_id}`).attr('data-itempool_id')}; ${$(`#component-${component_id}`).find('.component-title').text().trim()})`,
                    );
                $('#next-student-navlink')
                    .find('i')
                    .first()
                    .attr(
                        'title',
                        `Next student (item ${$(`#component-${component_id}`).attr('data-itempool_id')}; ${$(`#component-${component_id}`).find('.component-title').text().trim()})`,
                    );
            }
            break;
        case 'ungraded-itempool':
            component_id = getFirstOpenComponentId(true);
            if (component_id === NO_COMPONENT_ID) {
                component_id = getFirstOpenComponentId();
                if (component_id === NO_COMPONENT_ID) {
                    $('#prev-student-navlink')
                        .find('i')
                        .first()
                        .attr('title', 'Previous ungraded student');
                    $('#next-student-navlink')
                        .find('i')
                        .first()
                        .attr('title', 'Next ungraded student');
                }
                else {
                    $('#prev-student-navlink')
                        .find('i')
                        .first()
                        .attr(
                            'title',
                            `Previous ungraded student (${$(`#component-${component_id}`).find('.component-title').text().trim()})`,
                        );
                    $('#next-student-navlink')
                        .find('i')
                        .first()
                        .attr(
                            'title',
                            `Next ungraded student (${$(`#component-${component_id}`).find('.component-title').text().trim()})`,
                        );
                }
            }
            else {
                $('#prev-student-navlink')
                    .find('i')
                    .first()
                    .attr(
                        'title',
                        `Previous ungraded student (item ${$(`#component-${component_id}`).attr('data-itempool_id')}; ${$(`#component-${component_id}`).find('.component-title').text().trim()})`,
                    );
                $('#next-student-navlink')
                    .find('i')
                    .first()
                    .attr(
                        'title',
                        `Next ungraded student (item ${$(`#component-${component_id}`).attr('data-itempool_id')}; ${$(`#component-${component_id}`).find('.component-title').text().trim()})`,
                    );
            }
            break;
        case 'inquiry':
            component_id = getFirstOpenComponentId();
            if (component_id === NO_COMPONENT_ID) {
                $('#prev-student-navlink')
                    .find('i')
                    .first()
                    .attr('title', 'Previous student with inquiry');
                $('#next-student-navlink')
                    .find('i')
                    .first()
                    .attr('title', 'Next student with inquiry');
            }
            else {
                $('#prev-student-navlink')
                    .find('i')
                    .first()
                    .attr(
                        'title',
                        `Previous student with inquiry (${$(`#component-${component_id}`).find('.component-title').text().trim()})`,
                    );
                $('#next-student-navlink')
                    .find('i')
                    .first()
                    .attr(
                        'title',
                        `Next student with inquiry (${$(`#component-${component_id}`).find('.component-title').text().trim()})`,
                    );
            }
            break;
        case 'active-inquiry':
            component_id = getFirstOpenComponentId();
            if (component_id === NO_COMPONENT_ID) {
                $('#prev-student-navlink')
                    .find('i')
                    .first()
                    .attr('title', 'Previous student with active inquiry');
                $('#next-student-navlink')
                    .find('i')
                    .first()
                    .attr('title', 'Next student with active inquiry');
            }
            else {
                $('#prev-student-navlink')
                    .find('i')
                    .first()
                    .attr(
                        'title',
                        `Previous student with active inquiry (${$(`#component-${component_id}`).find('.component-title').text().trim()})`,
                    );
                $('#next-student-navlink')
                    .find('i')
                    .first()
                    .attr(
                        'title',
                        `Next student with active inquiry (${$(`#component-${component_id}`).find('.component-title').text().trim()})`,
                    );
            }
            break;
        default:
            $('#prev-student-navlink')
                .find('i')
                .first()
                .attr('title', 'Previous student');
            $('#next-student-navlink')
                .find('i')
                .first()
                .attr('title', 'Next student');
            break;
    }
}

window.updateCookies = function (clear_open_files: boolean = false) {
    window.Cookies.set('silent_edit_enabled', String(isSilentEditModeEnabled()), {
        path: '/',
    });
    const autoscroll = $('#autoscroll_id').is(':checked') ? 'on' : 'off';
    window.Cookies.set('autoscroll', autoscroll, { path: '/' });

    let open_files_array: string[] = [];
    if (!clear_open_files) {
        // keep open files persistent across cookie updates
        const prev_open_files = localStorage.getItem('open_files') || '[]';
        const prev_open_files_array = JSON.parse(prev_open_files) as string[];
        open_files_array = open_files_array.concat(prev_open_files_array);
        // search for and add open files to our array, then remove closed files
        $('#file-container')
            .children()
            .each(function () {
                $(this)
                    .children('div[id^=div_viewer_]')
                    .each(function () {
                        open_files_array = open_files_array.concat(findAllOpenFiles($(this)));
                        const closed_files_array: string[] = findAllClosedFiles($(this));
                        open_files_array = open_files_array.filter((item) => !closed_files_array.includes(item));
                    });
            });
    }
    // remove duplicates from the auto-open list
    open_files_array = open_files_array.filter((item, index) => open_files_array.indexOf(item) === index);

    localStorage.setItem('open_files', JSON.stringify(open_files_array));

    // The list used to live in a cookie that grew large enough to break websocket handshakes.
    window.Cookies.remove('open_files', { path: '/' });
    window.Cookies.set('cookie_version', String(cookie_version), { path: '/' });
};
// expand all files in Submissions and Results section
window.openAll = function (click_class: string, class_modifier: string) {
    const toClose = $(
        `#div_viewer_${$(`.${click_class}${class_modifier}`).attr('data-viewer_id')}`,
    ).hasClass('open');

    $('#submission_browser')
        .find(`.${click_class}${class_modifier}`)
        .each(function () {
            // Check that the file is not a PDF before clicking on it
            const viewerID = $(this).attr('data-viewer_id');
            if (
                ($(this).parent().hasClass('file-viewer')
                    && $(`#file_viewer_${viewerID}`).hasClass('shown')
                    === toClose)
                || ($(this).parent().hasClass('div-viewer')
                    && $(`#div_viewer_${viewerID}`).hasClass('open') === toClose)
            ) {
                const innerText = Object.values($(this))[0].innerText;
                if (innerText.slice(-4) !== '.pdf') {
                    $(this).click();
                }
            }
        });
};

function openDiv(num: string) {
    const elem = $(`#div_viewer_${num}`);
    if (elem.hasClass('open')) {
        elem.hide();
        elem.removeClass('open');
        $($($(elem.parent().children()[0]).children()[0]).children()[0])
            .removeClass('fa-folder-open')
            .addClass('fa-folder');
    }
    else {
        elem.show();
        elem.addClass('open');
        $($($(elem.parent().children()[0]).children()[0]).children()[0])
            .removeClass('fa-folder')
            .addClass('fa-folder-open');
    }
    return false;
}
window.openDiv = openDiv;

// finds all the open files and folders and stores them in stored_paths
function findAllOpenFiles(elem: JQuery<HTMLElement>, current_path: string = '', path: string = elem[0].dataset.file_name!, stored_paths: string[] = [], first: boolean = true) {
    if (first === true) {
        current_path += path;
        if ($(elem)[0].classList.contains('open')) {
            stored_paths.push(path);
        }
        else {
            return [];
        }
    }
    else {
        current_path += `#$SPLIT#$${path}`;
    }

    $(elem)
        .children()
        .each(function () {
            $(this)
                .children('div[id^=file_viewer_]')
                .each(function () {
                    if ($(this)[0].classList.contains('shown')) {
                        stored_paths.push(
                            `${current_path}#$SPLIT#$${$(this)[0].dataset.file_name}`,
                        );
                    }
                });
        });

    $(elem)
        .children()
        .each(function () {
            $(this)
                .children('div[id^=div_viewer_]')
                .each(function () {
                    if ($(this)[0].classList.contains('open')) {
                        stored_paths.push(
                            `${current_path}#$SPLIT#$${$(this)[0].dataset.file_name}`,
                        );
                        stored_paths = findAllOpenFiles(
                            $(this),
                            current_path,
                            $(this)[0].dataset.file_name,
                            stored_paths,
                            false,
                        );
                    }
                });
        });
    return stored_paths;
}

// finds all the closed files and folders and stores them in stored_paths
function findAllClosedFiles(elem: JQuery<HTMLElement>, current_path: string = '', path: string = elem[0].dataset.file_name!, stored_paths: string[] = [], first: boolean = true) {
    if (first === true) {
        current_path += path;
        if (!$(elem)[0].classList.contains('open')) {
            stored_paths.push(path);
        }
    }
    else {
        current_path += `#$SPLIT#$${path}`;
    }

    $(elem)
        .children()
        .each(function () {
            $(this)
                .children('div[id^=file_viewer_]')
                .each(function () {
                    if (!$(this)[0].classList.contains('shown')) {
                        stored_paths.push(
                            `${current_path}#$SPLIT#$${$(this)[0].dataset.file_name}`,
                        );
                    }
                });
        });

    $(elem)
        .children()
        .each(function () {
            $(this)
                .children('div[id^=div_viewer_]')
                .each(function () {
                    if (!$(this)[0].classList.contains('open')) {
                        stored_paths.push(
                            `${current_path}#$SPLIT#$${$(this)[0].dataset.file_name}`,
                        );
                    }
                    stored_paths = findAllClosedFiles(
                        $(this),
                        current_path,
                        $(this)[0].dataset.file_name,
                        stored_paths,
                        false,
                    );
                });
        });
    return stored_paths;
}

window.changeCurrentPeer = function () {
    const peer = $('#edit-peer-select').val() as string;
    $('.edit-peer-components-block').hide();
    $(`#edit-peer-components-form-${peer}`).show();
};

window.peerComponentMarksChanged = function (peer_id: string, component_id: string) {
    $(`.peer-save-component[data-component-id="${component_id}"][data-peer-id="${peer_id}"]`).addClass('btn-primary');
};

window.clearPeerMarks = function (submitter_id: string, gradeable_id: string, peer_id: string, csrf_token: string) {
    const confirmed = confirm(`Are you sure you want to delete all grading from ${peer_id}?`);
    if (!confirmed) {
        return;
    }
    const url = buildCourseUrl([
        'gradeable',
        gradeable_id,
        'grading',
        'clear_peer_marks',
    ]);
    $.ajax({
        url,
        data: {
            csrf_token,
            peer_id,
            submitter_id,
        },
        type: 'POST',
        success: function () {
            console.log('Successfully deleted peer marks');
            window.location.reload();
        },
        error: function () {
            console.log('Failed to delete peer marks');
        },
    });
};

window.savePeerComponent = function (submitter_id: string, gradeable_id: string, peer_id: string, component_id: string, csrf_token: string) {
    const mark_ids = $(
        `.peer-edit-mark[data-component-id="${component_id}"][data-peer-id="${peer_id}"]:checked`,
    ).map(function () {
        return $(this).val();
    }).get();
    const url = buildCourseUrl([
        'gradeable',
        gradeable_id,
        'grading',
        'save_peer_component',
    ]);
    $.ajax({
        url,
        data: {
            csrf_token,
            peer_id,
            submitter_id,
            component_id,
            mark_ids,
        },
        type: 'POST',
        success: function () {
            const save_status = $(`.peer-component-save-status[data-component-id="${component_id}"][data-peer-id="${peer_id}"]`);
            save_status.text('Saved');
            $(`.peer-save-component[data-component-id="${component_id}"][data-peer-id="${peer_id}"]`).removeClass('btn-primary');
            $(`.peer-edit-version-warning[data-component-id="${component_id}"][data-peer-id="${peer_id}"]`).remove();
            void window.reloadPeerRubric(gradeable_id, getAnonId());
            setTimeout(() => {
                save_status.text('');
            }, 2000);
        },
        error: function () {
            const save_status = $(`.peer-component-save-status[data-component-id="${component_id}"][data-peer-id="${peer_id}"]`);
            save_status.text('Save failed');
        },
    });
};

window.resolvePeerVersionConflicts = function (submitter_id: string, gradeable_id: string, peer_id: string, csrf_token: string) {
    const confirmation = confirm('Are you sure you want to update the version for all components without separately inspecting each component?');
    if (!confirmation) {
        return;
    }
    const url = buildCourseUrl([
        'gradeable',
        gradeable_id,
        'grading',
        'resolve_peer_version_conflicts',
    ]);

    $.ajax({
        url,
        data: {
            csrf_token,
            peer_id,
            submitter_id,
        },
        type: 'POST',
        success: function () {
            $(`.peer-edit-version-warning[data-peer-id="${peer_id}"]`).remove();
            $(`.clear-peer-version-conflicts[data-peer-id="${peer_id}"]`).remove();
            void window.reloadPeerRubric(gradeable_id, getAnonId());
        },
        error: function () {
            console.log('Failed to resolve peer version conflicts');
        },
    });
};

window.clearAllPeerVersionConflicts = function (submitter_id: string, gradeable_id: string, anon_id: string, csrf_token: string) {
    const confirmation = confirm('Are you sure you want to update the version for all components for all graders without separately inspecting each component?');
    if (!confirmation) {
        return;
    }
    const url = buildCourseUrl([
        'gradeable',
        gradeable_id,
        'grading',
        'clear_all_peer_version_conflicts',
    ]);
    $.ajax({
        url,
        data: {
            csrf_token,
            submitter_id,
        },
        type: 'POST',
        success: function () {
            void window.reloadPeerRubric(gradeable_id, anon_id);
        },
        error: function () {
            console.log('Failed to clear all peer version conflicts');
        },
    });
};

window.newEditPeerComponentsForm = function () {
    $('.popup-form').css('display', 'none');
    const form = $('#edit-peer-components-form');
    form.css('display', 'block');
    captureTabInModal('edit-peer-components-form');
};

function rotateImage(url: string | undefined, rotateBy: string) {
    let rotate: number | string | null = sessionStorage.getItem(`image-rotate-${url}`);
    if (rotate) {
        rotate = parseInt(rotate);
        if (isNaN(rotate)) {
            rotate = 0;
        }
    }
    else {
        rotate = 0;
    }
    if (rotateBy === 'cw') {
        rotate = (rotate + 90) % 360;
    }
    else if (rotateBy === 'ccw') {
        rotate = (rotate - 90) % 360;
    }
    $(`iframe[src="${url}"]`).each(function () {
        const img = $(this).contents().find('img');
        if (img && $(this).data('rotate') !== rotate) {
            $(this).data('rotate', rotate);
            if ($(this).data('observingImageResize') === undefined) {
                $(this).data('observingImageResize', false);
            }
            resizeImageIFrame(img, $(this));
            if ($(this).data('observingImageResize') === false) {
                const iFrameTarget = $(this);
                const observer = new ResizeObserver(() => {
                    resizeImageIFrame(img, iFrameTarget);
                });
                observer.observe($(this)[0]);
                $(this).data('observingImageResize', true);
            }
        }
    });
    sessionStorage.setItem(`image-rotate-${url}`, rotate.toString());
}
window.rotateImage = rotateImage;

function resizeImageIFrame(imageTarget: JQuery<HTMLImageElement>, iFrameTarget: JQuery<HTMLElement>) {
    if (imageTarget.parent().is(':visible')) {
        const rotateAngle = iFrameTarget.data('rotate') as number;
        if (rotateAngle === 0) {
            imageTarget.css('transform', '');
        }
        else {
            imageTarget.css('transform', `rotate(${rotateAngle}deg)`);
        }
        imageTarget.css(
            'transform',
            `translateY(${-imageTarget.get(0)!.getBoundingClientRect().top}px) rotate(${rotateAngle}deg)`,
        );
        const iFrameBody = iFrameTarget.contents().find('body').first();
        const boundsHeight = iFrameBody[0].scrollHeight;
        let height = 500;
        if (
            iFrameTarget.css('max-height').length !== 0
            && parseInt(iFrameTarget.css('max-height')) >= 0
        ) {
            height = parseInt(iFrameTarget.css('max-height'));
        }
        if (boundsHeight > height) {
            iFrameBody.css('overflow-y', '');
            iFrameTarget.height(height);
        }
        else {
            iFrameBody.css('overflow-y', 'hidden');
            iFrameTarget.height(boundsHeight);
        }
    }
}

window.imageRotateIcons = function (iframe: string) {
    const iframeTarget = $(`iframe#${iframe}`);
    const contentType = (iframeTarget.contents().get(0) as Document).contentType;

    // eslint-disable-next-line eqeqeq
    if (contentType != undefined && contentType.startsWith('image')) {
        if (iframeTarget.attr('id')!.endsWith('_full_panel_iframe')) {
            const imageRotateBar = iframeTarget
                .parent()
                .parent()
                .parent()
                .find('.image-rotate-bar')
                .first();
            imageRotateBar.show();
            imageRotateBar
                .find('.image-rotate-icon-ccw')
                .first()
                .attr(
                    'onclick',
                    `rotateImage('${iframeTarget.attr('src')}', 'ccw')`,
                );
            imageRotateBar
                .find('.image-rotate-icon-cw')
                .first()
                .attr(
                    'onclick',
                    `rotateImage('${iframeTarget.attr('src')}', 'cw')`,
                );
            if (
                sessionStorage.getItem(
                    `image-rotate-${iframeTarget.attr('src')}`,
                )
            ) {
                rotateImage(iframeTarget.attr('src'), 'none');
            }
        }
        else if (iframeTarget.parent().data('image-rotate-icons') !== true) {
            iframeTarget.parent().data('image-rotate-icons', true);
            iframeTarget.before(`<div class="image-rotate-bar">
                              <a class="image-rotate-icon-ccw" onclick="rotateImage('${iframeTarget.attr('src')}', 'ccw')">
                              <i class="fas fa-undo" title="Rotate image counterclockwise"></i></a>
                              <a class="image-rotate-icon-cw" onclick="rotateImage('${iframeTarget.attr('src')}', 'cw')">
                              <i class="fas fa-redo" title="Rotate image clockwise"></i></a>
                              </div>`);

            if (
                sessionStorage.getItem(
                    `image-rotate-${iframeTarget.attr('src')}`,
                )
            ) {
                rotateImage(iframeTarget.attr('src'), 'none');
            }
        }
    }
};

function openFrame(
    html_file: string,
    url_file: string,
    num: string,
    pdf_full_panel = true,
    panel: string = 'submission',
) {
    const iframe = $(`#file_viewer_${num}`);
    const display_file_url = buildCourseUrl(['display_file']);
    if (!iframe.hasClass('open') || iframe.hasClass('full_panel')) {
        const iframeId = `file_viewer_${num}_iframe`;
        let directory = '';
        if (url_file.includes('user_assignment_settings.json')) {
            directory = 'submission_versions';
        }
        else if (url_file.includes('submissions_processed')) {
            directory = 'submissions_processed';
        }
        else if (url_file.includes('submissions')) {
            directory = 'submissions';
        }
        else if (url_file.includes('results_public')) {
            directory = 'results_public';
        }
        else if (url_file.includes('results')) {
            directory = 'results';
        }
        else if (url_file.includes('checkout')) {
            directory = 'checkout';
        }
        else if (url_file.includes('attachments')) {
            directory = 'attachments';
        }
        // handle pdf
        if (
            pdf_full_panel
            && url_file.substring(url_file.length - 3) === 'pdf'
        ) {
            viewFileFullPanel(html_file, url_file, 0, panel);
        }
        else {
            const forceFull
                = url_file.substring(url_file.length - 3) === 'pdf' ? 500 : -1;
            const targetHeight = iframe.hasClass('full_panel') ? 1200 : 500;
            const frameHtml = `
        <iframe id="${iframeId}" onload="resizeFrame('${iframeId}', ${targetHeight}, ${forceFull}); imageRotateIcons('${iframeId}');"
                src="${display_file_url}?dir=${encodeURIComponent(directory)}&file=${encodeURIComponent(html_file)}&path=${encodeURIComponent(url_file)}&ta_grading=true&gradeable_id=${$('#submission_browser').data('gradeable-id')}"
                width="95%">
        </iframe>
      `;
            iframe.html(frameHtml);
            iframe.addClass('open');
        }
    }
    if (
        !iframe.hasClass('full_panel')
        && (!pdf_full_panel || url_file.substring(url_file.length - 3) !== 'pdf')
    ) {
        if (!iframe.hasClass('shown')) {
            iframe.show();
            iframe.addClass('shown');
            $($($(iframe.parent().children()[0]).children()[0]).children()[0])
                .removeClass('fa-plus-circle')
                .addClass('fa-minus-circle');
        }
        else {
            iframe.hide();
            iframe.removeClass('shown');
            $($($(iframe.parent().children()[0]).children()[0]).children()[0])
                .removeClass('fa-minus-circle')
                .addClass('fa-plus-circle');
        }
    }
    return false;
}
window.openFrame = openFrame;

type FileFullPanelOptions = keyof typeof fileFullPanelOptions;
const fileFullPanelOptions = {
    submission: {
        // Main viewer (submission panel)
        viewer: '#viewer',
        fileView: '#file-view',
        gradingFileName: '#grading_file_name',
        panel: '#submission_browser',
        innerPanel: '#directory_view',
        saveStatus: '#save_status',
        fileContent: '#file-content',
        fullPanel: 'full_panel',
        imageRotateBar: '#image-rotate-icons-bar',
        pdf: true,
    },
    notebook: {
        // Notebook panel
        viewer: '#notebook-viewer',
        fileView: '#notebook-file-view',
        gradingFileName: '#notebook_grading_file_name',
        panel: '#notebook_view',
        innerPanel: '#notebook-main-view',
        saveStatus: '#notebook_save_status', // TODO
        fileContent: '#notebook-file-content',
        fullPanel: 'notebook_full_panel',
        imageRotateBar: '#notebook-image-rotate-icons-bar',
        pdf: false,
    },
};

export function viewFileFullPanel(name: string, path: string, page_num = 0, panelStr: string = 'submission') {
    const panel = panelStr as FileFullPanelOptions;
    if ($(fileFullPanelOptions[panel]['viewer']).length !== 0) {
        $(fileFullPanelOptions[panel]['viewer']).remove();
    }

    $(fileFullPanelOptions[panel]['imageRotateBar']).hide();

    const promise = loadFileForFullView(name, path, page_num, panel);
    // .show() would set display: block and undo the column layout in electronic.css.
    // Queued so a collapse that is still animating can't hide the view again when it finishes.
    $(fileFullPanelOptions[panel]['fileView']).queue((next) => {
        $(fileFullPanelOptions[panel]['fileView']).css('display', 'flex');
        next();
    });
    $(fileFullPanelOptions[panel]['gradingFileName']).text(name);
    const precision
        = $(fileFullPanelOptions[panel]['panel']).width()!
            - $(fileFullPanelOptions[panel]['innerPanel']).width()!;
    const offset = $(fileFullPanelOptions[panel]['panel']).width()! - precision;
    $(fileFullPanelOptions[panel]['innerPanel']).animate(
        { left: `+=${-offset}px` },
        200,
    );
    $(fileFullPanelOptions[panel]['innerPanel']).hide();
    $(fileFullPanelOptions[panel]['fileView'])
        .animate({ left: `+=${-offset}px` }, 200)
        .promise();
    return promise;
}
window.viewFileFullPanel = viewFileFullPanel;

let currentImagePath: string | null = null;
// incremented on every file load so stale image responses can be discarded
let imageLoadId = 0;

function safeDecode(value: string): string {
    try {
        return decodeURIComponent(value);
    }
    catch {
        return value;
    }
}

function hidePageControls() {
    document.getElementById('file-page-controls')?.classList.add('hide');
}

function getPageLinks(): HTMLElement[] {
    return Array.from(document.querySelectorAll<HTMLElement>(
        '#file-container a.openable-element-submissions_processed.image-file',
    ));
}

function findCurrentPageIndex(links: HTMLElement[]): number {
    return links.findIndex(
        (l) => safeDecode(l.getAttribute('file-url')!) === currentImagePath,
    );
}

function updatePageControls() {
    const controls = document.getElementById('file-page-controls');
    if (!controls) {
        return;
    }
    const links = getPageLinks();
    const idx = findCurrentPageIndex(links);
    if (idx === -1 || links.length < 2) {
        controls.classList.add('hide');
        return;
    }
    controls.classList.remove('hide');
    document.getElementById('file-page-display')!.textContent = `Page ${idx + 1} / ${links.length}`;
    (document.getElementById('file-page-prev') as HTMLButtonElement).disabled = idx === 0;
    (document.getElementById('file-page-next') as HTMLButtonElement).disabled = idx === links.length - 1;
}

window.changeImagePage = function (delta: number) {
    const links = getPageLinks();
    const idx = findCurrentPageIndex(links);
    if (idx === -1) {
        return;
    }
    const target = links[idx + delta];
    if (!target) {
        return;
    }
    if (
        $('#annotation-status').attr('data-unsaved') === 'true'
        && !window.confirm('You have unsaved annotations. Leave this page?')
    ) {
        return;
    }
    const name = target.dataset.file_name!;
    const path = target.getAttribute('file-url')!;
    loadFileForFullView(name, path, 0, 'submission');
};

function loadFileForFullView(name: string, path: string, page_num: number, panelStr: string = 'submission') {
    const panel = panelStr as FileFullPanelOptions;
    // Store the file name of the last opened file for scrolling when switching between students
    localStorage.setItem('ta-grading-files-full-view-last-opened', name);

    const extension = name.split('.').pop();
    if (fileFullPanelOptions[panel]['pdf'] && extension === 'pdf') {
        if (typeof window.cleanupAnnotationEditor === 'function') {
            window.cleanupAnnotationEditor();
        }
        hidePageControls();
        currentImagePath = null;
        const pdfLoadId = ++imageLoadId;
        const gradeable_id = document.getElementById(
            fileFullPanelOptions[panel]['panel'].substring(1),
        )!.dataset.gradeableId;
        const anon_submitter_id = document.getElementById(
            fileFullPanelOptions[panel]['panel'].substring(1),
        )!.dataset.anonSubmitterId;
        $('#save_status').show();
        return $.ajax({
            type: 'POST',
            url: buildCourseUrl(['gradeable', gradeable_id, 'grading', 'pdf']),
            data: {
                user_id: anon_submitter_id,
                filename: name,
                file_path: path,
                page_num: page_num,
                is_anon: true,
                csrf_token: window.csrfToken,
            },
            success: function (data: string) {
                if (pdfLoadId !== imageLoadId) {
                    return;
                }
                // Clear previous PDF content before appending new content
                $('#file-content').empty();
                $('#file-content').append(data);
            },
        });
    }
    else {
        // Check if the file is an image
        const isImage = isImageFile(name);

        if (isImage) {
            // For images, use server-side annotation system
            const gradeable_id = document.getElementById(
                fileFullPanelOptions[panel]['panel'].substring(1),
            )!.dataset.gradeableId;
            const anon_submitter_id = document.getElementById(
                fileFullPanelOptions[panel]['panel'].substring(1),
            )!.dataset.anonSubmitterId;
            $(fileFullPanelOptions[panel]['saveStatus']).show();
            const isSubmissionPanel = panel === 'submission';
            const loadId = isSubmissionPanel ? ++imageLoadId : imageLoadId;
            const requestedPath = safeDecode(path);

            return $.ajax({
                type: 'POST',
                url: buildCourseUrl(['gradeable', gradeable_id, 'grading', 'img']),
                data: {
                    user_id: anon_submitter_id,
                    filename: name,
                    file_path: path,
                    is_anon: true,
                    csrf_token: window.csrfToken,
                },
                success: function (data: string | { message?: string }) {
                    if (isSubmissionPanel && loadId !== imageLoadId) {
                        return;
                    }
                    if (typeof data !== 'string') {
                        // The server sent a JSON failure instead of the image HTML; keep the current page
                        $(fileFullPanelOptions[panel]['saveStatus'])
                            .text(`Error: ${data.message ?? 'Could not load the image'}`)
                            .css('color', 'red');
                        return;
                    }
                    if (isSubmissionPanel) {
                        currentImagePath = requestedPath;
                    }
                    $(fileFullPanelOptions[panel]['gradingFileName']).text(name);
                    const saveStatus = $(fileFullPanelOptions[panel]['saveStatus']);
                    if (saveStatus.text().startsWith('Error:')) {
                        saveStatus.text('No changes').css('color', '');
                    }
                    // Clean up annotation editor and reset manager before loading new content
                    if (typeof window.cleanupAnnotationEditor === 'function') {
                        window.cleanupAnnotationEditor();
                    }

                    // Clear previous image content before appending new content
                    $(fileFullPanelOptions[panel]['fileContent']).empty();
                    $(fileFullPanelOptions[panel]['fileContent']).append(data);
                    if (panel === 'submission') {
                        window.initImageZoom();
                    }
                    if (isSubmissionPanel) {
                        updatePageControls();
                    }
                },
            });
        }
        else {
            if (typeof window.cleanupAnnotationEditor === 'function') {
                window.cleanupAnnotationEditor();
            }
            $(fileFullPanelOptions[panel]['saveStatus']).hide();
            if (panel === 'submission') {
                hidePageControls();
                currentImagePath = null;
                imageLoadId++;
            }
            // For other file types, use the original iframe approach
            $(fileFullPanelOptions[panel]['fileContent']).append(
                `<div id="file_viewer_${fileFullPanelOptions[panel]['fullPanel']}" class="full_panel" data-file_name="" data-file_url=""></div>`,
            );
            $(`#file_viewer_${fileFullPanelOptions[panel]['fullPanel']}`).empty();
            $(`#file_viewer_${fileFullPanelOptions[panel]['fullPanel']}`).attr(
                'data-file_name',
                '',
            );
            $(`#file_viewer_${fileFullPanelOptions[panel]['fullPanel']}`).attr(
                'data-file_url',
                '',
            );
            $(`#file_viewer_${fileFullPanelOptions[panel]['fullPanel']}`).attr(
                'data-file_name',
                name,
            );
            $(`#file_viewer_${fileFullPanelOptions[panel]['fullPanel']}`).attr(
                'data-file_url',
                path,
            );
            openFrame(name, path, fileFullPanelOptions[panel]['fullPanel'], false);
            $(
                `#file_viewer_${fileFullPanelOptions[panel]['fullPanel']}_iframe`,
            ).css('max-height', '1200px');
        }
    }
}

// The zoom controls in FileView.twig serve both the image and PDF viewers.
// PDFEmbedded.js defines triggerPDFScale only after a PDF has been opened.
window.zoomFile = function (delta: number) {
    if (!window.zoomImage(delta)) {
        window.triggerPDFScale?.(delta);
    }
};

window.collapseFile = function (rawPanel: string = 'submission') {
    const panel: FileFullPanelOptions = rawPanel as FileFullPanelOptions;
    if (panel === 'submission') {
        currentImagePath = null;
        imageLoadId++;
        hidePageControls();
    }
    // Removing these two to reset the full panel viewer.
    $(`#file_viewer_${fileFullPanelOptions[panel]['fullPanel']}`).remove();
    // Also remove image annotation containers
    $(`${fileFullPanelOptions[panel]['fileContent']}`).empty();

    // Clean up any open annotation editor when collapsing files
    if (typeof window.cleanupAnnotationEditor === 'function') {
        window.cleanupAnnotationEditor();
    }

    if (fileFullPanelOptions[panel]['pdf']) {
        $('#content-wrapper').remove();
    }
    $(fileFullPanelOptions[panel]['innerPanel']).show();
    const offset2 = $(fileFullPanelOptions[panel]['innerPanel']).width();
    // An absolute target ends in the right place even when queued behind an unfinished open
    $(fileFullPanelOptions[panel]['innerPanel']).animate(
        { left: 0 },
        200,
    );
    $(fileFullPanelOptions[panel]['fileView']).animate(
        { left: `+=${offset2}px` },
        200,
        () => {
            $(fileFullPanelOptions[panel]['fileView']).css('left', '');
            $(fileFullPanelOptions[panel]['fileView']).hide();
        },
    );
};

let uploadedAttachmentIndex = 1;

window.uploadAttachment = function () {
    const fileInput: JQuery<HTMLInputElement> = $('#attachment-upload');
    if (fileInput[0].files!.length === 1) {
        const formData = new FormData();
        formData.append('attachment', fileInput[0].files![0]);
        formData.append('anon_id', getAnonId());
        formData.append('csrf_token', window.csrfToken);
        let callAjax = true;
        const userAttachmentList = $('#attachments-list').children().first();
        const origAttachment = userAttachmentList.find(
            `[data-file_name='${CSS.escape(fileInput[0].files![0].name)}']`,
        );
        if (origAttachment.length !== 0) {
            callAjax = confirm(
                `The file '${fileInput[0].files![0].name}' already exists; do you want to overwrite it?`,
            );
        }
        if (callAjax) {
            fileInput.prop('disabled', true);
            $.ajax({
                url: buildCourseUrl([
                    'gradeable',
                    getGradeableId(),
                    'grading',
                    'attachments',
                    'upload',
                ]),
                type: 'POST',
                data: formData,
                contentType: false,
                processData: false,
                dataType: 'json',
                success: function (data: Record<string, string>) {
                    if (!('status' in data) || data['status'] !== 'success') {
                        alert(
                            `An error has occurred trying to upload the attachment: ${data['message']}`,
                        );
                    }
                    else {
                        const renderedData = window.Twig.twig({
                            ref: 'Attachments',
                        }).render({
                            file: data['data'],
                            id: `a-up-${uploadedAttachmentIndex}`,
                            is_grader_view: true,
                            can_modify: true,
                        });
                        uploadedAttachmentIndex++;
                        if (origAttachment.length === 0) {
                            userAttachmentList.append(renderedData);
                        }
                        else {
                            origAttachment
                                .first()
                                .parent()
                                .replaceWith(renderedData);
                        }
                        if (userAttachmentList.children().length === 0) {
                            userAttachmentList.css('display', 'none');
                            $('#attachments-header').css('display', 'none');
                        }
                        else {
                            userAttachmentList.css('display', '');
                            $('#attachments-header').css('display', '');
                        }
                    }
                    fileInput[0].value = '';
                    fileInput.prop('disabled', false);
                },
                error: function (jqXHR, textStatus, errorThrown) {
                    alert(
                        `An error has occurred trying to upload the attachment: ${errorThrown}`,
                    );
                    fileInput[0].value = '';
                    fileInput.prop('disabled', false);
                },
            });
        }
        else {
            fileInput[0].value = '';
        }
    }
};

window.deleteAttachment = function (target: string, file_name: string) {
    const confirmation = confirm(
        `Are you sure you want to delete attachment '${decodeURIComponent(file_name)}'?`,
    );
    if (confirmation) {
        const formData = new FormData();
        formData.append('attachment', file_name);
        formData.append('anon_id', getAnonId());
        formData.append('csrf_token', window.csrfToken);
        $.ajax({
            url: buildCourseUrl([
                'gradeable',
                getGradeableId(),
                'grading',
                'attachments',
                'delete',
            ]),
            type: 'POST',
            data: formData,
            contentType: false,
            processData: false,
            dataType: 'json',
            success: function (data: Record<string, string>) {
                if (!('status' in data) || data['status'] !== 'success') {
                    alert(
                        `An error has occurred trying to delete the attachment: ${data['message']}`,
                    );
                }
                else {
                    $(target).parent().parent().remove();
                    const userAttachmentList = $('#attachments-list')
                        .children()
                        .first();
                    if (userAttachmentList.children().length === 0) {
                        userAttachmentList.css('display', 'none');
                        $('#attachments-header').css('display', 'none');
                    }
                    else {
                        userAttachmentList.css('display', '');
                        $('#attachments-header').css('display', '');
                    }
                }
            },
            error: function (jqXHR, textStatus, errorThrown) {
                alert(
                    `An error has occurred trying to upload the attachment: ${errorThrown}`,
                );
            },
        });
    }
};

// Utility function to check if a file extension is an image
function isImageFile(filename: string): boolean {
    const imageExtensions = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'svg', 'webp', 'tiff', 'tif'];
    const extension = filename.split('.').pop()?.toLowerCase();
    return extension ? imageExtensions.includes(extension) : false;
}

function checkOpenComponentMark(index: number) {
    const component_id = getFirstOpenComponentId();
    if (component_id !== NO_COMPONENT_ID) {
        const mark_id = getMarkIdFromOrder(component_id, index);
        // TODO: Custom mark id is zero as well, should use something unique
        if (mark_id === CUSTOM_MARK_ID || mark_id === 0) {
            return;
        }
        void toggleCommonMark(component_id, mark_id).catch((err: { message: string }) => {
            console.error(err);
            alert(`Error toggling mark! ${err.message}`);
        });
    }
}

async function toggleComponent(component_id: number, saveChanges: boolean, edit_mode: boolean): Promise<void> {
    void edit_mode; // to avoid unused variable warning
    await oldToggleComponent(component_id, saveChanges);
    changeStudentArrowTooltips(
        localStorage.getItem('general-setting-arrow-function') || 'default',
    );
}

$(() => {
    // Navigate to the prev / next student buttons
    registerKeyHandler({ name: 'Previous Student', code: 'ArrowLeft' }, () => {
        gotoPrevStudent();
    });
    registerKeyHandler({ name: 'Next Student', code: 'ArrowRight' }, () => {
        gotoNextStudent();
    });

    // Key handler / shorthand for toggling in between panels
    registerKeyHandler({ name: 'Toggle Autograding Panel', code: 'KeyA' }, () => {
        $('#autograding_results_btn button').trigger('click');
        window.updateCookies();
    });
    registerKeyHandler({ name: 'Toggle Rubric Panel', code: 'KeyG' }, () => {
        $('#grading_rubric_btn button').trigger('click');
        window.updateCookies();
    });
    registerKeyHandler({ name: 'Toggle Submissions Panel', code: 'KeyO' }, () => {
        $('#submission_browser_btn button').trigger('click');
        window.updateCookies();
    });
    registerKeyHandler(
        { name: 'Toggle Student Information Panel', code: 'KeyS' },
        () => {
            $('#student_info_btn button').trigger('click');
            window.updateCookies();
        },
    );
    registerKeyHandler({ name: 'Toggle Grade Inquiry Panel', code: 'KeyX' }, () => {
        $('#grade_inquiry_info_btn button').trigger('click');
        window.updateCookies();
    });
    registerKeyHandler({ name: 'Toggle Discussion Panel', code: 'KeyD' }, () => {
        $('#discussion_browser_btn button').trigger('click');
        window.updateCookies();
    });
    registerKeyHandler({ name: 'Toggle Peer Panel', code: 'KeyP' }, () => {
        $('#peer_info_btn button').trigger('click');
        window.updateCookies();
    });

    registerKeyHandler({ name: 'Toggle Notebook Panel', code: 'KeyN' }, () => {
        $('#notebook-view-btn button').trigger('click');
        window.updateCookies();
    });
    registerKeyHandler(
        { name: 'Toggle Solution/TA-Notes Panel', code: 'KeyT' },
        () => {
            $('#solution_ta_notes_btn button').trigger('click');
            window.updateCookies();
        },
    );

    registerKeyHandler({ name: 'Open Next Component', code: 'ArrowDown' }, (e: { preventDefault: () => void }) => {
        const openComponentId = getFirstOpenComponentId();
        const numComponents = $('#component-list').find(
            '.component-container',
        ).length;

        // Note: we use the 'toggle' functions instead of the 'open' functions
        //  Since the 'open' functions don't close any components
        if (openComponentId === NO_COMPONENT_ID) {
        // No component is open, so open the first one
            const componentId = getComponentIdByOrder(0);
            void toggleComponent(componentId, true, false).then(() => {
                scrollToComponent(componentId);
            });
        }
        else if (openComponentId === getComponentIdByOrder(numComponents - 1)) {
        // Last component is open, close it and then open and scroll to first component
            void closeComponent(openComponentId, true).then(() => {
                const componentId = getComponentIdByOrder(0);
                void toggleComponent(componentId, true, false).then(() => {
                    scrollToComponent(componentId);
                });
            });
        }
        else {
        // Any other case, open the next one
            const nextComponentId = getNextComponentId(openComponentId);
            void toggleComponent(nextComponentId, true, false).then(() => {
                scrollToComponent(nextComponentId);
            });
        }
        e.preventDefault();
    });

    registerKeyHandler(
        { name: 'Open Previous Component', code: 'ArrowUp' },
        (e: { preventDefault: () => void }) => {
            const openComponentId = getFirstOpenComponentId();
            const numComponents = $('#component-list').find(
                '.component-container',
            ).length;

            // Note: we use the 'toggle' functions instead of the 'open' functions
            //  Since the 'open' functions don't close any components
            if (openComponentId === NO_COMPONENT_ID) {
            // No Component is open, so open the overall comment
            // Targets the box outside of the container, can use tab to focus comment
            // TODO: Add "Overall Comment" focusing, control
                scrollToOverallComment();
            }
            else if (openComponentId === getComponentIdByOrder(0)) {
            // First component is open, close it and then open and scroll to the last one
                void closeComponent(openComponentId, true).then(() => {
                    const componentId = getComponentIdByOrder(numComponents - 1);
                    void toggleComponent(componentId, true, false).then(() => {
                        scrollToComponent(componentId);
                    });
                });
            }
            else {
            // Any other case, open the previous one
                const prevComponentId = getPrevComponentId(openComponentId);
                void toggleComponent(prevComponentId, true, false).then(() => {
                    scrollToComponent(prevComponentId);
                });
            }
            e.preventDefault();
        },
    );

    // -----------------------------------------------------------------------------
    // Misc rubric options
    registerKeyHandler({ name: 'Toggle Rubric Edit Mode', code: 'KeyE' }, () => {
        const editBox = $('#edit-mode-enabled');
        editBox.prop('checked', !editBox.prop('checked'));
        void onToggleEditMode();
        window.updateCookies();
    });

    // -----------------------------------------------------------------------------
    // Selecting marks

    registerKeyHandler(
        { name: 'Select Full/No Credit Mark', code: 'Digit0' },
        () => {
            checkOpenComponentMark(0);
        },
    );
    registerKeyHandler({ name: 'Select Mark 1', code: 'Digit1' }, () => {
        checkOpenComponentMark(1);
    });
    registerKeyHandler({ name: 'Select Mark 2', code: 'Digit2' }, () => {
        checkOpenComponentMark(2);
    });
    registerKeyHandler({ name: 'Select Mark 3', code: 'Digit3' }, () => {
        checkOpenComponentMark(3);
    });
    registerKeyHandler({ name: 'Select Mark 4', code: 'Digit4' }, () => {
        checkOpenComponentMark(4);
    });
    registerKeyHandler({ name: 'Select Mark 5', code: 'Digit5' }, () => {
        checkOpenComponentMark(5);
    });
    registerKeyHandler({ name: 'Select Mark 6', code: 'Digit6' }, () => {
        checkOpenComponentMark(6);
    });
    registerKeyHandler({ name: 'Select Mark 7', code: 'Digit7' }, () => {
        checkOpenComponentMark(7);
    });
    registerKeyHandler({ name: 'Select Mark 8', code: 'Digit8' }, () => {
        checkOpenComponentMark(8);
    });
    registerKeyHandler({ name: 'Select Mark 9', code: 'Digit9' }, () => {
        checkOpenComponentMark(9);
    });
});
