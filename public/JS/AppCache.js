/* ==========================================================================
   GradVision — Centralized Role-Scoped Caching Utility (window.AppCache)
   Shared across Developer, Head Admin (Staff), Coordinator, and Alumni UIs.
   - Dual layer: in-memory Map + sessionStorage persistence across page loads
   - Scoped strictly by: role + userId + campusId + collegeId
   - Automatic cache purge on account/role switch or logout
   - In-flight request deduplication (prevents duplicate concurrent fetches)
   - Targeted category/prefix invalidation
   - Defensive stripping of sensitive fields (passwords, tokens, secrets)
   ========================================================================== */
(function (global) {
    'use strict';

    if (global.AppCache) {
        return;
    }

    const STORAGE_PREFIX = 'gv_cache_v1:';
    const SCOPE_STORAGE_KEY = 'gv_cache_scope_v1';
    const DEFAULT_TTL_MS = 5 * 60 * 1000; // 5 minutes
    const SENSITIVE_KEY_RE = /(password|passwd|secret|token|csrf|hash|private_key)/i;

    const memoryStore = new Map();
    const inFlight = new Map();

    let activeScope = readStoredScope();

    function safeSessionGet(key) {
        try {
            return global.sessionStorage ? global.sessionStorage.getItem(key) : null;
        } catch {
            return null;
        }
    }

    function safeSessionSet(key, val) {
        try {
            if (global.sessionStorage) {
                global.sessionStorage.setItem(key, val);
            }
        } catch {
            // Storage quota exceeded or unavailable; in-memory cache still works
        }
    }

    function safeSessionRemove(key) {
        try {
            if (global.sessionStorage) {
                global.sessionStorage.removeItem(key);
            }
        } catch {
            // Ignore storage errors
        }
    }

    function readStoredScope() {
        const raw = safeSessionGet(SCOPE_STORAGE_KEY);
        if (!raw) return null;
        try {
            const parsed = JSON.parse(raw);
            return parsed && typeof parsed === 'object' ? parsed : null;
        } catch {
            return null;
        }
    }

    function normalizeScope(scope = {}) {
        const role = String(scope.role || '').trim().toLowerCase().replace(/\s+/g, '_');
        const userId = String(scope.userId ?? scope.id ?? scope.email ?? '').trim().toLowerCase();
        const campusId = String(scope.campusId ?? scope.campus_id ?? '0').trim();
        const collegeId = String(scope.collegeId ?? scope.college_id ?? '0').trim();
        return {
            role: role || 'guest',
            userId: userId || 'anon',
            campusId: campusId || '0',
            collegeId: collegeId || '0',
        };
    }

    function scopeSignature(scope) {
        if (!scope) return null;
        return `r:${scope.role}|u:${scope.userId}|c:${scope.campusId}|col:${scope.collegeId}`;
    }

    function sanitizeValue(value, depth = 0) {
        if (depth > 8 || value === null || value === undefined || typeof value !== 'object') {
            return value;
        }
        if (Array.isArray(value)) {
            return value.map((item) => sanitizeValue(item, depth + 1));
        }
        const clean = {};
        Object.keys(value).forEach((k) => {
            if (SENSITIVE_KEY_RE.test(k)) return;
            clean[k] = sanitizeValue(value[k], depth + 1);
        });
        return clean;
    }

    function buildKey(category, explicitScope = null) {
        const sc = explicitScope ? normalizeScope(explicitScope) : activeScope;
        const sig = scopeSignature(sc);
        if (!sig) return null;
        return `${STORAGE_PREFIX}${sig}:${String(category || '').trim()}`;
    }

    function clearAllStorageEntries() {
        memoryStore.clear();
        inFlight.clear();
        try {
            if (global.sessionStorage) {
                const keysToDelete = [];
                for (let i = 0; i < global.sessionStorage.length; i++) {
                    const k = global.sessionStorage.key(i);
                    if (k && k.startsWith(STORAGE_PREFIX)) {
                        keysToDelete.push(k);
                    }
                }
                keysToDelete.forEach((k) => global.sessionStorage.removeItem(k));
            }
        } catch {
            // Ignore
        }
    }

    /**
     * Establish or verify the active authenticated user scope.
     * Automatically purges all cached data if a different user/role/campus/college is detected.
     */
    function setScope(scope) {
        const next = normalizeScope(scope);
        const prevSig = scopeSignature(activeScope);
        const nextSig = scopeSignature(next);

        if (prevSig && prevSig !== nextSig) {
            clearAllStorageEntries();
        }

        activeScope = next;
        safeSessionSet(SCOPE_STORAGE_KEY, JSON.stringify(next));
        return next;
    }

    function getScope() {
        return activeScope ? { ...activeScope } : null;
    }

    /**
     * Read a cached value if present and not expired.
     * Returns null on miss or expiration.
     */
    function get(category, options = {}) {
        const key = buildKey(category, options.scope);
        if (!key) return null;

        const now = Date.now();
        const memEntry = memoryStore.get(key);
        if (memEntry) {
            if (memEntry.expiresAt > now) {
                return memEntry.value;
            }
            memoryStore.delete(key);
            safeSessionRemove(key);
            return null;
        }

        const raw = safeSessionGet(key);
        if (!raw) return null;

        try {
            const parsed = JSON.parse(raw);
            if (!parsed || typeof parsed.expiresAt !== 'number' || parsed.expiresAt <= now) {
                safeSessionRemove(key);
                return null;
            }
            memoryStore.set(key, parsed);
            return parsed.value;
        } catch {
            safeSessionRemove(key);
            return null;
        }
    }

    /**
     * Store a non-sensitive value in both memory and sessionStorage with a TTL.
     */
    function set(category, value, ttlMs = DEFAULT_TTL_MS, options = {}) {
        const key = buildKey(category, options.scope);
        if (!key) return value;

        const sanitized = sanitizeValue(value);
        const entry = {
            value: sanitized,
            cachedAt: Date.now(),
            expiresAt: Date.now() + Math.max(1000, Number(ttlMs) || DEFAULT_TTL_MS),
        };

        memoryStore.set(key, entry);
        try {
            safeSessionSet(key, JSON.stringify(entry));
        } catch {
            // Ignore serialization errors
        }
        return sanitized;
    }

    /**
     * Get cached value if valid, otherwise fetch via fetcherFn (with in-flight deduplication).
     * options: { ttlMs?: number, forceRefresh?: boolean }
     */
    async function getOrFetch(category, fetcherFn, options = {}) {
        const forceRefresh = options.forceRefresh === true;
        const ttlMs = options.ttlMs || DEFAULT_TTL_MS;

        if (!forceRefresh) {
            const cached = get(category, options);
            if (cached !== null) {
                return cached;
            }
        }

        const flightKey = buildKey(category, options.scope) || `anon:${category}`;
        if (!forceRefresh && inFlight.has(flightKey)) {
            return inFlight.get(flightKey);
        }

        const promise = (async () => {
            const fresh = await fetcherFn();
            if (fresh !== undefined && fresh !== null) {
                set(category, fresh, ttlMs, options);
            }
            return fresh;
        })();

        inFlight.set(flightKey, promise);
        try {
            return await promise;
        } finally {
            inFlight.delete(flightKey);
        }
    }

    /**
     * Invalidate one or more specific cache categories for the active scope.
     */
    function invalidate(categories) {
        const list = Array.isArray(categories) ? categories : [categories];
        list.forEach((cat) => {
            const key = buildKey(cat);
            if (!key) return;
            memoryStore.delete(key);
            inFlight.delete(key);
            safeSessionRemove(key);
        });
    }

    /**
     * Invalidate all cache categories starting with a given prefix for the active scope.
     */
    function invalidatePrefix(prefix) {
        const base = buildKey(prefix);
        if (!base) return;

        for (const key of Array.from(memoryStore.keys())) {
            if (key.startsWith(base)) {
                memoryStore.delete(key);
            }
        }
        for (const key of Array.from(inFlight.keys())) {
            if (key.startsWith(base)) {
                inFlight.delete(key);
            }
        }
        try {
            if (global.sessionStorage) {
                const toRemove = [];
                for (let i = 0; i < global.sessionStorage.length; i++) {
                    const k = global.sessionStorage.key(i);
                    if (k && k.startsWith(base)) {
                        toRemove.push(k);
                    }
                }
                toRemove.forEach((k) => global.sessionStorage.removeItem(k));
            }
        } catch {
            // Ignore
        }
    }

    /**
     * Clear ALL cached entries and active scope (must be called on logout or auth failure).
     */
    function clearAll() {
        clearAllStorageEntries();
        activeScope = null;
        safeSessionRemove(SCOPE_STORAGE_KEY);
    }

    /**
     * Helper to check if a cached role profile matches a given role (for instant UI hydration
     * before the server session check completes — never used as a security check!).
     */
    function getPeekForRole(expectedRole, category) {
        if (!activeScope) return null;
        const norm = (r) => String(r || '').trim().toLowerCase().replace(/\s+/g, '_');
        const wanted = Array.isArray(expectedRole) ? expectedRole.map(norm) : [norm(expectedRole)];
        const actual = norm(activeScope.role);
        const aliases = {
            developer: ['developer', 'system_admin'],
            system_admin: ['developer', 'system_admin'],
            head_admin: ['head_admin', 'staff', 'admin'],
            staff: ['head_admin', 'staff', 'admin'],
            coordinator: ['coordinator'],
            alumni: ['alumni']
        };
        const allowed = new Set();
        wanted.forEach((w) => {
            allowed.add(w);
            (aliases[w] || []).forEach((a) => allowed.add(a));
        });
        if (!allowed.has(actual)) return null;
        return get(category);
    }

    global.AppCache = {
        setScope,
        getScope,
        get,
        set,
        getOrFetch,
        invalidate,
        invalidatePrefix,
        clearAll,
        getPeekForRole,
    };
})(window);
