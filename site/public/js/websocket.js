/**
 * Wrapper around the builtin WebSocket class. This provides us
 * with two major benefits:
 *  1. The websocket will attempt to reconnect if the connection closes
 *  2. It will automatically perform JSON.parse/JSON.stringify on
 *      incoming/outgoing messages.
 *
 * Example usage would be:
 *
 * const client = WebSocketClient();
 * client.onmessage = (msg) => {
 *   // do something with msg
 * }
 * client.onopen = () => {
 *   client.send({
 *     type: 'getMessages'
 *   });
 * }
 * client.open();
 *
 * Due to the reconnecting strategy, the onopen method will
 * get called on the first connect and then subsequent reconnects.
 */

/* exported WebSocketClient */
class WebSocketClient {
    constructor() {
        this.number = 0;
        // 10 seconds + a random number of seconds between 0 and 10
        this.autoReconnectInterval = (10 + (Math.random() * 11)) * 1000;
        this.maxReconnectInterval = 60000;
        this.connectTimeoutMs = 10000;
        this.refreshTimeoutMs = 10000;
        this.maxAuthRetries = 3;
        this.authStabilityDelayMs = 3000;
        this.onopen = null;
        this.onmessage = null;
        // We do string replacement here so that http -> ws, https -> wss.
        const my_url = new URL(document.body.dataset.baseUrl.replace('http', 'ws'));
        my_url.port = window.websocketPort;
        my_url.pathname = 'ws';
        this.url = my_url.href;
        this.serverError = null;
        this.page = null;
        this.args = {};
        this.client = null;
        this.reconnectTimer = null;
        this.connectTimer = null;
        this.stabilityTimer = null;
        this.refreshTimer = null;
        this.refreshController = null;
        this.reconnectAttempts = 0;
        this.authRetryCount = 0;
        this.shouldReconnect = false;

        this.handleOnline = () => {
            this.wakeReconnect();
        };
        this.handleVisibilityChange = () => {
            if (document.visibilityState === 'visible') {
                this.wakeReconnect();
            }
        };
        window.addEventListener('online', this.handleOnline);
        document.addEventListener('visibilitychange', this.handleVisibilityChange);
    }

    open(page, args = {}) {
        if (!page) {
            return;
        }
        this.page = page;
        this.args = { ...args };
        this.serverError = null;
        this.shouldReconnect = true;

        this.clearTimersAndAbort();
        this.closeExistingClient();

        console.log(`WebSocket: connecting to ${this.url}`);
        const [term, course] = document.body.dataset.courseUrl.split('/').slice(4);
        const urlWithParams = new URL(this.url);
        urlWithParams.searchParams.append('page', page);
        urlWithParams.searchParams.append('course', course);
        urlWithParams.searchParams.append('term', term);

        for (const key in this.args) {
            urlWithParams.searchParams.append(key, this.args[key]);
        }

        const client = new WebSocket(urlWithParams.href);
        this.client = client;

        this.connectTimer = setTimeout(() => {
            this.connectTimer = null;
            if (this.client !== client || client.readyState !== WebSocket.CONNECTING) {
                return;
            }
            console.warn('WebSocket: Connection timed out');
            this.closeExistingClient();
            $('#socket-server-system-message').show();
            this.setReconnectButtonState(false);
            this.reconnectAttempts++;
            this.reconnect(this.page, this.args);
        }, this.connectTimeoutMs);

        client.onopen = () => {
            if (this.client !== client) {
                return;
            }
            if (this.connectTimer) {
                clearTimeout(this.connectTimer);
                this.connectTimer = null;
            }
            console.log('WebSocket: connected');
            $('#socket-server-system-message').hide();
            this.setReconnectButtonState(false);

            // Reset backoff and auth retries only after surviving past the server's
            // immediate post-handshake checkAuth() response.
            this.stabilityTimer = setTimeout(() => {
                this.stabilityTimer = null;
                if (this.client === client && client.readyState === WebSocket.OPEN && !this.serverError) {
                    this.reconnectAttempts = 0;
                    this.authRetryCount = 0;
                }
            }, this.authStabilityDelayMs);

            if (this.onopen) {
                this.onopen();
            }
        };

        client.onmessage = (event) => {
            if (this.client !== client) {
                return;
            }
            const data = JSON.parse(event.data);
            if (Object.keys(data).includes('error')) {
                this.serverError = data['error'];
                if (this.stabilityTimer) {
                    clearTimeout(this.stabilityTimer);
                    this.stabilityTimer = null;
                }
                return;
            }
            this.reconnectAttempts = 0;
            this.authRetryCount = 0;
            this.number++;
            if (this.onmessage) {
                try {
                    this.onmessage(data);
                }
                catch (exc) {
                    console.error(`error on message: ${exc}`);
                }
            }
        };

        client.onclose = (event) => {
            if (this.client !== client) {
                return;
            }
            if (this.connectTimer) {
                clearTimeout(this.connectTimer);
                this.connectTimer = null;
            }
            if (this.stabilityTimer) {
                clearTimeout(this.stabilityTimer);
                this.stabilityTimer = null;
            }
            this.client = null;
            this.setReconnectButtonState(false);

            const sys_message = $('#socket-server-system-message');
            switch (event.code) {
                case 1000:
                    console.log('WebSocket: Closed');
                    if (this.serverError) {
                        console.error(`WebSocket Server Error: ${this.serverError}`);
                        if (
                            this.serverError === 'Authentication failed'
                            && this.authRetryCount < this.maxAuthRetries
                        ) {
                            this.authRetryCount++;
                            this.reconnect(this.page, this.args, { refreshToken: true });
                            return;
                        }
                        this.shouldReconnect = false;
                        sys_message.show();
                        this.setReconnectButtonState(false);
                    }
                    else {
                        this.shouldReconnect = false;
                    }
                    break;
                default:
                    this.reconnectAttempts++;
                    this.reconnect(this.page, this.args);
                    break;
            }
            // this.onclose(event);
        };

        client.onerror = (error) => {
            if (this.client !== client) {
                return;
            }
            const sys_message = $('#socket-server-system-message');
            switch (error.code) {
                case 'ECONNREFUSED':
                    this.reconnectAttempts++;
                    this.reconnect(this.page, this.args);
                    sys_message.show();
                    break;
                default:
                    // console.log(`WebSocket: Error - ${error.code}`);
                    // this.onerror(error);
                    break;
            }
            sys_message.show();
            this.setReconnectButtonState(false);
        };
    }

