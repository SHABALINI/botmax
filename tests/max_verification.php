<?php

declare(strict_types=1);

use App\Kernel;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\HttpClientInterface;

require dirname(__DIR__).'/vendor/autoload.php';

if (!getenv('DB_NAME')) {
    throw new RuntimeException('Укажи DB_NAME отдельной тестовой базы с применёнными миграциями.');
}

$_ENV['APP_SECRET'] = str_repeat('test-only-', 4);
$_ENV['MAX_BOT_TOKEN'] = 'fake-max-token';
$_ENV['MAX_WEBHOOK_SECRET'] = 'fake-webhook-secret';
$_ENV['MAX_CA_FILE'] = '/test/max-ca.pem';
$_ENV['MINI_APP_URL'] = 'https://max.ru/flashnotes_test_bot';
$_ENV['VERIFICATION_DEMO_CHAT_ENABLED'] = '1';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class WebhookTest
{
    public const FIRST = 9007199254742001;
    public const SECOND = 9007199254742002;
    public const THIRD = 9007199254742003;
    public const FOURTH = 9007199254742004;

    public readonly Connection $db;
    public int $maxStatus = 200;
    public ?int $expectVerifiedBeforeSend = null;
    private readonly Kernel $databaseKernel;
    private array $outgoing = [];
    private array $receiptIds = [];

    public function __construct()
    {
        $this->databaseKernel = new Kernel('test', false);
        $this->databaseKernel->boot();
        $this->db = $this->databaseKernel->getContainer()->get('doctrine')->getConnection();
        check(
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM student_account') === 0,
            'Для тестов нужна отдельная пустая база аккаунтов.',
        );
    }

    public function request(array|string $update, int $status = 200, ?string $secret = 'fake-webhook-secret'): ?array
    {
        if (is_array($update) && $update['update_type'] === 'bot_started') {
            $this->receiptIds[] = hash('sha256', $update['user']['user_id'].':bot_started:'.$update['timestamp']);
        } elseif (is_array($update) && $update['update_type'] === 'message_created') {
            $this->receiptIds[] = hash('sha256', $update['message']['sender']['user_id'].':'.$update['message']['body']['mid']);
        }

        $kernel = new Kernel('test', false);
        $kernel->boot();
        $this->outgoing = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            check($method === 'POST', 'Клиент MAX должен отправлять POST.');
            check(str_starts_with($url, 'https://platform-api2.max.ru/messages?user_id='), 'Некорректный адрес MAX.');
            check(in_array('Authorization: fake-max-token', $options['headers'], true), 'Некорректный заголовок Authorization.');
            check($options['cafile'] === $_ENV['MAX_CA_FILE'], 'Клиент MAX должен использовать настроенный сертификат.');
            $body = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
            check($options['extra']['trace_content'] === false, 'Тело запроса не должно попадать в трассировку.');
            $this->outgoing[] = [$url, $body];
            if ($this->expectVerifiedBeforeSend !== null) {
                $account = $this->account($this->expectVerifiedBeforeSend);
                check($account['verified_at'] !== null, 'Кнопка отправлена до коммита привязки.');
                check($this->codeRow($this->expectVerifiedBeforeSend)['consumed_at'] !== null, 'Кнопка отправлена до погашения кода.');
            }

            return new MockResponse('{}', ['http_code' => $this->maxStatus]);
        });
        $kernel->getContainer()->get('test.service_container')->set(HttpClientInterface::class, $client);

        try {
            $request = Request::create('/webhook', 'POST', server: [
                'CONTENT_TYPE' => 'application/json',
            ], content: is_array($update) ? json_encode($update, JSON_THROW_ON_ERROR) : $update);
            if ($secret !== null) {
                $request->headers->set('X-Max-Bot-Api-Secret', $secret);
            }
            $response = $kernel->handle($request, catch: false);
            $kernel->terminate($request, $response);
            check($response->getStatusCode() === $status, 'Неожиданный статус вебхука '.$response->getStatusCode().', ожидался '.$status.'.');
            check(count($this->outgoing) <= 1, 'Одно событие отправило больше одного сообщения.');
            if ($this->outgoing === []) {
                return null;
            }
            $maxId = $update['message']['sender']['user_id'] ?? $update['user']['user_id'];
            check($this->outgoing[0][0] === 'https://platform-api2.max.ru/messages?user_id='.$maxId, 'Сообщение отправлено другому пользователю.');

            return $this->outgoing[0][1];
        } finally {
            $kernel->shutdown();
        }
    }

    public function start(int $maxId, ?int $timestamp = null): ?array
    {
        return $this->request([
            'update_type' => 'bot_started',
            'timestamp' => $timestamp ?? (int) (microtime(true) * 1000),
            'user' => ['user_id' => $maxId, 'is_bot' => false],
        ]);
    }

    public function message(int $maxId, string $text, ?string $mid = null, int $status = 200): ?array
    {
        $mid ??= bin2hex(random_bytes(12));

        return $this->request($this->event($maxId, $mid, $text), $status);
    }

    public function event(int $maxId, string $mid, string $text, string $chatType = 'dialog', ?int $timestamp = null): array
    {
        return [
            'update_type' => 'message_created',
            'timestamp' => $timestamp ?? (int) (microtime(true) * 1000),
            'message' => [
                'sender' => ['user_id' => $maxId, 'is_bot' => false],
                'recipient' => ['chat_type' => $chatType],
                'body' => ['mid' => $mid, 'text' => $text],
            ],
        ];
    }

    public function account(int $maxId): array|false
    {
        return $this->db->fetchAssociative(
            'SELECT * FROM student_account WHERE max_user_id = ?',
            [$maxId],
        );
    }

    public function codeRow(int $maxId): array|false
    {
        return $this->db->fetchAssociative(
            'SELECT c.* FROM verification_code c JOIN student_account a ON c.account_id = a.id WHERE a.max_user_id = ?',
            [$maxId],
        );
    }

    public function cleanup(): void
    {
        foreach ($this->receiptIds as $id) {
            $this->db->delete('verification_message_receipt', ['id' => $id]);
        }
        foreach ([self::FIRST, self::SECOND, self::THIRD, self::FOURTH] as $maxId) {
            $this->db->delete('student_account', ['max_user_id' => $maxId]);
        }
        $this->databaseKernel->shutdown();
    }
}

