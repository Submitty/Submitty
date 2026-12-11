import fs from 'fs';
import path from 'path';
import vm from 'vm';
import { buildCourseUrl, getCsrfToken } from '../../ts/utils/server';
import { beforeEach, afterEach, describe, expect, jest, test } from '@jest/globals';

function loadServerJsGlobals() {
    const code = fs.readFileSync(path.resolve(process.cwd(), 'public/js/server.js'), 'utf8');
    const context = {
        window,
        document,
        $,
        jQuery: $,
        localStorage,
        Cookies: { get: jest.fn(), set: jest.fn() },
        csrfToken: 'test-csrf',
        buildUrl: (parts) => `http://localhost/${parts.join('/')}`,
        displayErrorMessage: jest.fn(),
        displaySuccessMessage: jest.fn(),
        displayWarningMessage: jest.fn(),
        console,
        JSON,
        Error,
        TypeError,
        RegExp,
    };
    vm.runInNewContext(`${code}\nthis.__exported = { previewMarkdown, renderMarkdown };`, context);
    return context;
}

describe('buildCourseUrl', () => {
    document.body.dataset.courseUrl = 'http://localhost/s20/sample';

    test('build url with no parameter', () => {
        expect(buildCourseUrl()).toEqual('http://localhost/s20/sample');
    });

    test('build url with empty array parameter', () => {
        expect(buildCourseUrl()).toEqual('http://localhost/s20/sample');
    });

    test('build url with one part', () => {
        expect(buildCourseUrl(['test'])).toEqual('http://localhost/s20/sample/test');
    });

    test('build url with multiple parts', () => {
        expect(buildCourseUrl(['forum', 'post', 'get'])).toEqual('http://localhost/s20/sample/forum/post/get');
    });
});

test('getCsrfToken', () => {
    document.body.dataset.csrfToken = 'test-csrf-token';

    expect(getCsrfToken()).toEqual('test-csrf-token');
});

describe('previewMarkdown and renderMarkdown', () => {
    let ctx;

    beforeEach(() => {
        document.body.innerHTML = `
            <div class="markdown-area">
                <div class="markdown-area-header" data-mode="edit">
                    <button class="markdown-mode-tab markdown-write-mode active">Write</button>
                    <button class="markdown-mode-tab markdown-preview-mode">Preview</button>
                </div>
                <div class="markdown-area-toolbar"></div>
                <textarea class="markdown-textarea">**Hello**</textarea>
                <div class="accessibility-message">Help</div>
                <div class="markdown-preview" style="display: none;"></div>
                <div class="markdown-preview-load-spinner" style="display: none;"></div>
            </div>
            <div id="overall-comment">**Initial text**</div>
        `;
        ctx = loadServerJsGlobals();
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    test('renders valid markdown fragment into preview', () => {
        const ajaxSpy = jest.spyOn($, 'ajax').mockImplementation((opts) => {
            opts.success('<div id="vue-1">Rendered</div>', 'success', { responseURL: 'http://localhost/markdown' });
        });

        const btn = document.querySelector('.markdown-preview-mode');
        ctx.__exported.previewMarkdown.call(btn, 'preview');

        expect(ajaxSpy).toHaveBeenCalledTimes(1);
        expect(document.querySelector('.markdown-preview').innerHTML).toBe('<div id="vue-1">Rendered</div>');
        expect(document.querySelector('.markdown-area-header').getAttribute('data-mode')).toBe('preview');
        expect(document.querySelector('.markdown-preview-load-spinner').style.display).toBe('none');
        expect(ctx.displayErrorMessage).not.toHaveBeenCalled();
    });

    test('restores edit mode and shows session expired message when redirected to login page', () => {
        jest.spyOn($, 'ajax').mockImplementation((opts) => {
            opts.success('<!DOCTYPE html><html><body><form id="login"></form></body></html>', 'success', {
                responseURL: 'http://localhost/authentication/login?old=http%3A%2F%2Flocalhost%2Fmarkdown',
            });
        });

        const btn = document.querySelector('.markdown-preview-mode');
        ctx.__exported.previewMarkdown.call(btn, 'preview');

        expect(document.querySelector('.markdown-preview').innerHTML).toBe('');
        expect(document.querySelector('.markdown-preview').style.display).toBe('none');
        expect(document.querySelector('.markdown-textarea').style.display).not.toBe('none');
        expect(document.querySelector('.markdown-area-toolbar').style.display).not.toBe('none');
        expect(document.querySelector('.markdown-preview-load-spinner').style.display).toBe('none');
        expect(document.querySelector('.markdown-area-header').getAttribute('data-mode')).toBe('edit');
        expect(document.querySelector('.markdown-write-mode').classList.contains('active')).toBe(true);
        expect(document.querySelector('.markdown-preview-mode').classList.contains('active')).toBe(false);
        expect(ctx.displayErrorMessage).toHaveBeenCalledWith(
            'Your login session has expired. Please log in again to preview markdown.',
        );
    });

    test('restores edit mode on JSON fail response and on AJAX HTTP 401/403 error', () => {
        jest.spyOn($, 'ajax').mockImplementationOnce((opts) => {
            opts.success('{"status":"fail","message":"Invalid CSRF token."}', 'success', {});
        }).mockImplementationOnce((opts) => {
            opts.error({ status: 403 });
        });

        const btn = document.querySelector('.markdown-preview-mode');
        ctx.__exported.previewMarkdown.call(btn, 'preview');
        expect(ctx.displayErrorMessage).toHaveBeenLastCalledWith('Invalid CSRF token.');
        expect(document.querySelector('.markdown-area-header').getAttribute('data-mode')).toBe('edit');
        expect(document.querySelector('.markdown-preview-load-spinner').style.display).toBe('none');

        ctx.__exported.previewMarkdown.call(btn, 'preview');
        expect(ctx.displayErrorMessage).toHaveBeenLastCalledWith(
            'Your login session has expired. Please log in again to preview markdown.',
        );
        expect(document.querySelector('.markdown-area-header').getAttribute('data-mode')).toBe('edit');
        expect(document.querySelector('.markdown-preview-load-spinner').style.display).toBe('none');
    });

    test('renderMarkdown preserves container and shows error when redirected to login HTML', () => {
        jest.spyOn($, 'ajax').mockImplementation((opts) => {
            opts.success('<html><body><form id="login"></form></body></html>', 'success', {
                responseURL: 'http://localhost/authentication/login',
            });
        });

        const container = $('#overall-comment');
        ctx.__exported.renderMarkdown(container, 'http://localhost/markdown', '**Initial text**');

        expect(container.text()).toBe('**Initial text**');
        expect(ctx.displayErrorMessage).toHaveBeenCalledWith(
            'Your login session has expired. Please log in again to render markdown.',
        );
    });
});