    send(data) {
        if (this.client && this.client.readyState === WebSocket.OPEN) {
            this.client.send(JSON.stringify(data));
        }
    }

    removeClientListeners(stopReconnect = true) {
        if (stopReconnect) {
            this.shouldReconnect = false;
            this.clearTimersAndAbort();
        }
        if (!this.client) {
            return;
        }
        this.client.onopen = null;
        this.client.onmessage = null;
        this.client.onclose = null;
        this.client.onerror = null;
    }

    clearTimersAndAbort() {
        if (this.reconnectTimer) {
            clearTimeout(this.reconnectTimer);
            this.reconnectTimer = null;
        }
        if (this.connectTimer) {
            clearTimeout(this.connectTimer);
            this.connectTimer = null;
        }
        if (this.stabilityTimer) {
            clearTimeout(this.stabilityTimer);
            this.stabilityTimer = null;
        }
        if (this.refreshTimer) {
            clearTimeout(this.refreshTimer);
            this.refreshTimer = null;
        }
        if (this.refreshController) {
            this.refreshController.abort();
            this.refreshController = null;
        }
    }

    closeExistingClient() {
        if (!this.client) {
            return;
        }
        this.removeClientListeners(false);
        if (this.client.readyState !== WebSocket.CLOSED && this.client.readyState !== WebSocket.CLOSING) {
            this.client.close();
        }
        this.client = null;
    }

    setReconnectButtonState(reconnecting) {
        const button = $('#socket-reconnect-btn');
        if (button.length === 0) {
            return;
        }
        button.prop('disabled', reconnecting);
        button.text(reconnecting ? 'Reconnecting...' : 'Reconnect');
    }

    getReconnectDelay({ immediate = false, refreshToken = false } = {}) {
        if (immediate) {
            return 0;
        }
        if (refreshToken) {
            // Brief jitter avoids multi-tab cookie overwrites on simultaneous wakeups.
            if (this.authRetryCount <= 1) {
                return Math.round(150 + (Math.random() * 350));
            }
            return Math.round((1000 * this.authRetryCount) + (Math.random() * 1000));
        }
        const attempt = Math.max(0, this.reconnectAttempts - 1);
        const backoff = Math.min(this.autoReconnectInterval * (2 ** attempt), this.maxReconnectInterval);
        return Math.round(backoff);
    }

