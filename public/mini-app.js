(() => {
    const launch = document.getElementById('mini-app-launch');
    const status = launch.querySelector('[data-launch-status]');
    const { exchangeUrl, appUrl, decksUrl } = launch.dataset;
    const requestOptions = {
        mode: 'same-origin',
        credentials: 'omit',
        redirect: 'error',
        cache: 'no-store',
    };
    let accessToken;

    function authenticatedFetch(url) {
        return fetch(url, {
            ...requestOptions,
            headers: { Authorization: `Bearer ${accessToken}` },
        });
    }

    async function showDecks(shell) {
        const deckStatus = shell.querySelector('[data-decks-status]');
        const list = shell.querySelector('[data-decks]');

        try {
            const response = await authenticatedFetch(decksUrl);
            if (response.status === 401) {
                accessToken = undefined;
                deckStatus.textContent = 'Вход истёк. Откройте приложение заново из чата с ботом.';
                return;
            }
            if (!response.ok) {
                throw new Error();
            }

            const { decks } = await response.json();
            for (const deck of decks) {
                const item = document.createElement('li');
                item.textContent = deck.title;
                list.append(item);
            }
            deckStatus.textContent = decks.length === 0 ? 'У вас пока нет колод.' : '';
        } catch {
            deckStatus.textContent = 'Не удалось загрузить колоды. Откройте приложение заново.';
        }
    }

    async function start() {
        const initData = window.WebApp?.initData;
        if (typeof initData !== 'string' || initData === '') {
            status.textContent = 'Откройте ФлешКонспект из чата с ботом в MAX. Если он уже открыт в MAX, закройте приложение и запустите его снова.';
            return;
        }

        try {
            const auth = await fetch(exchangeUrl, {
                ...requestOptions,
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ initData }),
            });
            if (auth.status === 403) {
                status.textContent = 'Сначала подтвердите студенческий логин в чате с ботом.';
                return;
            }
            if (auth.status === 401) {
                status.textContent = 'MAX не подтвердил вход. Откройте приложение заново из чата с ботом.';
                return;
            }
            if (!auth.ok) {
                throw new Error();
            }

            ({ access_token: accessToken } = await auth.json());
            if (typeof accessToken !== 'string' || accessToken === '') {
                throw new Error();
            }

            const response = await authenticatedFetch(appUrl);
            if (!response.ok) {
                throw new Error();
            }
            const documentFromServer = new DOMParser().parseFromString(await response.text(), 'text/html');
            const shell = documentFromServer.querySelector('main#mini-app-shell');
            if (!shell) {
                throw new Error();
            }
            launch.replaceWith(shell);
            await showDecks(shell);
        } catch {
            accessToken = undefined;
            status.textContent = 'Не удалось войти. Откройте приложение заново из чата с ботом.';
        }
    }

    void start();
})();
