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
    vm.runInNewContext(`${code}\nthis.__exported = { renderMarkdown };`, context);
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

describe('renderMarkdown', () => {
    let ctx;

    beforeEach(() => {
        document.body.innerHTML = '<div id="overall-comment">**Initial text**</div>';
        ctx = loadServerJsGlobals();
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    test('renders valid markdown fragment into container', () => {
        const ajaxSpy = jest.spyOn($, 'ajax').mockImplementation((opts) => {
            opts.success('<div id="vue-1">Rendered</div>', 'success', {});
        });

        const container = $('#overall-comment');
        ctx.__exported.renderMarkdown(container, 'http://localhost/markdown', '**Initial text**');

        expect(ajaxSpy).toHaveBeenCalledTimes(1);
        expect(container.html()).toBe('<div id="vue-1">Rendered</div>');
        expect(ctx.displayErrorMessage).not.toHaveBeenCalled();
    });

    test('detects login redirect via underlying XHR responseURL even when jqXHR lacks responseURL', () => {
        const fakeXhr = {
            responseURL: 'http://localhost/authentication/login?old=http%3A%2F%2Flocalhost%2Fmarkdown',
        };
        jest.spyOn($.ajaxSettings, 'xhr').mockReturnValue(fakeXhr);
        jest.spyOn($, 'ajax').mockImplementation((opts) => {
            expect(typeof opts.xhr).toBe('function');
            expect(opts.xhr()).toBe(fakeXhr);
            // Simulate browser jQuery: jqXHR has no responseURL property
            opts.success('<div>Unexpected body</div>', 'success', {});
        });

        const container = $('#overall-comment');
        ctx.__exported.renderMarkdown(container, 'http://localhost/markdown', '**Initial text**');

        expect(container.text()).toBe('**Initial text**');
        expect(ctx.displayErrorMessage).toHaveBeenCalledWith(
            'Your login session has expired. Please log in again to render markdown.',
        );
    });

    test('preserves container and shows error on login HTML, unexpected HTML, or JSON fail payload', () => {
        jest.spyOn($, 'ajax')
            .mockImplementationOnce((opts) => {
                opts.success('<!DOCTYPE html><html><body><form id="login"></form></body></html>', 'success', {});
            })
            .mockImplementationOnce((opts) => {
                opts.success('<html><body>Unexpected error page</body></html>', 'success', {});
            })
            .mockImplementationOnce((opts) => {
                opts.success('{"status":"fail","message":"Invalid CSRF token."}', 'success', {});
            })
            .mockImplementationOnce((opts) => {
                opts.success({ status: 'fail' }, 'success', {});
            })
            .mockImplementationOnce((opts) => {
                opts.success({ status: 'unexpected' }, 'success', {});
            })
            .mockImplementationOnce((opts) => {
                opts.success('{not valid json}', 'success', {});
            })
            .mockImplementationOnce((opts) => {
                opts.success('<div>ok</div>', 'success', { responseURL: 'http://localhost/authentication/login' });
            });

        const container = $('#overall-comment');
        ctx.__exported.renderMarkdown(container, 'http://localhost/markdown', '**Initial text**');
        expect(container.text()).toBe('**Initial text**');
        expect(ctx.displayErrorMessage).toHaveBeenLastCalledWith(
            'Your login session has expired. Please log in again to render markdown.',
        );

        ctx.__exported.renderMarkdown(container, 'http://localhost/markdown', '**Initial text**');
        expect(container.text()).toBe('**Initial text**');
        expect(ctx.displayErrorMessage).toHaveBeenLastCalledWith(
            'Something went wrong while trying to preview markdown. Please try again.',
        );

        ctx.__exported.renderMarkdown(container, 'http://localhost/markdown', '**Initial text**');
        expect(container.text()).toBe('**Initial text**');
        expect(ctx.displayErrorMessage).toHaveBeenLastCalledWith('Invalid CSRF token.');

        ctx.__exported.renderMarkdown(container, 'http://localhost/markdown', '**Initial text**');
        expect(container.text()).toBe('**Initial text**');
        expect(ctx.displayErrorMessage).toHaveBeenLastCalledWith(
            'Something went wrong while trying to preview markdown. Please try again.',
        );

        ctx.__exported.renderMarkdown(container, 'http://localhost/markdown', '**Initial text**');
        expect(container.text()).toBe('**Initial text**');
        expect(ctx.displayErrorMessage).toHaveBeenLastCalledWith(
            'Something went wrong while trying to preview markdown. Please try again.',
        );

        ctx.__exported.renderMarkdown(container, 'http://localhost/markdown', '**Initial text**');
        expect(container.html()).toBe('{not valid json}');

        container.text('**Initial text**');
        ctx.__exported.renderMarkdown(container, 'http://localhost/markdown', '**Initial text**');
        expect(container.text()).toBe('**Initial text**');
        expect(ctx.displayErrorMessage).toHaveBeenLastCalledWith(
            'Your login session has expired. Please log in again to render markdown.',
        );
    });

    test('preserves container and handles HTTP 401/403 and generic AJAX errors', () => {
        jest.spyOn($, 'ajax')
            .mockImplementationOnce((opts) => {
                opts.error({ status: 401 });
            })
            .mockImplementationOnce((opts) => {
                opts.error({ status: 403 });
            })
            .mockImplementationOnce((opts) => {
                opts.error({ status: 500 });
            });

        const container = $('#overall-comment');
        ctx.__exported.renderMarkdown(container, 'http://localhost/markdown', '**Initial text**');
        expect(ctx.displayErrorMessage).toHaveBeenLastCalledWith(
            'Your login session has expired. Please log in again to render markdown.',
        );

        ctx.__exported.renderMarkdown(container, 'http://localhost/markdown', '**Initial text**');
        expect(ctx.displayErrorMessage).toHaveBeenLastCalledWith(
            'Your login session has expired. Please log in again to render markdown.',
        );

        ctx.__exported.renderMarkdown(container, 'http://localhost/markdown', '**Initial text**');
        expect(ctx.displayErrorMessage).toHaveBeenLastCalledWith(
            'Something went wrong while trying to preview markdown. Please try again.',
        );
        expect(container.text()).toBe('**Initial text**');
    });
});
