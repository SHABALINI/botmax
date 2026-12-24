# Структура проекта «ФлешКонспект»

| Папка | Что в ней |
| --- | --- |
| `src/` | Серверный код Symfony. `Controller/` принимает запросы, `Entity/` и `Repository/` работают с данными, `Security/` проверяет Bearer-токены. |
| `config/` | Настройки Symfony, маршрутов, безопасности, Doctrine и Twig. |
| `public/` | Корень веб-сервера. Здесь находятся `index.php`, JavaScript и CSS Mini App. |
| `templates/` | Twig-шаблоны страницы входа и интерфейса Mini App. |
| `migrations/` | Миграции схемы PostgreSQL. |
| `tests/` | Unit- и функциональные тесты, включая проверку вебхука MAX. |
| `bin/` | Команда `bin/console` для миграций, проверок и других задач Symfony. |
| `vendor/`, `var/` | Зависимости Composer и рабочие файлы Symfony, включая кэш. |
| `venv/`, `__pycache__/` | Локальное окружение и кэш Python-прототипа `main.py`. |

В корне также лежат `AGENTS.md` с планом и инструкциями, `.env.example` с примером настроек и `composer.json` с зависимостями PHP.

## Папки внутри `src/`

- [`Max/`](src/Max/) отвечает за интеграцию с MAX. `MaxBotClient` отправляет сообщения и кнопку открытия Mini App через Bot API. `MaxInitDataValidator` проверяет подпись и срок действия данных запуска Mini App.
- [`Verification/`](src/Verification/) связывает логин `studXXXXXX` с аккаунтом MAX. Здесь выдаётся одноразовый код, проверяются срок и число попыток, а после успешного ввода код погашается. В демо доставка идёт в чат. Для почтового шлюза можно заменить реализацию `VerificationCodeDelivery`.
- [`Study/`](src/Study/) содержит правила работы с учебными данными. `DeckJson` проверяет входные данные и задаёт формат JSON для импорта и экспорта. `ReviewRating` определяет интервалы для оценок «Снова», «Трудно», «Хорошо» и «Легко».
- [`Command/`](src/Command/) содержит консольные команды Symfony. `php bin/console app:db:check` проверяет подключение к PostgreSQL.
