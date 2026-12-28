import { viewFileFullPanel } from '../../ts/ta-grading';

jest.mock('../../ts/ta-grading-keymap', () => ({ registerKeyHandler: jest.fn() }));
jest.mock('../../ts/ta-grading-rubric', () => ({}));
jest.mock('../../ts/ta-grading-toolbar', () => ({}));

const previousPath = 'pdf_annotation_pages%2F2%2Fexample%2Fpage-1.jpg';
const nextPath = 'pdf_annotation_pages%2F2%2Fexample%2Fpage-2.jpg';

beforeEach(() => {
    document.body.innerHTML = `
        <div id="submission_browser" data-gradeable-id="hw1" data-anon-submitter-id="anon123">
            <div id="directory_view"></div>
            <div id="file-view">
                <span id="grading_file_name">page-1.jpg</span>
                <div id="file-content">Page 1 image</div>
            </div>
        </div>`;
    document.getElementById('grading_file_name').dataset.filePath = previousPath;
    localStorage.setItem('ta-grading-files-full-view-last-opened', 'page-1.jpg');
    localStorage.setItem('ta-grading-files-full-view-last-path', previousPath);
    global.buildCourseUrl = jest.fn();
    window.initImageZoom = jest.fn();
    $.fx.off = true;
});

afterEach(() => {
    jest.restoreAllMocks();
    localStorage.clear();
    $.fx.off = false;
});

test('keeps the displayed file identity until the next image loads successfully', () => {
    const ajax = jest.spyOn($, 'ajax').mockReturnValue({ abort: jest.fn() });

    viewFileFullPanel('page-2.jpg', nextPath);
    expect(document.getElementById('grading_file_name').dataset.filePath).toBe(previousPath);
    expect(localStorage.getItem('ta-grading-files-full-view-last-path')).toBe(previousPath);

    const [{ success }] = ajax.mock.lastCall;
    success('{"status":"fail","message":"The image file could not be found"}');
    expect(document.getElementById('file-content').textContent).toBe('Page 1 image');
    expect(document.getElementById('grading_file_name').textContent).toBe('page-1.jpg');
    expect(localStorage.getItem('ta-grading-files-full-view-last-opened')).toBe('page-1.jpg');

    viewFileFullPanel('page-2.jpg', nextPath);
    ajax.mock.lastCall[0].success('<div id="image-content-wrapper">Page 2 image</div>');
    expect(document.getElementById('file-content').textContent).toBe('Page 2 image');
    expect(document.getElementById('grading_file_name').dataset.filePath).toBe(nextPath);
    expect(localStorage.getItem('ta-grading-files-full-view-last-opened')).toBe('page-2.jpg');
    expect(localStorage.getItem('ta-grading-files-full-view-last-path')).toBe(nextPath);
});
