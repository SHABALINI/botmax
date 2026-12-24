(() => {
    const launch = document.getElementById('mini-app-launch');
    const status = launch.querySelector('[data-launch-status]');
    const { exchangeUrl, refreshUrl, appUrl, decksUrl } = launch.dataset;
    const requestOptions = {
        mode: 'same-origin',
        credentials: 'omit',
        redirect: 'error',
        cache: 'no-store',
    };
    const initData = window.WebApp?.initData;
    let accessToken;
    let accountId;
    let refreshAt;
    let renewing;

    class RequestError extends Error {
        constructor(statusCode, code) {
            super(code);
            this.status = statusCode;
        }
    }

    async function useToken(response) {
        const { access_token: token, expires_in: ttl, account_id: owner } = await response.json();
        if (typeof token !== 'string' || !token || !Number.isInteger(ttl) || ttl < 1 || !Number.isSafeInteger(owner) || owner < 1) {
            throw new Error();
        }
        if (accountId !== undefined && accountId !== owner) {
            accessToken = undefined;
            throw new RequestError(401, 'session_expired');
        }
        accountId = owner;
        accessToken = token;
        refreshAt = performance.now() + (ttl - Math.min(60, ttl / 2)) * 1000;
    }

    async function exchange() {
        const response = await fetch(exchangeUrl, {
            ...requestOptions,
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ initData }),
        });
        if (!response.ok) {
            throw new RequestError(response.status);
        }
        await useToken(response);
    }

    function send(url, method, body) {
        const headers = { Authorization: `Bearer ${accessToken}` };
        if (body !== undefined && !(body instanceof FormData)) {
            headers['Content-Type'] = 'application/json';
        }
        return fetch(url, { ...requestOptions, method, headers, body });
    }

    function renew(operation) {
        renewing ??= operation().finally(() => { renewing = undefined; });
        return renewing;
    }

    async function refresh() {
        const response = await send(refreshUrl, 'POST');
        if (response.ok) {
            await useToken(response);
        } else if (response.status === 401) {
            accessToken = undefined;
        }
    }

    async function recover() {
        try {
            await renew(exchange);
        } catch (error) {
            if (error.status === 401 || error.status === 403) {
                throw new RequestError(401, 'session_expired');
            }
            throw error;
        }
    }

    async function authenticatedFetch(url, method = 'GET', body) {
        if (accessToken && performance.now() >= refreshAt) {
            await renew(refresh).catch(() => {});
        }
        if (!accessToken) {
            await recover();
        }

        const sentToken = accessToken;
        let response = await send(url, method, body);
        if (response.status === 401) {
            if (sentToken === accessToken) {
                accessToken = undefined;
            }
            if (!accessToken) {
                await recover();
            }
            // Security rejected the first request before the controller ran.
            response = await send(url, method, body);
        }
        if (response.status === 401) {
            accessToken = undefined;
            throw new RequestError(401, 'session_expired');
        }
        if (!response.ok) {
            const data = await response.json().catch(() => ({}));
            throw new RequestError(response.status, data.error);
        }

        return response;
    }

    async function start() {
        if (typeof initData !== 'string' || !initData) {
            status.textContent = 'Откройте ФлешКонспект из чата с ботом в MAX.';
            return;
        }

        try {
            await exchange();
            const response = await authenticatedFetch(appUrl);
            const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
            const shell = doc.querySelector('main#mini-app-shell');
            if (!shell || shell.dataset.accountId !== String(accountId)) {
                throw new Error();
            }
            const { openEditor } = await import('./deck-editor.mjs');
            launch.replaceWith(shell);
            const ai = shell.querySelector('[data-ai]');
            const generateCards = ai && (async (data) => {
                const response = await authenticatedFetch(ai.dataset.url, 'POST', JSON.stringify(data));
                return (await response.json()).cards;
            });
            await openEditor(shell, decksUrl, authenticatedFetch, generateCards);
        } catch (error) {
            const message = error.status === 403
                ? 'Сначала подтвердите студенческий логин в чате с ботом.'
                : 'Не удалось войти. Откройте приложение заново из чата с ботом.';
            (document.querySelector('#mini-app-shell [data-status]') ?? status).textContent = message;
        }
    }

    void start();
})();
