export function draftEditor(template, card, persist, save, skip) {
    const editor = template.content.firstElementChild.cloneNode(true);
    if (card.sourcePages?.length) {
        const pages = editor.querySelector('[data-source-pages]');
        pages.textContent = `Стр. ${card.sourcePages.join(', ')}`;
        pages.hidden = false;
    }
    for (const name of ['front', 'back']) {
        const field = editor.elements.namedItem(name);
        field.value = card[name];
        field.oninput = () => {
            card[name] = field.value;
            void persist();
        };
    }
    editor.onsubmit = (event) => {
        event.preventDefault();
        save();
    };
    editor.querySelector('button[type="button"]').onclick = skip;
    return editor;
}

export function aiDrafts(get, cache, run, generate, saveCard) {
    const panel = get('ai');
    const form = get('ai-form');
    const { notes, count } = form.elements;
    const status = get('ai-status');
    const storageWarning = get('ai-storage');
    const clear = get('ai-clear');
    const list = get('ai-list');
    let deckId;
    let key;
    let requestId;
    let cards = [];

    async function persist() {
        clear.hidden = !notes.value && !cards.length;
        if (clear.hidden) {
            storageWarning.hidden = true;
            return cache.remove(key);
        }
        const currentKey = key;
        const saved = await cache.put(key, {
            text: notes.value, count: count.value, requestId, cards,
        });
        if (key === currentKey && !clear.hidden) {
            storageWarning.hidden = saved !== undefined;
        }
    }

    function remove(index) {
        cards.splice(index, 1);
        if (!cards.length) {
            form.reset();
        }
        render();
        return persist();
    }

    function render() {
        form.hidden = cards.length > 0;
        get('ai-preview').hidden = !cards.length;
        clear.hidden = !notes.value && !cards.length;
        list.replaceChildren(...cards.map((card, index) => draftEditor(
            get('ai-card'), card, persist,
            () => run(async () => {
                status.textContent = 'Сохраняем карточку…';
                await saveCard({ front: card.front, back: card.back });
                await remove(index);
                return 'Карточка добавлена в колоду.';
            }, status),
            () => {
                status.textContent = '';
                void remove(index);
            },
        )));
    }

    form.oninput = () => {
        requestId = undefined;
        void persist();
    };
    form.onsubmit = (event) => {
        event.preventDefault();
        void run(async () => {
            if (!notes.value.trim()) {
                throw new Error('invalid_data');
            }
            status.textContent = 'ИИ готовит карточки…';
            requestId ??= crypto.randomUUID();
            await persist();
            try {
                cards = await generate({
                    deck_id: deckId, text: notes.value, count: count.valueAsNumber, request_id: requestId,
                });
            } catch (error) {
                // Reuse the same ID after an interrupted request or an expired session.
                if (['ai_request_conflict', 'ai_invalid_response', 'ai_unavailable'].includes(error.message)) {
                    requestId = undefined;
                    await persist();
                }
                throw error;
            }
            requestId = undefined;
            render();
            await persist();
            return `Подготовлено карточек: ${cards.length}.`;
        }, status);
    };
    clear.onclick = () => {
        if (window.confirm('Удалить текст и все несохранённые карточки ИИ?')) {
            cards = [];
            requestId = undefined;
            status.textContent = '';
            form.reset();
            render();
            void persist();
        }
    };

    return {
        async open(deck) {
            if (!deck) {
                await cache.remove(key);
            }
            deckId = deck?.id;
            key = deck && `ai:${deck.id}:${deck.externalId}`;
            const draft = key && await cache.get(key);
            form.reset();
            if (draft) {
                notes.value = draft.text;
                count.value = draft.count;
            }
            requestId = draft?.requestId;
            cards = draft?.cards ?? [];
            panel.open = Boolean(draft);
            storageWarning.hidden = true;
            status.textContent = draft ? 'Черновик восстановлен на этом устройстве.' : '';
            render();
        },
    };
}
