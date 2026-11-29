/**
 * FeatherPanel Plugin Client SDK
 *
 * Include this script in plugin iframes (pages and widgets):
 *   <script src="/components/_sdk/featherpanel-plugin.js"></script>
 *
 * It syncs the panel theme, reports iframe height to the host, exposes
 * toast / navigate / modal / confirm helpers, and reads the context the
 * host appends to the iframe URL (serverUuid, userUuid, theme, …).
 *
 * Existing plugins that do not load this file keep working unchanged.
 */
(function (global) {
    'use strict';

    if (global.FeatherPanelPlugin) {
        return;
    }

    var VERSION = 1;
    var origin = (function () {
        try {
            return global.location.origin;
        } catch (e) {
            return '*';
        }
    })();

    var params = new URLSearchParams(global.location.search);
    var themeListeners = [];
    var currentTheme = params.get('__theme') || params.get('theme') || 'dark';
    var lastHeight = -1;
    var pendingConfirms = new Map();

    function readContext()
    {
        return {
            serverUuid: params.get('serverUuid') || null,
            vdsId: params.get('vdsId') || null,
            webspaceUuid: params.get('webspaceUuid') || null,
            userUuid: params.get('userUuid') || null,
            userId: params.get('userId') || null,
            username: params.get('username') || null,
            theme: currentTheme,
            route: params.get('route') || null,
            widgetId: params.get('_fp_wid') || null,
            area: params.get('area') || null,
        };
    }

    function applyTheme(theme, tokens)
    {
        if (!theme || (theme !== 'light' && theme !== 'dark')) {
            return;
        }
        currentTheme = theme;
        var root = document.documentElement;
        root.classList.toggle('dark', theme !== 'light');
        root.classList.toggle('light', theme === 'light');
        root.setAttribute('data-fp-theme', theme);
        root.setAttribute('data-theme', theme);
        try {
            root.style.colorScheme = theme;
        } catch (e) {
        }
        if (tokens && typeof tokens === 'object') {
            Object.keys(tokens).forEach(function (key) {
                if (typeof tokens[key] === 'string') {
                    root.style.setProperty(key, tokens[key]);
                }
            });
        }
        themeListeners.slice().forEach(function (fn) {
            try {
                fn(theme, tokens || null);
            } catch (e) {
            }
        });
    }

    function postToParent(payload)
    {
        if (global.parent && global.parent !== global) {
            try {
                global.parent.postMessage(payload, origin === '*' ? '*' : origin);
            } catch (e) {
                try {
                    global.parent.postMessage(payload, '*');
                } catch (err) {
                }
            }
        }
    }

    function reportHeight()
    {
        var body = document.body;
        var height = 0;
        if (body) {
            var children = body.children;
            for (var i = 0; i < children.length; i++) {
                var rect = children[i].getBoundingClientRect();
                var styles = global.getComputedStyle(children[i]);
                var bottom = rect.bottom + (parseFloat(styles.marginBottom) || 0);
                if (bottom > height) {
                    height = bottom;
                }
            }
        }
        height = Math.ceil(height);
        if (!isFinite(height) || height <= 0) {
            return;
        }
        if (height === lastHeight) {
            return;
        }
        lastHeight = height;
        postToParent({
            type: 'featherpanel-resize',
            height: height,
            widgetId: params.get('_fp_wid') || null,
        });
    }

    function toast(level, message)
    {
        if (typeof message !== 'string' || message === '') {
            return;
        }
        postToParent({
            type: 'featherpanel-toast',
            level: level || 'success',
            message: message,
        });
    }

    function navigate(path)
    {
        if (typeof path !== 'string' || path === '') {
            return;
        }
        postToParent({ type: 'featherpanel-navigate', path: path });
    }

    function modal(options)
    {
        postToParent({
            type: 'featherpanel-bus',
            op: 'runAction',
            actionId: 'fp:ui:modal',
            requestId: 'modal-' + Date.now(),
            ctx: options && typeof options === 'object' ? options : {},
        });
    }

    function confirm(message, options)
    {
        return new Promise(function (resolve) {
            var requestId = 'confirm-' + Date.now() + '-' + Math.random().toString(36).slice(2);
            pendingConfirms.set(requestId, resolve);
            postToParent({
                type: 'featherpanel-confirm',
                requestId: requestId,
                message: message || '',
                options: options && typeof options === 'object' ? options : {},
            });
            setTimeout(function () {
                if (pendingConfirms.has(requestId)) {
                    pendingConfirms.delete(requestId);
                    resolve(false);
                }
            }, 60000);
        });
    }

    function onMessage(event)
    {
        if (origin !== '*' && event.origin !== origin) {
            return;
        }
        var data = event.data;
        if (!data || typeof data !== 'object') {
            return;
        }
        if (data.type === 'featherpanel-theme') {
            applyTheme(data.theme, data.tokens);
            return;
        }
        if (data.type === 'featherpanel-confirm-result' && data.requestId && pendingConfirms.has(data.requestId)) {
            var resolveConfirm = pendingConfirms.get(data.requestId);
            pendingConfirms.delete(data.requestId);
            if (typeof resolveConfirm === 'function') {
                resolveConfirm(Boolean(data.ok));
            }
        }
    }

    function startAutoResize()
    {
        if (global.__fpNoAutoResize) {
            return;
        }
        reportHeight();
        if (typeof ResizeObserver === 'function') {
            try {
                var ro = new ResizeObserver(function () {
                    reportHeight();
                });
                if (document.documentElement) {
                    ro.observe(document.documentElement);
                }
                if (document.body) {
                    ro.observe(document.body);
                }
            } catch (e) {
            }
        }
        global.addEventListener('load', reportHeight);
        global.addEventListener('resize', reportHeight);
        if (typeof MutationObserver === 'function' && document.body) {
            try {
                new MutationObserver(function () {
                    reportHeight();
                }).observe(document.body, { childList: true, subtree: true, attributes: true });
            } catch (e) {
            }
        }
    }

    function announceReady()
    {
        postToParent({
            type: 'featherpanel-ready',
            widgetId: params.get('_fp_wid') || null,
            version: VERSION,
        });
    }

    applyTheme(currentTheme);
    global.addEventListener('message', onMessage);

    var api = {
        version: VERSION,
        __fpSdk: true,
        context: readContext,
        getTheme: function () {
            return currentTheme;
        },
        onThemeChange: function (fn) {
            if (typeof fn === 'function') {
                themeListeners.push(fn);
                return function () {
                    themeListeners = themeListeners.filter(function (item) {
                        return item !== fn;
                    });
                };
            }
            return function () {};
        },
        toast: {
            success: function (message) {
                toast('success', message);
            },
            error: function (message) {
                toast('error', message);
            },
            info: function (message) {
                toast('info', message);
            },
            message: function (message) {
                toast('message', message);
            },
        },
        navigate: navigate,
        modal: modal,
        confirm: confirm,
        resize: reportHeight,
        ready: announceReady,
    };

    global.FeatherPanelPlugin = api;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            announceReady();
            startAutoResize();
        });
    } else {
        announceReady();
        startAutoResize();
    }
})(typeof window !== 'undefined' ? window : this);
