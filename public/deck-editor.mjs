import { deckCache } from './deck-cache.mjs';
import { photoDrafts } from './photo-drafts.mjs';
import { aiDrafts } from './ai-drafts.mjs';

const errors = {
    invalid_photo: 'Не удалось прочитать фото. Выберите другое изображение в формате JPEG, PNG или WebP.',
    photo_limit: 'Слишком много страниц. Разделите конспект на несколько частей.',
    photo_conflict: 'Задание уже изменилось. Проверьте его состояние.',
    photo_storage_unavailable: 'Сервер не смог записать фото. Повторите загрузку позже.',
    photo_missing: 'Фотография недоступна. Отмените задание и загрузите страницы заново.',
    ai_quota_exceeded: 'Лимит генераций за час исчерпан. Попробуйте позже.',
    ai_invalid_response: 'ИИ вернул некорректные карточки. Попробуйте сократить текст или число карточек.',
    ai_unavailable: 'Генерация временно недоступна. Попробуйте позже.',
    ai_request_conflict: 'Предыдущий результат пока недоступен или срок его хранения истёк. Следующий запрос начнёт новую генерацию.',
    invalid_data: 'Проверьте заполненные поля или формат JSON.',
    import_conflict: 'Колода с этим идентификатором уже существует и была изменена.',
    conflict: 'В этой колоде уже есть карточка с таким вопросом и ответом.',
    deck_full: 'В колоде может быть до 300 карточек.',
    not_found: 'Колода или карточка удалена либо недоступна. Откройте приложение снова, чтобы загрузить список колод.',
    session_expired: 'Сессия истекла. Откройте приложение снова из чата с ботом. Черновик сохранится, если доступно локальное хранилище.',
};

const reviewDate = new Intl.DateTimeFormat('ru', { dateStyle: 'medium', timeStyle: 'short' });

function listButton(label, onClick) {
    const item = document.createElement('li');
    const button = document.createElement('button');
    button.type = 'button';
    button.textContent = label;
    button.addEventListener('click', onClick);
    item.append(button);
    return item;
}

