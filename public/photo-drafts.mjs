import { draftEditor } from './ai-drafts.mjs';

async function compress(file, maxSide, maxBytes) {
    if (!file.size || file.size > 25 * 1024 * 1024 || !/^image\/(jpeg|png|webp|heic|heif)$/i.test(file.type)) {
        throw new Error('invalid_photo');
    }
    const source = URL.createObjectURL(file);
    try {
        const image = new Image();
        image.src = source;
        await image.decode();
        const longest = Math.max(image.naturalWidth, image.naturalHeight);
        if (Math.min(image.naturalWidth, image.naturalHeight) < 64 || longest > 16000) {
            throw new Error();
        }
        const canvas = document.createElement('canvas');
        const context = canvas.getContext('2d', { alpha: false });
        for (const [size, quality] of [[maxSide, 0.9], [maxSide, 0.8], [1600, 0.78], [1280, 0.75]]) {
            const scale = Math.min(1, size / longest);
            canvas.width = Math.round(image.naturalWidth * scale);
            canvas.height = Math.round(image.naturalHeight * scale);
            context.fillStyle = 'white';
            context.fillRect(0, 0, canvas.width, canvas.height);
            context.drawImage(image, 0, 0, canvas.width, canvas.height);
            const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', quality));
            if (blob && blob.size <= maxBytes && Math.min(canvas.width, canvas.height) >= 64) {
                const thumbnail = document.createElement('canvas');
                thumbnail.width = 150;
                thumbnail.height = Math.round(150 * canvas.height / canvas.width);
                thumbnail.getContext('2d').drawImage(canvas, 0, 0, thumbnail.width, thumbnail.height);
                return { blob, thumbnail };
            }
        }
        throw new Error();
    } catch {
        throw new Error('invalid_photo');
    } finally {
        URL.revokeObjectURL(source);
    }
}

