import { describe, test, expect, beforeEach, afterEach, jest } from '@jest/globals';
import fs from 'fs';
import path from 'path';

function loadWebSocketClient() {
    const candidates = [
        path.resolve(process.cwd(), 'public/js/websocket.js'),
        path.resolve(process.cwd(), 'site/public/js/websocket.js'),
    ];
    const target = candidates.find((p) => fs.existsSync(p));
    const source = fs.readFileSync(target, 'utf8');
    // Execute inside Jest's jsdom realm without polluting global scope across tests.
    return (new Function(`${source}\nreturn WebSocketClient;`))();
}

describe('WebSocketClient', () => {
    let WebSocketClient;
    let mockSockets;
    let originalWebSocket;
    let originalFetch;
    let clientInstance;

    class MockWebSocket {
        constructor(url) {
            this.url = url;
            this.readyState = MockWebSocket.CONNECTING;
            this.onopen = null;
            this.onmessage = null;
            this.onclose = null;
            this.onerror = null;
            this.sent = [];
            this.closeCalls = [];
            mockSockets.push(this);
        }

        send(data) {
            this.sent.push(data);
        }

        close(code = 1000) {
            this.closeCalls.push(code);
            this.readyState = MockWebSocket.CLOSED;
        }

        triggerOpen() {
            this.readyState = MockWebSocket.OPEN;
            if (this.onopen) {
                this.onopen();
            }
        }

        triggerMessage(payload) {
            if (this.onmessage) {
                this.onmessage({ data: JSON.stringify(payload) });
            }
        }

        triggerClose(code = 1006) {
            this.readyState = MockWebSocket.CLOSED;
            if (this.onclose) {
                this.onclose({ code });
            }
        }
    }

    MockWebSocket.CONNECTING = 0;
    MockWebSocket.OPEN = 1;
    MockWebSocket.CLOSING = 2;
    MockWebSocket.CLOSED = 3;

    beforeEach(() => {
        jest.useFakeTimers();
        jest.spyOn(console, 'log').mockImplementation(() => {});
        jest.spyOn(console, 'warn').mockImplementation(() => {});
        jest.spyOn(console, 'error').mockImplementation(() => {});

        mockSockets = [];
        originalWebSocket = global.WebSocket;
        originalFetch = global.fetch;
        global.WebSocket = MockWebSocket;
        global.fetch = jest.fn().mockResolvedValue({ ok: true, redirected: false, status: 200 });

        document.body.innerHTML = `
            <div class="system-message warning" id="socket-server-system-message" style="display: none;">
                Warning
                <button type="button" id="socket-reconnect-btn">Reconnect</button>
            </div>
        `;
        document.body.dataset.baseUrl = 'https://submitty.example.com/';
        document.body.dataset.courseUrl = 'https://submitty.example.com/courses/s26/sample';
        window.websocketPort = 8443;

        WebSocketClient = loadWebSocketClient();
        clientInstance = new WebSocketClient();
        clientInstance.autoReconnectInterval = 10000;
    });

    afterEach(() => {
        if (clientInstance) {
            clientInstance.destroy();
            clientInstance = null;
        }
        global.WebSocket = originalWebSocket;
        global.fetch = originalFetch;
        jest.useRealTimers();
        jest.restoreAllMocks();
    });

    test('preserves page and args across non-1000 reconnects without HEAD requests', async () => {
        clientInstance.open('polls', { poll_id: '42', instructor: true });
        expect(mockSockets).toHaveLength(1);
        expect(mockSockets[0].url).toContain('page=polls');
        expect(mockSockets[0].url).toContain('poll_id=42');
        expect(mockSockets[0].url).toContain('instructor=true');

        mockSockets[0].triggerOpen();
        await jest.advanceTimersByTimeAsync(3500);

        mockSockets[0].triggerClose(1006);
        await jest.advanceTimersByTimeAsync(10000);

        expect(global.fetch).not.toHaveBeenCalled();
        expect(mockSockets).toHaveLength(2);
        expect(mockSockets[1].url).toContain('page=polls');
        expect(mockSockets[1].url).toContain('poll_id=42');
        expect(mockSockets[1].url).toContain('instructor=true');
    });

    test('refreshes token via HEAD on Authentication failed up to retry limit', async () => {
        clientInstance.open('discussion_forum');

        // Repeated auth failures must not be reset by post-handshake onopen()
        for (let i = 0; i < 4; i++) {
            const socket = mockSockets[i];
            socket.triggerOpen();
            socket.triggerMessage({ error: 'Authentication failed' });
            socket.triggerClose(1000);
            if (i < 3) {
                await jest.advanceTimersByTimeAsync(5000);
            }
        }

        expect(global.fetch).toHaveBeenCalledTimes(3);
        expect(global.fetch).toHaveBeenCalledWith(
            window.location.href,
            expect.objectContaining({
                method: 'HEAD',
                cache: 'no-cache',
                credentials: 'same-origin',
            }),
        );
        expect(mockSockets).toHaveLength(4);

        // Exhausted retries should stop scheduling and keep banner visible
        await jest.advanceTimersByTimeAsync(20000);
        expect(mockSockets).toHaveLength(4);
        expect($('#socket-server-system-message').css('display')).not.toBe('none');
        expect($('#socket-reconnect-btn').prop('disabled')).toBe(false);
    });

    test('aborts auth retry if HEAD refresh redirects (expired login session)', async () => {
        global.fetch.mockResolvedValue({ ok: true, redirected: true, status: 200 });

        clientInstance.open('office_hours_queue');
        mockSockets[0].triggerOpen();
        mockSockets[0].triggerMessage({ error: 'Authentication failed' });
        mockSockets[0].triggerClose(1000);

        await jest.advanceTimersByTimeAsync(1000);

        expect(global.fetch).toHaveBeenCalledTimes(1);
        expect(mockSockets).toHaveLength(1);
        expect($('#socket-server-system-message').css('display')).not.toBe('none');

        // Wake events should remain paused once redirected to login
        window.dispatchEvent(new Event('online'));
        await jest.advanceTimersByTimeAsync(1000);
        expect(mockSockets).toHaveLength(1);
    });

    test('manualReconnect cancels pending auto-retry and aborts overlapping HEAD fetches', async () => {
        let resolveFirstFetch;
        let firstSignal;
        global.fetch
            .mockImplementationOnce((_, opts) => {
                firstSignal = opts.signal;
                return new Promise((resolve) => {
                    resolveFirstFetch = resolve;
                });
            })
            .mockResolvedValueOnce({ ok: true, redirected: false, status: 200 });

        clientInstance.open('discussion_forum');
        mockSockets[0].triggerOpen();
        mockSockets[0].triggerClose(1006);

        // Trigger first manual reconnect (leaves HEAD in flight)
        clientInstance.manualReconnect();
        expect($('#socket-reconnect-btn').prop('disabled')).toBe(true);
        expect($('#socket-reconnect-btn').text()).toBe('Reconnecting...');
        await jest.advanceTimersByTimeAsync(0);
        expect(global.fetch).toHaveBeenCalledTimes(1);
        expect(firstSignal.aborted).toBe(false);

        // Second manual reconnect aborts first in-flight request cleanly
        clientInstance.manualReconnect();
        expect(firstSignal.aborted).toBe(true);
        await jest.advanceTimersByTimeAsync(0);

        resolveFirstFetch({ ok: true, redirected: false, status: 200 });
        await Promise.resolve();

        // Advance past autoReconnectInterval; no duplicate socket from cancelled timer
        await jest.advanceTimersByTimeAsync(15000);
        expect(mockSockets).toHaveLength(2);
    });

    test('reconnects on timeout and wake events unless silenced by removeClientListeners', async () => {
        clientInstance.open('chatrooms', { chatroom_id: '7' });
        expect(mockSockets).toHaveLength(1);

        // Connect timeout fires while socket stays in CONNECTING
        await jest.advanceTimersByTimeAsync(10000);
        expect(mockSockets[0].closeCalls).toHaveLength(1);

        // Online event skips waiting backoff timer and opens immediately
        window.dispatchEvent(new Event('online'));
        await jest.advanceTimersByTimeAsync(0);
        expect(mockSockets).toHaveLength(2);

        // Explicit listener removal (e.g., Cypress forum mock) prevents wake reconnect
        clientInstance.removeClientListeners();
        mockSockets[1].close(1000);
        window.dispatchEvent(new Event('online'));
        await jest.advanceTimersByTimeAsync(0);
        expect(mockSockets).toHaveLength(2);
    });

    test('doubles backoff delay up to maxReconnectInterval and wakes on visibilitychange', async () => {
        clientInstance.open('polls_index');
        expect(clientInstance.getReconnectDelay({ refreshToken: false })).toBe(10000);

        // Simulated 1006 failures back off exponentially up to 60s
        mockSockets[0].triggerClose(1006);
        expect(clientInstance.reconnectAttempts).toBe(1);
        expect(clientInstance.getReconnectDelay()).toBe(10000);

        await jest.advanceTimersByTimeAsync(10000);
        expect(mockSockets).toHaveLength(2);
        mockSockets[1].triggerClose(1006);
        expect(clientInstance.reconnectAttempts).toBe(2);
        expect(clientInstance.getReconnectDelay()).toBe(20000);

        // Making the tab visible wakes a disconnected client immediately
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            get: () => 'visible',
        });
        document.dispatchEvent(new Event('visibilitychange'));
        await jest.advanceTimersByTimeAsync(0);
        expect(mockSockets).toHaveLength(3);
    });

    test('aborts hung HEAD refresh at deadline, restores button, and schedules recovery', async () => {
        let fetchSignal;
        global.fetch.mockImplementationOnce((_, opts) => {
            fetchSignal = opts.signal;
            return new Promise((resolve, reject) => {
                opts.signal.addEventListener('abort', () => {
                    const err = new Error('The operation was aborted.');
                    err.name = 'AbortError';
                    reject(err);
                });
            });
        });

        clientInstance.open('discussion_forum');
        mockSockets[0].triggerOpen();
        mockSockets[0].triggerClose(1006);

        clientInstance.manualReconnect();
        expect($('#socket-reconnect-btn').prop('disabled')).toBe(true);
        await jest.advanceTimersByTimeAsync(0);
        expect(fetchSignal.aborted).toBe(false);
        expect(clientInstance.refreshController).not.toBeNull();

        // Advance to refreshTimeoutMs deadline
        await jest.advanceTimersByTimeAsync(10000);
        expect(fetchSignal.aborted).toBe(true);
        expect(clientInstance.refreshController).toBeNull();
        expect($('#socket-reconnect-btn').prop('disabled')).toBe(false);
        expect($('#socket-reconnect-btn').text()).toBe('Reconnect');
        expect($('#socket-server-system-message').css('display')).not.toBe('none');
        expect(clientInstance.shouldReconnect).toBe(true);

        // Scheduled backoff retry opens after autoReconnectInterval
        await jest.advanceTimersByTimeAsync(10000);
        expect(mockSockets).toHaveLength(2);
    });

    test('retries temporary HTTP failures without disabling wake recovery', async () => {
        for (const status of [408, 429, 503]) {
            mockSockets = [];
            clientInstance.destroy();
            clientInstance = new WebSocketClient();
            clientInstance.autoReconnectInterval = 10000;
            global.fetch.mockResolvedValueOnce({ ok: false, redirected: false, status });

            clientInstance.open('office_hours_queue');
            mockSockets[0].triggerOpen();
            mockSockets[0].triggerMessage({ error: 'Authentication failed' });
            mockSockets[0].triggerClose(1000);

            await jest.advanceTimersByTimeAsync(1000);
            expect(clientInstance.shouldReconnect).toBe(true);
            expect($('#socket-reconnect-btn').prop('disabled')).toBe(false);
            expect($('#socket-server-system-message').css('display')).not.toBe('none');

            // Wake event should still recover immediately
            window.dispatchEvent(new Event('online'));
            await jest.advanceTimersByTimeAsync(0);
            expect(mockSockets).toHaveLength(2);
        }
    });

    test('stops retrying on non-recoverable HTTP errors like 403', async () => {
        global.fetch.mockResolvedValueOnce({ ok: false, redirected: false, status: 403 });

        clientInstance.open('office_hours_queue');
        mockSockets[0].triggerOpen();
        mockSockets[0].triggerMessage({ error: 'Authentication failed' });
        mockSockets[0].triggerClose(1000);

        await jest.advanceTimersByTimeAsync(1000);
        expect(clientInstance.shouldReconnect).toBe(false);
        expect($('#socket-reconnect-btn').prop('disabled')).toBe(false);
        expect($('#socket-server-system-message').css('display')).not.toBe('none');

        window.dispatchEvent(new Event('online'));
        await jest.advanceTimersByTimeAsync(10000);
        expect(mockSockets).toHaveLength(1);
    });

    test('manualReconnect clears previous refresh deadline timer cleanly', async () => {
        let firstSignal;
        global.fetch
            .mockImplementationOnce((_, opts) => {
                firstSignal = opts.signal;
                return new Promise(() => {});
            })
            .mockResolvedValueOnce({ ok: true, redirected: false, status: 200 });

        clientInstance.open('discussion_forum');
        mockSockets[0].triggerOpen();
        mockSockets[0].triggerClose(1006);

        clientInstance.manualReconnect();
        await jest.advanceTimersByTimeAsync(0);
        expect(firstSignal.aborted).toBe(false);

        clientInstance.manualReconnect();
        expect(firstSignal.aborted).toBe(true);
        await jest.advanceTimersByTimeAsync(0);
        expect(mockSockets).toHaveLength(2);

        // Advancing past the first request's 10s deadline must not trigger a retry
        mockSockets[1].triggerOpen();
        await jest.advanceTimersByTimeAsync(15000);
        expect(mockSockets).toHaveLength(2);
    });
});
