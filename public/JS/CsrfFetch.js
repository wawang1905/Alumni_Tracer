/* ==========================================================================
   Global CSRF Protection Fetch & XHR Interceptor
   Automatically attaches CodeIgniter's X-CSRF-TOKEN header on same-origin
   mutating requests (POST, PUT, PATCH, DELETE) from:
     1. In-memory token synced from X-CSRF-TOKEN response headers
     2. <meta name="csrf-token"> injected into HTML pages
     3. csrf_cookie_name cookie (if non-HttpOnly)
   If no token is loaded yet (e.g. stale pre-deploy tab), automatically
   fetches a fresh token via same-origin GET before sending the request.
   ========================================================================== */
(function initGvCsrfProtection() {
    if (window.__gvCsrfFetchPatched) {
        return;
    }
    window.__gvCsrfFetchPatched = true;

    const CSRF_COOKIE_NAME = 'csrf_cookie_name';
    const CSRF_HEADER_NAME = 'X-CSRF-TOKEN';
    const MUTATING_METHODS = new Set(['POST', 'PUT', 'PATCH', 'DELETE']);
    let cachedCsrfToken = '';
    let tokenBootstrapPromise = null;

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

    function syncCsrfToken(token) {
        const clean = typeof token === 'string' ? token.trim() : '';
        if (!clean) return;
        cachedCsrfToken = clean;
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) {
            meta.setAttribute('content', clean);
        }
    }

    function getCsrfToken() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        const fromMeta = meta ? (meta.getAttribute('content') || '').trim() : '';
        if (fromMeta) {
            cachedCsrfToken = fromMeta;
            return fromMeta;
        }
        if (cachedCsrfToken) return cachedCsrfToken;
        const fromCookie = readCookie(CSRF_COOKIE_NAME);
        if (fromCookie) {
            cachedCsrfToken = fromCookie;
            return fromCookie;
        }
        return '';
    }

    function isSameOriginUrl(input) {
        try {
            let rawUrl = '';
            if (typeof input === 'string') {
                rawUrl = input;
            } else if (typeof URL !== 'undefined' && input instanceof URL) {
                rawUrl = input.href;
            } else if (input && typeof input.url === 'string') {
                rawUrl = input.url;
            }
            if (!rawUrl) return false;
            const resolved = new URL(rawUrl, window.location.href);
            return resolved.origin === window.location.origin;
        } catch (_) {
            return false;
        }
    }

    window.getCsrfToken = getCsrfToken;

    if (typeof window.fetch === 'function') {
        const nativeFetch = window.fetch.bind(window);

        async function bootstrapCsrfToken() {
            if (getCsrfToken()) return getCsrfToken();
            if (tokenBootstrapPromise) return tokenBootstrapPromise;

            const candidateUrls = [
                new URL('../auth/session', window.location.href).toString(),
                new URL('auth/session', window.location.href).toString(),
                new URL('/auth/session', window.location.origin).toString(),
            ];

            tokenBootstrapPromise = (async () => {
                for (let i = 0; i < candidateUrls.length; i++) {
                    try {
                        const res = await nativeFetch(candidateUrls[i], {
                            method: 'GET',
                            credentials: 'same-origin',
                            cache: 'no-store',
                            headers: { 'X-Requested-With': 'XMLHttpRequest' },
                        });
                        const hdr = res.headers && res.headers.get(CSRF_HEADER_NAME);
                        if (hdr) {
                            syncCsrfToken(hdr);
                            return cachedCsrfToken;
                        }
                    } catch (_) {
                        // Try next candidate
                    }
                }
                return getCsrfToken();
            })().finally(() => {
                tokenBootstrapPromise = null;
            });

            return tokenBootstrapPromise;
        }

        function attachTokenAndSend(input, init, token) {
            const nextInit = init ? Object.assign({}, init) : {};
            const headers = new Headers(
                nextInit.headers ||
                (input && typeof input === 'object' && input.headers ? input.headers : undefined)
            );
            if (token && !headers.has(CSRF_HEADER_NAME)) {
                headers.set(CSRF_HEADER_NAME, token);
            }
            if (!headers.has('X-Requested-With')) {
                headers.set('X-Requested-With', 'XMLHttpRequest');
            }
            nextInit.headers = headers;
            if (!nextInit.credentials && !(typeof Request !== 'undefined' && input instanceof Request)) {
                nextInit.credentials = 'same-origin';
            }
            return nativeFetch(input, nextInit).then((res) => {
                try {
                    const fresh = res && res.headers ? res.headers.get(CSRF_HEADER_NAME) : '';
                    if (fresh) syncCsrfToken(fresh);
                } catch (_) {
                    // Non-blocking
                }
                return res;
            });
        }

        window.fetch = function csrfAwareFetch(input, init) {
            const method = String(
                (init && init.method) ||
                (input && typeof input === 'object' && input.method) ||
                'GET'
            ).toUpperCase();

            if (!isSameOriginUrl(input)) {
                return nativeFetch(input, init);
            }

            if (MUTATING_METHODS.has(method)) {
                const token = getCsrfToken();
                if (token) {
                    return attachTokenAndSend(input, init, token);
                }
                return bootstrapCsrfToken().then((freshToken) => attachTokenAndSend(input, init, freshToken));
            }

            return nativeFetch(input, init).then((res) => {
                try {
                    const fresh = res && res.headers ? res.headers.get(CSRF_HEADER_NAME) : '';
                    if (fresh) syncCsrfToken(fresh);
                } catch (_) {
                    // Non-blocking
                }
                return res;
            });
        };
    }

    if (typeof XMLHttpRequest !== 'undefined' && XMLHttpRequest.prototype) {
        const origOpen = XMLHttpRequest.prototype.open;
        const origSetHeader = XMLHttpRequest.prototype.setRequestHeader;
        const origSend = XMLHttpRequest.prototype.send;
        XMLHttpRequest.prototype.open = function (method, url) {
            this.__gvMethod = String(method || 'GET').toUpperCase();
            this.__gvUrl = url;
            this.__gvHeaders = Object.create(null);
            return origOpen.apply(this, arguments);
        };
        XMLHttpRequest.prototype.setRequestHeader = function (name, value) {
            if (!this.__gvHeaders) {
                this.__gvHeaders = Object.create(null);
            }
            this.__gvHeaders[String(name || '').toLowerCase()] = true;
            return origSetHeader.apply(this, arguments);
        };
        XMLHttpRequest.prototype.send = function () {
            if (isSameOriginUrl(this.__gvUrl)) {
                this.addEventListener('readystatechange', function () {
                    if (this.readyState === 4) {
                        try {
                            const fresh = this.getResponseHeader(CSRF_HEADER_NAME);
                            if (fresh) syncCsrfToken(fresh);
                        } catch (_) {
                            // Non-blocking
                        }
                    }
                });
            }
            if (MUTATING_METHODS.has(this.__gvMethod) && isSameOriginUrl(this.__gvUrl)) {
                const token = getCsrfToken();
                if (token) {
                    try {
                        const headersMap = this.__gvHeaders || {};
                        if (!headersMap[CSRF_HEADER_NAME.toLowerCase()]) {
                            origSetHeader.call(this, CSRF_HEADER_NAME, token);
                        }
                        if (!headersMap['x-requested-with']) {
                            origSetHeader.call(this, 'X-Requested-With', 'XMLHttpRequest');
                        }
                    } catch (_) {
                        // Ignore if headers already finalized
                    }
                }
            }
            return origSend.apply(this, arguments);
        };
    }
})();
