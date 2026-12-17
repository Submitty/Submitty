import { viewFileFullPanel } from '../../ts/ta-grading';
import { scrollToPage } from '../../ts/ta-grading-rubric';

jest.mock('../../ts/ta-grading', () => ({ viewFileFullPanel: jest.fn() }));
jest.mock('../../ts/utils/vue', () => ({}));

beforeEach(() => {
    document.body.innerHTML = '';
    localStorage.clear();
    viewFileFullPanel.mockClear();
});

test('opens an assigned page from the same split PDF', () => {
    const firstPdf = 'a'.repeat(64);
    const secondPdf = 'b'.repeat(64);
    document.body.innerHTML = `
        <div id="submission_browser"></div>
        <div id="file-view"><span id="grading_file_name">page-01.jpg</span></div>`;
    const [wrongPage, assignedPage] = [firstPdf, secondPdf].map((pdf) => {
        const button = document.createElement('button');
        button.dataset.pdfPagePath = `pdf_annotation_pages/3/${pdf}/page-02.jpg`;
        button.dataset.pdfPageName = 'page-02.jpg';
        document.getElementById('submission_browser').append(button);
        return jest.spyOn(button, 'click');
    });
    const lastPath = encodeURIComponent(`pdf_annotation_pages/3/${secondPdf}/page-01.jpg`);
    // jsdom does not calculate layout, so mark the open panel as visible for jQuery.
    Object.defineProperty(document.getElementById('file-view'), 'offsetWidth', { value: 300 });
    document.getElementById('grading_file_name').dataset.filePath = lastPath;

    scrollToPage(1);
    expect(assignedPage).not.toHaveBeenCalled();
    scrollToPage(2);
    expect(assignedPage).toHaveBeenCalledTimes(1);
    expect(wrongPage).not.toHaveBeenCalled();
    expect(viewFileFullPanel).not.toHaveBeenCalled();
});

test('keeps legacy bulk-upload page navigation', () => {
    document.body.innerHTML = `
        <div class="openable-element-submissions_processed" file-url="legacy-2">.upload_page_02.jpg</div>
        <div class="openable-element-submissions_processed" file-url="legacy-3">.upload_page_03.jpg</div>
        <div class="openable-element-submissions_processed" file-url="other">upload_page_custom.jpg</div>`;
    localStorage.setItem('ta-grading-files-full-view-last-opened', '.upload_page_01.jpg');

    scrollToPage(2);
    expect(viewFileFullPanel).toHaveBeenLastCalledWith('.upload_page_02.jpg', 'legacy-2');
    scrollToPage(10);
    expect(viewFileFullPanel).toHaveBeenLastCalledWith('.upload_page_03.jpg', 'legacy-3');
});

test.each(['upload.pdf', 'ordinary.jpg', 'page-1.jpg'])('opens the assigned PDF page after %s', (filename) => {
    document.body.innerHTML = '<div class="openable-element-submissions" file-url="pdf">upload.pdf</div>';
    localStorage.setItem('ta-grading-files-full-view-last-opened', filename);

    scrollToPage(2);
    expect(viewFileFullPanel).toHaveBeenLastCalledWith('upload.pdf', 'pdf', 1);
});

test('scrolls the open PDF to the assigned page', () => {
    document.body.innerHTML = `
        <div id="file-view">
            <span id="grading_file_name">report.pdf</span>
            <div id="file-content"><div id="viewer">
                <div class="page" id="pageContainer1"></div>
                <div class="page" id="pageContainer2"></div>
            </div></div>
        </div>`;
    Object.defineProperty(document.getElementById('file-view'), 'offsetWidth', { value: 300 });
    Object.defineProperty(document.getElementById('pageContainer2'), 'offsetTop', { value: 400 });

    scrollToPage(2);
    expect(document.getElementById('file-content').scrollTop).toBe(400);
    expect(viewFileFullPanel).not.toHaveBeenCalled();
});
