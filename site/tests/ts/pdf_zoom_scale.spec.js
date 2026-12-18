/* global __dirname */
import fs from 'fs';
import path from 'path';
import vm from 'vm';

const pdfEmbeddedSource = fs.readFileSync(
    path.resolve(__dirname, '../../public/js/pdf/PDFEmbedded.js'),
    'utf8',
);

function loadPDFEmbedded(overrides = {}) {
    const context = {
        window,
        document,
        localStorage,
        setTimeout,
        clearTimeout,
        atob: window.atob.bind(window),
        console,
        csrfToken: 'test-token',
        $: overrides.$ ?? jest.fn(),
        pdfjsLib: overrides.pdfjsLib ?? { getDocument: jest.fn() },
    };
    vm.runInNewContext(`${pdfEmbeddedSource}\nthis.__testExports = { getSavedPDFScale, RENDER_OPTIONS, renderPDF };`, context);
    return context.__testExports;
}

beforeEach(() => {
    localStorage.clear();
    delete window.triggerPDFScale;
});

afterEach(() => {
    jest.restoreAllMocks();
    jest.useRealTimers();
});

test.each([null, '', 'invalid', '1.3junk', 'NaN', 'Infinity', '-Infinity', '0', '0.2', '5.1'])(
    'defaults to 100%% for saved PDF scale %s',
    (saved) => {
        if (saved !== null) {
            localStorage.setItem('pdf-scale', saved);
        }
        const { getSavedPDFScale, RENDER_OPTIONS } = loadPDFEmbedded();

        expect(getSavedPDFScale()).toBe(1);
        expect(RENDER_OPTIONS.scale).toBe(1);
    },
);

test.each([
    ['0.25', 0.25],
    ['0.5', 0.5],
    ['1', 1],
    ['2.5', 2.5],
    ['5', 5],
])('restores valid saved PDF scale %s', (saved, expected) => {
    localStorage.setItem('pdf-scale', saved);
    const { getSavedPDFScale, RENDER_OPTIONS } = loadPDFEmbedded();

    expect(getSavedPDFScale()).toBe(expected);
    expect(RENDER_OPTIONS.scale).toBe(expected);
});

test('defaults to 100%% when localStorage throws', () => {
    const { getSavedPDFScale } = loadPDFEmbedded();
    jest.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
        throw new Error('storage disabled');
    });

    expect(getSavedPDFScale()).toBe(1);
});

test('re-validates saved PDF scale when reopening a PDF via renderPDF', () => {
    const ajax = jest.fn();
    const $ = Object.assign(jest.fn(), { ajax });
    document.body.dataset.courseUrl = '/courses/s26/sample';

    localStorage.setItem('pdf-scale', '0.5');
    const { RENDER_OPTIONS, renderPDF } = loadPDFEmbedded({ $ });
    expect(RENDER_OPTIONS.scale).toBe(0.5);

    localStorage.setItem('pdf-scale', '0.2');
    renderPDF('hw1', 'student1', 'grader1', 'doc.pdf', '/path/doc.pdf', 0);
    expect(RENDER_OPTIONS.scale).toBe(1);
    expect(ajax).toHaveBeenCalledTimes(1);
});