function replyContains(?array $reply, string $text): void
{
    check(str_contains($reply['text'] ?? '', $text), 'Бот не прислал ожидаемый ответ: '.$text);
    check(!isset($reply['attachments']), 'Бот выдал кнопку до успешной верификации.');
}

function readCode(?array $reply): string
{
    replyContains($reply, 'Код подтверждения');
    check(preg_match('/Код подтверждения: ([0-9]{6})\./u', $reply['text'], $parts) === 1, 'В сообщении нет шестизначного кода.');

    return $parts[1];
}

function checkLaunch(?array $reply): void
{
    $button = $reply['attachments'][0]['payload']['buttons'][0][0] ?? null;
    check(($button['type'] ?? null) === 'open_app' && ($button['web_app'] ?? null) === $_ENV['MINI_APP_URL'], 'Нет корректной кнопки Mini App.');
}

$test = new WebhookTest();
try {
    $id = WebhookTest::FIRST;
    $update = $test->event($id, 'unauthorized', 'stud123456');
    check($test->request($update, 403, null) === null, 'Событие без секрета обработано.');
    check($test->request($update, 403, 'wrong-secret') === null, 'Событие с неверным секретом обработано.');
    check($test->request('{broken', 400) === null, 'Обработан некорректный JSON.');
    check($test->request($test->event($id, 'group', 'stud123456', 'chat')) === null, 'Обработано сообщение из группы.');
    $_ENV['MAX_WEBHOOK_SECRET'] = '';
    check($test->request($update, 503) === null, 'Вебхук работает без настроенного секрета.');
    $_ENV['MAX_WEBHOOK_SECRET'] = 'fake-webhook-secret';
    replyContains($test->start($id), 'формате studXXXXXX');
    foreach (['stud12345', 'stud1234567', 'stud 123456', 'stud１２３４５６', 'xstud123456'] as $invalid) {
        replyContains($test->message($id, $invalid), 'формате studXXXXXX');
    }
    check($test->account($id) === false, 'Невалидный логин создал аккаунт.');
    echo "OK webhook, диалоги и формат логина\n";

    $code = readCode($test->message($id, " \tSTUD123456\u{00A0}", 'normalized'));
    check($test->message($id, 'stud123456', 'normalized') === null, 'Повторная доставка повторно отправила код.');
    $row = $test->codeRow($id);
    check($test->account($id)['login'] === null && $row['requested_login'] === 'stud123456', 'Логин должен быть нормализован и оставаться в коде до подтверждения.');
    check($row['code_hash'] !== $code && preg_match('/\A[0-9a-f]{64}\z/', $row['code_hash']) === 1, 'В БД должен храниться только хэш.');
    check(strtotime($row['expires_at']) - strtotime($row['created_at']) === 300, 'TTL кода должен составлять пять минут.');
    check($row['max_attempts'] === 5, 'Лимит должен составлять пять попыток.');
    replyContains($test->message(WebhookTest::SECOND, $code), 'Код больше недействителен');
    check($test->codeRow($id)['attempts_count'] === 0, 'Чужой MAX ID изменил код.');
    $test->expectVerifiedBeforeSend = $id;
    $test->maxStatus = 502;
    checkLaunch($test->message($id, $code, 'confirm', 503));
    $test->maxStatus = 200;
    checkLaunch($test->message($id, $code, 'confirm'));
    check($test->message($id, $code, 'confirm') === null, 'Подтверждение отправлено повторно после успешной доставки.');
    $test->expectVerifiedBeforeSend = null;
    $bound = $test->account($id);
    $consumed = $test->codeRow($id);
    check($bound['login'] === 'stud123456' && $consumed['attempts_count'] === 1, 'Привязка не подтверждена или обработана дважды.');
    replyContains($test->message($id, $code), 'код больше недействителен');
    check($test->codeRow($id) === $consumed, 'Повторный ввод изменил погашенный код.');
    $startedAt = (int) (microtime(true) * 1000);
    checkLaunch($test->start($id, $startedAt));
    check($test->start($id, $startedAt) === null, 'Повторный bot_started отправил ещё одну кнопку.');
    checkLaunch($test->message($id, '/start', 'fresh-start'));
    check($test->message($id, '/start', 'fresh-start') === null, 'Повторно доставленный /start отправил ещё одну кнопку.');
    check($test->start($id, $startedAt - 600000) === null, 'Задержанный bot_started отправил кнопку.');
    check($test->request($test->event($id, 'queued-start', '/start', timestamp: $startedAt - 600000)) === null, 'Задержанный /start отправил кнопку.');
    check($test->message($id, 'спасибо') === null, 'Обычный текст вызвал повторное подтверждение.');
    checkLaunch($test->message($id, 'stud641357'));
    check($test->account($id) === $bound, 'Подтверждённый аккаунт был перепривязан.');
    echo "OK хэш, подтверждение, погашение, повторный вход и повтор доставки кнопки\n";

    $id = WebhookTest::SECOND;
    $code = readCode($test->message($id, 'stud234567'));
    $wrong = $code === '000000' ? '000001' : '000000';
    replyContains($test->message($id, $wrong, 'wrong-attempt'), 'Неверный код');
    check($test->message($id, $wrong, 'wrong-attempt') === null, 'Ответ о неверном коде отправлен повторно.');
    check($test->codeRow($id)['attempts_count'] === 1, 'Повторная доставка израсходовала попытку.');
    for ($attempt = 2; $attempt <= 5; ++$attempt) {
        replyContains($test->message($id, $wrong), $attempt < 5 ? 'Неверный код' : 'Попытки закончились');
    }
    replyContains($test->message($id, $code), 'Попытки закончились');
    check($test->codeRow($id)['attempts_count'] === 5 && $test->account($id)['verified_at'] === null, 'Лимит попыток можно обойти.');
    replyContains($test->message($id, 'stud999999'), 'пауза 60 секунд');
    $old = $test->codeRow($id);
    $test->db->executeStatement("UPDATE verification_code SET created_at = now() - interval '61 seconds' WHERE id = ?", [$old['id']]);
    $newCode = readCode($test->message($id, 'stud345678'));
    $new = $test->codeRow($id);
    check($new['id'] !== $old['id'] && $newCode !== $code && $new['attempts_count'] === 0, 'Перевыпуск не заменил код.');
    check($test->db->fetchOne('SELECT id FROM verification_code WHERE id = ?', [$old['id']]) === false, 'Старый код остался в базе.');
    replyContains($test->message($id, $code), 'Неверный код');
    $test->db->executeStatement(
        "UPDATE verification_code SET created_at = date_trunc('second', now()) - interval '5 minutes', expires_at = date_trunc('second', now()) WHERE id = ?",
        [$new['id']],
    );
    replyContains($test->message($id, $newCode), 'Срок действия кода истёк');
    check($test->codeRow($id)['attempts_count'] === 1 && $test->account($id)['verified_at'] === null, 'Просроченный код принят или уменьшил число попыток.');
    echo "OK TTL, лимит попыток, cooldown и замена кода\n";

    $third = WebhookTest::THIRD;
    $fourth = WebhookTest::FOURTH;
    $winner = readCode($test->message($third, 'stud456789'));
    $loser = readCode($test->message($fourth, 'stud456789'));
    checkLaunch($test->message($third, $winner));
    $before = $test->codeRow($fourth);
    replyContains($test->message($fourth, $loser), 'привязан к другому аккаунту MAX');
    check($test->account($third)['login'] === 'stud456789', 'У владельца забрали логин.');
    check($test->account($fourth)['verified_at'] === null && $test->codeRow($fourth) === $before, 'Конфликт уникальности не откатил транзакцию.');
    replyContains($test->message($fourth, 'stud123456'), 'пауза 60 секунд');
    $test->db->executeStatement("UPDATE verification_code SET created_at = now() - interval '61 seconds' WHERE id = ?", [$before['id']]);
    replyContains($test->message($fourth, 'stud123456'), 'привязан к другому аккаунту MAX');
    echo "OK конфликт уникальности PostgreSQL и откат подтверждения\n";

    $_ENV['VERIFICATION_DEMO_CHAT_ENABLED'] = '0';
    check($test->message($fourth, 'stud567890', 'delivery-disabled', 503) === null, 'Код отправлен при выключенной демо-доставке.');
    $_ENV['VERIFICATION_DEMO_CHAT_ENABLED'] = '1';
    $before = $test->codeRow($fourth);
    $test->maxStatus = 502;
    readCode($test->message($fourth, 'stud567890', 'retry-delivery', 503));
    check($test->codeRow($fourth) === $before, 'Сбой MAX оставил недоставленный код в БД.');
    $test->maxStatus = 200;
    $retryCode = readCode($test->message($fourth, 'stud567890', 'retry-delivery'));
    checkLaunch($test->message($fourth, $retryCode));
    echo "OK отключение демо-доставки, сбой MAX и повтор выдачи\n";

    $account = $test->account($fourth);
    $test->db->delete('verification_code', ['account_id' => $account['id']]);
    $test->db->executeStatement(
        "UPDATE student_account SET login = NULL, verified_at = NULL, updated_at = date_trunc('second', now()) WHERE id = ?",
        [$account['id']],
    );
    check($test->request($test->event($fourth, 'queued-login', 'stud567890', timestamp: $startedAt - 600000)) === null, 'Старый логин обработан после сброса.');
    check($test->codeRow($fourth) === false, 'Старый логин создал новый код после сброса.');
    replyContains($test->message($fourth, '/start'), 'формате studXXXXXX');
    readCode($test->message($fourth, 'stud567890'));
    echo "OK повторная регистрация после сброса\n";
} finally {
    $test->cleanup();
}