export async function openEditor(shell, decksUrl, request, generateCards) {
    const get = (name) => shell.querySelector(`[data-${name}]`);
    const field = (form, name) => get(form).elements.namedItem(name);
    const status = get('status');
    const workspace = get('workspace');
    const cache = deckCache(shell.dataset.accountId);
    let decks = [];
    let deck = null;
    let cards = [];
    let editingId = null;
    let training = false;
    let practiceIds = null;
    let revealed = false;
    let questionId = null;
    let reviewTimer;
    let busy = false;
    let usingCache = false;

    const url = (id) => `${decksUrl}/${id}`;
    const cardsUrl = () => `${url(deck.id)}/cards`;
    const createCard = (content) => json(cardsUrl(), 'POST', content);
    const drafts = generateCards && aiDrafts(get, cache, run, generateCards, async (content) => {
        const saved = await createCard(content);
        commit(deck, [...cards, saved]);
    });

    const photos = get('photos') && photoDrafts(get, cache, run, request, url, async () => {
        const fresh = await json(cardsUrl());
        commit(deck, fresh.cards);
    });

    async function json(path, method = 'GET', data) {
        const body = data === undefined ? undefined : JSON.stringify(data);
        const response = await request(path, method, body);
        return response.status === 204 ? undefined : response.json();
    }

    async function cached(path) {
        try {
            const data = await json(path);
            void cache.put(path, data);
            return data;
        } catch (error) {
            if (!(error instanceof TypeError) && !(error.status >= 500)) {
                throw error;
            }
            const saved = await cache.get(path);
            if (!saved) {
                throw error;
            }
            usingCache = true;
            return saved;
        }
    }

    async function run(action, feedback = status) {
        if (busy) {
            return;
        }
        busy = true;
        usingCache = false;
        workspace.disabled = true;
        status.textContent = '';
        feedback.textContent = '';
        try {
            const message = await action();
            feedback.textContent = usingCache ? 'Показаны колоды из кэша. Проверьте подключение.' : (message ?? '');
        } catch (error) {
            feedback.textContent = errors[error.message] ?? (error.status === 413
                ? 'Загрузка слишком большая для сервера. Выберите меньше страниц.'
                : 'Не удалось выполнить запрос. Проверьте подключение и попробуйте ещё раз.');
        } finally {
            busy = false;
            workspace.disabled = false;
        }
    }

    function cardFields() {
        return {
            front: field('card-form', 'front').value,
            back: field('card-form', 'back').value,
            pages: field('card-form', 'pages').value,
        };
    }

    function changedCard(fields = cardFields()) {
        const original = cards.find(({ id }) => id === editingId);
        return fields.front !== (original?.front ?? '') || fields.back !== (original?.back ?? '')
            || fields.pages !== (original?.sourcePages.join(', ') ?? '');
    }

    function saveDraft() {
        const title = field('rename', 'title').value;
        const content = cardFields();
        void cache.put('view', {
            deckId: deck?.id,
            newTitle: field('new-deck', 'title').value,
            title: deck && title !== deck.title ? title : null,
            cardId: editingId,
            content: changedCard(content) ? content : null,
            training,
            practiceIds,
            questionId,
            revealed,
        });
    }

    function edit(card = null) {
        editingId = card?.id ?? null;
        get('card-heading').textContent = card ? 'Редактировать карточку' : 'Новая карточка';
        get('cancel-card').hidden = !card;
        get('delete-card').hidden = !card;
        field('card-form', 'front').value = card?.front ?? '';
        field('card-form', 'back').value = card?.back ?? '';
        field('card-form', 'pages').value = card?.sourcePages.join(', ') ?? '';
    }

    function canLeaveEdit() {
        if (!deck) {
            return true;
        }
        const dirty = photos?.hasSelection() || field('rename', 'title').value !== deck.title || changedCard();
        return !dirty || window.confirm('Перейти к другой колоде без сохранения правок?');
    }

    function hideExport() {
        get('export-panel').hidden = true;
        get('export-text').value = '';
        get('export').setAttribute('aria-expanded', 'false');
    }

    async function showDeck(selected, nextCards) {
        deck = selected;
        cards = nextCards;
        training = false;
        practiceIds = null;
        revealed = false;
        questionId = null;
        hideExport();
        field('rename', 'title').value = deck?.title ?? '';
        edit();
        await drafts?.open(deck);
        await photos?.open(deck);
    }

    async function selectDeck(selected) {
        const data = await cached(`${url(selected.id)}/cards`);
        await showDeck(selected, data.cards);
    }

    function render() {
        get('decks').replaceChildren(...decks.map((item) => listButton(item.title, () => {
            if (item.id !== deck?.id && canLeaveEdit()) {
                void run(async () => {
                    await selectDeck(item);
                    render();
                    saveDraft();
                });
            }
        })));
        get('decks').hidden = decks.length === 0;
        get('deck').hidden = !deck;
        if (!deck) {
            clearTimeout(reviewTimer);
            return;
        }
        get('title').textContent = deck.title;
        get('cards').replaceChildren(...cards.map((card) => listButton(card.front, () => {
            if (card.id !== editingId && (!changedCard() || window.confirm('Открыть другую карточку без сохранения правок?'))) {
                edit(card);
                saveDraft();
                field('card-form', 'front').focus();
            }
        })));
        renderReview();
    }

    function renderReview() {
        clearTimeout(reviewTimer);
        const now = Date.now();
        const available = [];
        let nextDueAt = Infinity;
        let reviewed = 0;
        for (const card of cards) {
            if (card.review.count > 0) {
                reviewed++;
            }
            const scheduledAt = Date.parse(card.review.dueAt);
            if (card.review.dueAt === null || scheduledAt <= now) {
                available.push(card);
            } else if (scheduledAt < nextDueAt) {
                nextDueAt = scheduledAt;
            }
        }
        if (Number.isFinite(nextDueAt)) {
            // Timers support delays of at most 2^31 - 1 milliseconds.
            reviewTimer = setTimeout(renderReview, Math.min(nextDueAt - now, 2147483647));
        }
        get('counts').textContent = `Карточек ${cards.length} · к повторению ${available.length} · проверено ${reviewed}`;

        get('review').hidden = !training;
        if (!training) {
            return;
        }
        const practice = practiceIds !== null;
        const queue = practice ? cards.filter(({ id }) => practiceIds.includes(id)) : available;
        const next = queue.find(({ id }) => id === questionId) ?? queue[0];
        if (questionId !== (next?.id ?? null)) {
            questionId = next?.id ?? null;
            revealed = false;
        }
        get('review-heading').textContent = practice ? 'Свободное повторение' : 'Тренировка';
        let question = 'Добавьте карточки, чтобы начать тренировку.';
        if (next) {
            question = next.front;
        } else if (practice && cards.length > 0) {
            question = 'Все карточки просмотрены.';
        } else if (Number.isFinite(nextDueAt)) {
            question = `Следующее повторение ${reviewDate.format(nextDueAt)}.`;
        }
        get('question').textContent = question;
        get('answer').textContent = revealed && next ? next.back : '';
        get('answer').hidden = !revealed || !next;
        get('reveal').hidden = revealed || !next;
        get('ratings').hidden = practice || !revealed || !next;
        get('next-practice').hidden = !practice || !revealed || !next;
    }

    function commit(nextDeck, nextCards = cards) {
        if (field('rename', 'title').value === deck.title) {
            field('rename', 'title').value = nextDeck.title;
        }
        deck = nextDeck;
        cards = nextCards;
        decks = [deck, ...decks.filter(({ id }) => id !== deck.id)];
        void cache.put(decksUrl, { decks });
        void cache.put(cardsUrl(), { cards });
        render();
        saveDraft();
    }

    function submit(form, action) {
        get(form).addEventListener('submit', (event) => {
            event.preventDefault();
            void run(action);
        });
    }

    submit('new-deck', async () => {
        if (!canLeaveEdit()) {
            return;
        }
        const created = await json(decksUrl, 'POST', { title: field('new-deck', 'title').value });
        field('new-deck', 'title').value = '';
        await showDeck(created, []);
        commit(created);
        return 'Колода создана.';
    });

    submit('rename', async () => {
        const updated = await json(url(deck.id), 'PATCH', { title: field('rename', 'title').value });
        field('rename', 'title').value = updated.title;
        commit(updated);
        return 'Название сохранено.';
    });

    submit('card-form', async () => {
        const source = field('card-form', 'pages').value.trim();
        const pages = source ? source.split(',').map((page) => page.trim()) : [];
        if (pages.length > 300 || pages.some((page) => !/^\d+$/.test(page) || Number(page) < 1 || Number(page) > 2147483647)) {
            throw new Error('invalid_data');
        }
        const content = {
            front: field('card-form', 'front').value,
            back: field('card-form', 'back').value,
            sourcePages: pages.map(Number),
        };
        const updated = editingId === null
            ? await createCard(content)
            : await json(`${cardsUrl()}/${editingId}`, 'PATCH', content);
        const nextCards = editingId === null ? [...cards, updated] : cards.map((card) => card.id === updated.id ? updated : card);
        edit();
        revealed = false;
        commit(deck, nextCards);
        return 'Карточка сохранена.';
    });

    get('cancel-card').onclick = () => { edit(); saveDraft(); };
    get('delete-card').onclick = () => {
        if (!window.confirm('Удалить эту карточку?')) {
            return;
        }
        void run(async () => {
            await json(`${cardsUrl()}/${editingId}`, 'DELETE');
            const remaining = cards.filter(({ id }) => id !== editingId);
            edit();
            revealed = false;
            commit(deck, remaining);
            return 'Карточка удалена.';
        });
    };
    get('delete-deck').onclick = () => {
        if (!window.confirm('Удалить колоду вместе с карточками?')) {
            return;
        }
        void run(async () => {
            await json(url(deck.id), 'DELETE');
            void cache.remove(cardsUrl());
            decks = decks.filter(({ id }) => id !== deck.id);
            void cache.put(decksUrl, { decks });
            await showDeck(null, []);
            render();
            saveDraft();
            return 'Колода удалена.';
        });
    };

    submit('import-form', async () => {
        if (!canLeaveEdit()) {
            return;
        }
        const file = get('import-form').querySelector('input[type="file"]').files[0];
        const pasted = field('import-form', 'json').value.trim();
        const maxBytes = 16 * 1024 * 1024;
        if (!pasted && (!file || file.size > maxBytes)) {
            throw new Error('invalid_data');
        }
        const body = pasted || await file.text();
        if (new TextEncoder().encode(body).length > maxBytes) {
            throw new Error('invalid_data');
        }
        const response = await request(`${decksUrl}/import`, 'POST', body);
        const imported = await response.json();
        await selectDeck(imported);
        commit(imported);
        get('import-form').reset();
        get('import').open = false;
        return response.status === 201 ? 'Колода импортирована.' : 'Такая колода уже сохранена.';
    });

    get('export').onclick = () => void run(async () => {
        const data = await json(`${url(deck.id)}/export`);
        get('export-text').value = JSON.stringify(data, null, 2);
        get('export-panel').hidden = false;
        get('export').setAttribute('aria-expanded', 'true');
    });
    get('hide-export').onclick = () => {
        hideExport();
        get('export').focus();
    };
    get('copy').onclick = async () => {
        const output = get('export-text');
        try {
            await navigator.clipboard.writeText(output.value);
            status.textContent = 'JSON скопирован.';
        } catch {
            output.focus();
            output.select();
            status.textContent = 'Скопируйте выделенный JSON средствами устройства.';
        }
    };
    get('save-file').onclick = () => {
        const file = new Blob([get('export-text').value], { type: 'application/json' });
        const link = document.createElement('a');
        const objectUrl = URL.createObjectURL(file);
        link.href = objectUrl;
        link.download = `deck-${deck.externalId}.json`;
        shell.append(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
    };
    get('save-file').hidden = ['ios', 'android'].includes(window.WebApp?.platform);

    function startReview(ids = null) {
        training = true;
        practiceIds = ids;
        questionId = null;
        revealed = false;
        renderReview();
        saveDraft();
    }

    get('start-review').onclick = () => startReview();
    get('start-practice').onclick = () => startReview(cards.map(({ id }) => id));
    get('stop-review').onclick = () => {
        training = false;
        practiceIds = null;
        revealed = false;
        renderReview();
        saveDraft();
    };
    get('reveal').onclick = () => {
        revealed = true;
        renderReview();
        saveDraft();
    };
    get('next-practice').onclick = () => {
        practiceIds = practiceIds.filter((id) => id !== questionId);
        renderReview();
        saveDraft();
    };
    get('ratings').onclick = (event) => {
        const rating = event.target.dataset.rating;
        const card = cards.find(({ id }) => id === questionId);
        if (practiceIds !== null || !rating || !revealed || !card) {
            return;
        }
        void run(async () => {
            try {
                const result = await json(`${cardsUrl()}/${card.id}/review`, 'POST', { rating, reviewCount: card.review.count });
                revealed = false;
                commit(result.deck, cards.map((item) => item.id === card.id ? result.card : item));
                return `Ответ учтён. Эта карточка вернётся ${reviewDate.format(Date.parse(result.card.review.dueAt))}.`;
            } catch (error) {
                if (error.message !== 'review_conflict') {
                    throw error;
                }
                const fresh = await cached(cardsUrl());
                revealed = false;
                commit(deck, fresh.cards);
                return 'Состояние карточки изменилось. Тренировка продолжится с актуальных данных.';
            }
        });
    };

    shell.addEventListener('input', (event) => {
        if (event.target.closest('[data-new-deck], [data-rename], [data-card-form]')) {
            saveDraft();
        }
    });
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && deck !== null) {
            renderReview();
        }
    });

    await run(async () => {
        const view = await cache.get('view');
        ({ decks } = await cached(decksUrl));
        field('new-deck', 'title').value = view?.newTitle ?? '';
        render();
        const saved = decks.find(({ id }) => id === view?.deckId);
        if (saved) {
            await selectDeck(saved);
            const card = cards.find(({ id }) => id === view.cardId);
            edit(card);
            field('rename', 'title').value = view.title ?? saved.title;
            if (view.content) {
                for (const [name, value] of Object.entries(view.content)) {
                    field('card-form', name).value = value;
                }
            }
            training = view.training === true;
            practiceIds = Array.isArray(view.practiceIds) ? view.practiceIds : null;
            questionId = view.questionId;
            revealed = view.revealed === true;
        }
        render();
        return decks.length === 0 ? 'У вас пока нет колод.' : '';
    });
}
