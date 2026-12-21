/* ==========================================================================
   Global CSRF Protection Fetch & XHR Interceptor
   Automatically attaches CodeIgniter's X-CSRF-TOKEN header on same-origin
   mutating requests (POST, PUT, PATCH, DELETE) from the csrf_cookie_name
   cookie or <meta name="csrf-token">.
   ========================================================================== */
(function initGvCsrfProtection() {
    if (window.__gvCsrfFetchPatched) {
        return;
    }
    window.__gvCsrfFetchPatched = true;

    const CSRF_COOKIE_NAME = 'csrf_cookie_name';
    const CSRF_HEADER_NAME = 'X-CSRF-TOKEN';
    const MUTATING_METHODS = new Set(['POST', 'PUT', 'PATCH', 'DELETE']);

    function readCookie(name) {
        if (!document.cookie) return '';
        const prefix = name + '=';
        const parts = document.cookie.split(';');
        for (let i = 0; i < parts.length; i++) {
            const part = parts[i].trim();
            if (part.startsWith(prefix)) {
                try {
                    return decodeURIComponent(part.slice(prefix.length));
                } catch (_) {
                    return part.slice(prefix.length);
                }
            }
        }
        return '';
    }

    function getCsrfToken() {
        const fromCookie = readCookie(CSRF_COOKIE_NAME);
        if (fromCookie) return fromCookie;
        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? (meta.getAttribute('content') || '').trim() : '';
    }

    function isSameOriginUrl(input) {
        try {
            const rawUrl = typeof input === 'string'
                ? input
                : (input && typeof input.url === 'string' ? input.url : '');
            if (!rawUrl) return true;
            const resolved = new URL(rawUrl, window.location.href);
            return resolved.origin === window.location.origin;
        } catch (_) {
            return true;
        }
    }

    window.getCsrfToken = getCsrfToken;

    if (typeof window.fetch === 'function') {
        const nativeFetch = window.fetch.bind(window);
        window.fetch = function csrfAwareFetch(input, init) {
            const method = String(
                (init && init.method) ||
                (input && typeof input === 'object' && input.method) ||
                'GET'
            ).toUpperCase();

            if (MUTATING_METHODS.has(method) && isSameOriginUrl(input)) {
                const token = getCsrfToken();
                if (token) {
                    const nextInit = init ? Object.assign({}, init) : {};
                    const headers = new Headers(
                        nextInit.headers ||
                        (input && typeof input === 'object' && input.headers ? input.headers : undefined)
                    );
                    if (!headers.has(CSRF_HEADER_NAME)) {
                        headers.set(CSRF_HEADER_NAME, token);
                    }
                    if (!headers.has('X-Requested-With')) {
                        headers.set('X-Requested-With', 'XMLHttpRequest');
                    }
                    nextInit.headers = headers;
                    if (!nextInit.credentials) {
                        nextInit.credentials = 'same-origin';
                    }
                    return nativeFetch(input, nextInit);
                }
            }

            return nativeFetch(input, init);
        };
    }

    if (typeof XMLHttpRequest !== 'undefined' && XMLHttpRequest.prototype) {
        const origOpen = XMLHttpRequest.prototype.open;
        const origSend = XMLHttpRequest.prototype.send;
        XMLHttpRequest.prototype.open = function (method, url) {
            this.__gvMethod = String(method || 'GET').toUpperCase();
            this.__gvUrl = url;
            return origOpen.apply(this, arguments);
        };
        XMLHttpRequest.prototype.send = function () {
            if (MUTATING_METHODS.has(this.__gvMethod) && isSameOriginUrl(this.__gvUrl)) {
                const token = getCsrfToken();
                if (token) {
                    try {
                        this.setRequestHeader(CSRF_HEADER_NAME, token);
                        this.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                    } catch (_) {
                        // Ignore if headers already finalized
                    }
                }
            }
            return origSend.apply(this, arguments);
        };
    }
})();
