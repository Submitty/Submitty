import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';

function loadForumHelpers() {
    const forumPath = path.resolve(process.cwd(), 'public/js/forum.js');
    const code = fs.readFileSync(forumPath, 'utf8');
    const mockOpen = jest.fn();
    const mockAjax = jest.fn();
    const jqueryChain = {
        val: () => '42',
        click: jest.fn(),
        off: jest.fn().mockReturnThis(),
        on: jest.fn().mockReturnThis(),
        submit: jest.fn(),
    };
    const jqueryStub = jest.fn(() => jqueryChain);
    jqueryStub.ajax = mockAjax;

    const context = {
        window: globalThis,
        document: globalThis.document,
        $: jqueryStub,
        WebSocketClient: class {
            constructor() {
                this.open = mockOpen;
            }
        },
        thread_post_handler: jest.fn(),
        loadThreadHandler: jest.fn(),
        buildCourseUrl: jest.fn(() => '/forum/posts/single'),
        console: globalThis.console,
        Number: globalThis.Number,
        String: globalThis.String,
    };
    context.window.socketClient = null;
    vm.runInNewContext(
        `${code}\nwindow.__forumExports = { initSocketClient, incrementThreadPostCounter };`,
        context,
    );
    return {
        ...context.window.__forumExports,
        getSocketClient: () => context.window.socketClient,
        mockAjax,
    };
}

describe('forum WebSocket new_post counter', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <data id="current-thread" value="42"></data>
            <span id="Thread_postCounter_42" class="thread-post-counter">3</span>
            <span id="Thread_postCounter_77" class="thread-post-counter">5</span>
        `;
    });

    test('increments Thread_postCounter when new_post WebSocket event arrives for open or other thread', () => {
        const { initSocketClient, getSocketClient } = loadForumHelpers();
        initSocketClient();
        const client = getSocketClient();

        client.onmessage({
            type: 'new_post',
            thread_id: 42,
            post_id: 101,
            reply_level: 1,
            post_box_id: 4,
        });
        expect(document.getElementById('Thread_postCounter_42').textContent).toBe('4');

        client.onmessage({
            type: 'new_post',
            thread_id: 77,
            post_id: 102,
            reply_level: 1,
            post_box_id: 6,
        });
        expect(document.getElementById('Thread_postCounter_77').textContent).toBe('6');
    });

    test('does nothing when Thread_postCounter element is missing or non-numeric', () => {
        document.body.innerHTML = '<span id="Thread_postCounter_99">--</span>';
        const { incrementThreadPostCounter } = loadForumHelpers();

        expect(() => incrementThreadPostCounter(12345)).not.toThrow();
        expect(() => incrementThreadPostCounter(99)).not.toThrow();
        expect(document.getElementById('Thread_postCounter_99').textContent).toBe('--');
    });
});