export function photoDrafts(get, cache, run, request, url, refreshCards) {
    const panel = get('photos');
    const { maxPages, maxSide, maxBytes, batch } = panel.dataset;
    const files = get('photo-files');
    const upload = get('photo-upload');
    const status = get('photo-status');
    const progress = get('photo-progress');
    const preview = get('photo-preview');
    const list = get('photo-list');
    const saveAll = get('photo-save-all');
    const poll = get('photo-poll');
    const cancel = get('photo-cancel');
    const retry = get('photo-retry');
    const storageWarning = get('photo-storage');
    let selection = [];
    let base, key, id, timer;
    let edits = [];
    let added = 0;
    let version = 0;

    function renderSelection() {
        get('photo-pages').replaceChildren(...selection.map(({ thumbnail }, index) => {
            const row = document.createElement('li');
            const actions = document.createElement('div');
            actions.className = 'actions';
            const label = document.createElement('strong');
            label.textContent = `Страница ${index + 1}`;
            const controls = document.createElement('div');
            controls.append(label, actions);
            row.append(thumbnail, controls);
            for (const [text, step] of [['Выше', -1], ['Ниже', 1], ['Убрать', 0]]) {
                if (!selection[index + step]) continue;
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = text;
                button.onclick = () => {
                    const [item] = selection.splice(index, 1);
                    if (step) selection.splice(index + step, 0, item);
                    renderSelection();
                };
                actions.append(button);
            }
            return row;
        }));
        files.disabled = selection.length >= Number(maxPages);
        upload.hidden = !selection.length;
        get('photo-restore').hidden = selection.length > 0;
        upload.textContent = `Распознать · страниц ${selection.length} · запросов ${Math.ceil(selection.length / batch)}`;
    }

    files.onchange = () => {
        const incoming = Array.from(files.files);
        files.value = '';
        void run(async () => {
            if (selection.length + incoming.length > Number(maxPages)) throw new Error('photo_limit');
            const prepared = [];
            for (const file of incoming) {
                status.textContent = `Подготовка фото ${prepared.length + 1} из ${incoming.length}…`;
                prepared.push(await compress(file, Number(maxSide), Number(maxBytes)));
            }
            selection.push(...prepared);
            renderSelection();
        }, status);
    };

    async function persist() {
        const current = version;
        const result = await cache.put(key, { id, edits });
        if (current === version) storageWarning.hidden = result !== undefined;
    }

    function renderPreview() {
        list.replaceChildren(...edits.map(card => draftEditor(
            get('ai-card'), card, persist,
            () => decide('one', [card]),
            () => decide('skip', [card]),
        )));
        saveAll.hidden = edits.length <= 1;
        preview.hidden = false;
    }

    saveAll.onclick = () => {
        for (const editor of list.children) {
            if (!editor.reportValidity()) return;
        }
        decide('all', edits);
    };

    function decide(mode, selected) {
        void run(async () => {
            ++version;
            const cards = selected.map(({ index, front, back }) => mode === 'skip' ? { index } : { index, front, back });
            status.textContent = mode === 'skip' ? 'Пропускаем карточку…' : 'Сохраняем…';
            await persist();
            const response = await request(`${base}/${id}/save`, 'POST', JSON.stringify({ mode, cards }));
            const job = await response.json();
            const count = job.added - added;
            await show(job);
            if (mode !== 'skip') await refreshCards();
            if (mode === 'all') return `Добавлено карточек — ${count}. Дубликаты пропущены.`;
            const message = mode === 'skip' ? 'Карточка пропущена.'
                : count ? 'Карточка добавлена в колоду.' : 'Такая карточка уже есть в колоде.';
            return edits.length ? `${message} Осталось — ${edits.length}.` : message;
        }, status);
    }

    function reset() {
        ++version;
        clearTimeout(timer);
        selection = [];
        edits = [];
        added = 0;
        id = null;
        list.replaceChildren();
        get('photo-select').hidden = false;
        storageWarning.hidden = preview.hidden = progress.hidden = cancel.hidden = retry.hidden = poll.hidden = true;
        renderSelection();
    }

    async function finish() {
        reset();
        await cache.remove(key);
    }

    async function show(job) {
        selection = [];
        renderSelection();
        get('photo-select').hidden = true;
        poll.hidden = retry.hidden = true;
        cancel.hidden = false;
        progress.max = job.total;
        progress.value = job.processed;
        progress.hidden = !['queued', 'processing', 'failed'].includes(job.status);
        const position = `${job.processed} из ${job.total}`;
        switch (job.status) {
            case 'queued':
            case 'processing':
                status.textContent = `${job.status === 'queued' ? 'В очереди' : 'Распознаём'} · обработано ${position}`;
                timer = setTimeout(check, 2500);
                break;
            case 'ready': {
                added = job.added;
                const local = new Map(edits.map(card => [card.index, card]));
                edits = job.cards.map(card => {
                    const draft = local.get(card.index);
                    return draft ? { ...card, front: draft.front, back: draft.back } : card;
                });
                renderPreview();
                status.textContent = `Страниц обработано ${position}. Карточек для проверки — ${edits.length}.`;
                await persist();
                break;
            }
            case 'failed':
                retry.hidden = job.error === 'photo_missing';
                status.textContent = retry.hidden ? 'Фото больше недоступно. Отмените задание и загрузите страницы снова.'
                    : `Обработано ${position}. ${job.error === 'ai_invalid_response' ? 'Не удалось разобрать ответ ИИ.' : 'ИИ временно недоступен.'} Продолжение займёт один дополнительный запрос.`;
                break;
            case 'saved':
                await finish();
                status.textContent = `Добавлено карточек — ${job.added}. Дубликаты пропущены.`;
                break;
            case 'empty':
                await finish();
                status.textContent = 'Не удалось разобрать записи. Попробуйте более чёткие фото.';
                break;
            case 'cancelled':
                await finish();
                status.textContent = 'Задание отменено.';
                break;
        }
    }

    // Poll independently so the editor stays usable. Ignore responses from a previous deck.
    async function check() {
        const current = ++version;
        clearTimeout(timer);
        poll.hidden = true;
        try {
            const job = await (await request(`${base}/${id}`)).json();
            if (current === version) await show(job);
        } catch (error) {
            if (current !== version) return;
            if (error.status === 404) {
                await finish();
                status.textContent = 'Задание не найдено или срок хранения истёк. Загрузите фото заново.';
                return;
            }
            poll.hidden = false;
            status.textContent = error.status === 401
                ? 'Сессия истекла. Откройте Mini App заново из чата.'
                : 'Не удалось проверить задание. Проверьте соединение.';
        }
    }
    poll.onclick = check;

    get('photo-restore').onclick = () => void run(async () => {
        const { job } = await (await request(base)).json();
        if (!job) return 'В этой колоде нет незавершённых заданий за последний час.';
        id = job.id;
        await persist();
        await show(job);
        return status.textContent;
    }, status);

    upload.onclick = () => void run(async () => {
        id ??= crypto.randomUUID();
        const body = new FormData();
        body.append('request_id', id);
        selection.forEach(({ blob }, index) => body.append('pages[]', blob, `page-${index + 1}.jpg`));
        status.textContent = 'Загружаем страницы…';
        await persist();
        try {
            const job = await (await request(base, 'POST', body)).json();
            await show(job);
            return status.textContent;
        } catch (error) {
            if (error.status >= 400 && error.status < 500 && error.status !== 401) {
                id = null;
                await cache.remove(key);
            } else {
                get('photo-select').hidden = true;
                poll.hidden = cancel.hidden = false;
            }
            throw error;
        }
    }, status);

    retry.onclick = () => void run(async () => {
        await show(await (await request(`${base}/${id}/retry`, 'POST')).json());
        return status.textContent;
    }, status);

    cancel.onclick = () => {
        if (!window.confirm('Отменить распознавание и удалить несохранённый результат?')) return;
        void run(async () => {
            ++version;
            clearTimeout(timer);
            poll.hidden = false;
            try {
                await request(`${base}/${id}`, 'DELETE');
            } catch (error) {
                if (error.status !== 404) throw error;
            }
            await finish();
            return 'Задание отменено.';
        }, status);
    };

    return {
        hasSelection: () => selection.length > 0,
        async open(deck) {
            reset();
            panel.open = false;
            status.textContent = '';
            if (!deck) {
                if (key) await cache.remove(key);
                return;
            }
            base = `${url(deck.id)}/photo-jobs`;
            key = `photos:${deck.id}:${deck.externalId}`;
            const saved = await cache.get(key);
            if (saved?.id) {
                id = saved.id;
                edits = saved.edits ?? [];
                panel.open = true;
                get('photo-select').hidden = true;
                status.textContent = 'Проверяем задание…';
                if (edits.length) renderPreview();
                void check();
            }
        },
    };
}