    async refreshWebSocketToken() {
        const controller = new AbortController();
        this.refreshController = controller;
        let timedOut = false;
        this.refreshTimer = setTimeout(() => {
            this.refreshTimer = null;
            if (this.refreshController === controller) {
                timedOut = true;
                controller.abort();
            }
        }, this.refreshTimeoutMs);

        try {
            // Re-request current page headers so PHP re-issues a fresh WebSocket token cookie.
            const response = await fetch(window.location.href, {
                method: 'HEAD',
                cache: 'no-cache',
                credentials: 'same-origin',
                signal: controller.signal,
            });
            if (this.refreshTimer) {
                clearTimeout(this.refreshTimer);
                this.refreshTimer = null;
            }
            if (this.refreshController !== controller) {
                return false;
            }
            this.refreshController = null;
            if (!response.ok || response.redirected) {
                const retryable = !response.redirected
                    && (response.status === 408 || response.status === 429 || response.status >= 500);
                const reason = response.redirected
                    ? 'WebSocket token refresh redirected; session may have expired.'
                    : `Failed to refresh WebSocket token: HTTP ${response.status}`;
                console.error(reason);
                $('#socket-server-system-message').show();
                this.setReconnectButtonState(false);
                if (retryable) {
                    this.reconnectAttempts++;
                    this.reconnect(this.page, this.args);
                }
                else {
                    this.shouldReconnect = false;
                }
                return false;
            }
            return true;
        }
        catch (exc) {
            if (this.refreshTimer) {
                clearTimeout(this.refreshTimer);
                this.refreshTimer = null;
            }
            if (this.refreshController === controller) {
                this.refreshController = null;
            }
            else if (!timedOut) {
                return false;
            }
            if (exc && exc.name === 'AbortError' && !timedOut) {
                return false;
            }
            const reason = timedOut
                ? `Failed to refresh WebSocket token: timed out after ${this.refreshTimeoutMs}ms`
                : `Failed to refresh WebSocket token: ${exc}`;
            console.error(reason);
            $('#socket-server-system-message').show();
            this.setReconnectButtonState(false);
            this.reconnectAttempts++;
            this.reconnect(this.page, this.args);
            return false;
        }
    }

    manualReconnect() {
        if (!this.page) {
            return;
        }
        this.reconnectAttempts = 0;
        this.authRetryCount = 0;
        this.setReconnectButtonState(true);
        this.reconnect(this.page, this.args, { immediate: true, refreshToken: true });
    }

    wakeReconnect() {
        if (!this.page || !this.shouldReconnect) {
            return;
        }
        if (this.client && (this.client.readyState === WebSocket.OPEN || this.client.readyState === WebSocket.CONNECTING)) {
            return;
        }
        if (this.refreshController) {
            return;
        }
        this.reconnectAttempts = 0;
        this.authRetryCount = 0;
        this.reconnect(this.page, this.args, { immediate: true, refreshToken: false });
    }

    reconnect(page = this.page, args = this.args, options = {}) {
        let targetPage = page;
        let targetArgs = args;
        let opts = options;
        if (typeof targetPage === 'boolean') {
            opts = { immediate: targetPage, refreshToken: true };
            targetPage = this.page;
            targetArgs = this.args;
        }
        else if (typeof opts === 'boolean') {
            opts = { immediate: opts, refreshToken: true };
        }
        if (!targetPage) {
            return;
        }

        const { immediate = false, refreshToken = false } = opts;
        this.page = targetPage;
        this.args = { ...targetArgs };
        this.shouldReconnect = true;

        this.clearTimersAndAbort();
        this.closeExistingClient();

        const delay = this.getReconnectDelay({ immediate, refreshToken });
        if (delay > 0) {
            console.log(`WebSocketClient: Retry in ${delay}ms`);
        }

        this.reconnectTimer = setTimeout(async () => {
            this.reconnectTimer = null;
            console.log('WebSocketClient: Reconnecting...');
            if (refreshToken) {
                const refreshed = await this.refreshWebSocketToken();
                if (!refreshed) {
                    return;
                }
            }
            this.open(targetPage, targetArgs);
        }, delay);
    }

    destroy() {
        this.shouldReconnect = false;
        this.clearTimersAndAbort();
        this.closeExistingClient();
        window.removeEventListener('online', this.handleOnline);
        document.removeEventListener('visibilitychange', this.handleVisibilityChange);
    }
}
