<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Ai\GenerationQuota;
use App\Command\PrunePhotosCommand;
use App\Entity\Card;
use App\Entity\Deck;
use App\Entity\StudentAccount;
use App\Tests\Support\MaxLaunchData;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class MiniAppTest extends WebTestCase
{
    private KernelBrowser $browser;
    private ClockInterface $previousClock;
    private MockClock $clock;
    private ?Connection $db = null;
    /** @var list<int> */
    private array $accountIds = [];

    protected function setUp(): void
    {
        $this->previousClock = Clock::get();
        $this->clock = new MockClock('@'.MaxLaunchData::NOW);
        Clock::set($this->clock);
        $this->browser = self::createClient();
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->accountIds as $accountId) {
                $this->db->delete('student_account', ['id' => $accountId]);
            }
        } finally {
            Clock::set($this->previousClock);
            parent::tearDown();
        }
    }

    public function testPublicLaunchAndWebhook(): void
    {
        $launch = $this->browser->request('GET', '/launch', server: ['HTTP_AUTHORIZATION' => 'Bearer ignored']);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $launch->filterXPath('//script[@src="https://st.max.ru/js/max-web-app.js"]'));
        self::assertCount(1, $launch->filterXPath('//main[@data-app-url="/app" and @data-exchange-url="/api/auth/max"]'));
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');

        $this->browser->jsonRequest('POST', '/webhook', ['update_type' => 'ignored'], [
            'HTTP_X_MAX_BOT_API_SECRET' => 'fake-webhook-test-secret',
        ]);
        self::assertResponseIsSuccessful();
    }

    public function testDirectRequestsRequireBearerAndIgnoreQueryTokens(): void
    {
        foreach (['/app', '/api/decks', '/api/decks/1', '/api/decks/1/cards/1'] as $path) {
            $this->browser->request('GET', $path.'?access_token=ignored');
            self::assertResponseStatusCodeSame(401);
            self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
            self::assertSame(['error' => 'bearer_required'], $this->responseData());
        }
    }

    public function testRejectsMalformedTamperedAndExpiredInitData(): void
    {
        $fresh = MaxLaunchData::forUser(MaxLaunchData::MAX_USER_ID);
        foreach ([null, 'broken', $fresh.'&user=x', str_replace('start_param=test', 'start_param=wrong', $fresh), MaxLaunchData::forUser(123, MaxLaunchData::NOW - 301)] as $data) {
            $this->exchange($data);
            self::assertResponseStatusCodeSame(401);
            self::assertSame(['error' => 'invalid_init_data'], $this->responseData());
        }
    }

    public function testUnboundAndUnverifiedUsersAreForbidden(): void
    {
        $pending = $this->student(null);
        foreach ([$pending->getMaxUserId(), $pending->getMaxUserId() + 1] as $id) {
            $this->exchange(MaxLaunchData::forUser($id));
            self::assertResponseStatusCodeSame(403);
            self::assertSame(['error' => 'student_binding_required'], $this->responseData());
        }
    }

    public function testVerifiedAccessAndOwnership(): void
    {
        $owner = $this->student('stud123451');
        $other = $this->student('stud123452');
        [$ownDeck, $ownCard] = $this->deck($owner, '<b>Своя колода</b>');
        [$otherDeck, $otherCard] = $this->deck($other, 'Чужая колода');
        $token = $this->tokenFor($owner);

        $this->getWithToken('/app', $token);
        self::assertResponseIsSuccessful();
        self::assertSame('stud123451', $this->browser->getCrawler()->filterXPath('//main[@id="mini-app-shell"]//strong')->text());
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertStringContainsString("frame-ancestors 'none'", $this->browser->getResponse()->headers->get('Content-Security-Policy'));
        self::assertStringNotContainsString($token, (string) $this->browser->getResponse()->getContent());

        $this->getWithToken('/api/decks', $token);
        self::assertResponseIsSuccessful();
        $decks = $this->responseData()['decks'];
        self::assertSame([$ownDeck], array_column($decks, 'id'));
        self::assertSame('<b>Своя колода</b>', $decks[0]['title']);

        $this->getWithToken('/api/decks/'.$ownDeck, $token);
        self::assertResponseIsSuccessful();
        self::assertSame($ownDeck, $this->responseData()['id']);

        $this->getWithToken("/api/decks/$ownDeck/cards/$ownCard", $token);
        self::assertResponseIsSuccessful();
        self::assertSame([1, 2], $this->responseData()['sourcePages']);

        foreach (["/api/decks/$otherDeck", "/api/decks/$otherDeck/cards/$otherCard", "/api/decks/$ownDeck/cards/$otherCard", '/api/decks/9999999999'] as $path) {
            $this->getWithToken($path, $token);
            self::assertResponseStatusCodeSame(404);
            self::assertSame(['error' => 'not_found'], $this->responseData());
        }

        $this->browser->request('GET', '/app');
        self::assertResponseStatusCodeSame(401);
    }

    public function testRejectsTamperedExpiredAndRevokedBearerTokens(): void
    {
        $owner = $this->student('stud123453');
        $token = $this->tokenFor($owner);
        $tampered = substr($token, 0, -1).(str_ends_with($token, '0') ? '1' : '0');

        foreach (['/app', '/api/decks'] as $path) {
            $this->assertInvalidToken($path, $tampered);
        }

        $this->clock->sleep(900);
        foreach (['/app', '/api/decks'] as $path) {
            $this->assertInvalidToken($path, $token);
        }

        $this->clock->modify('@'.MaxLaunchData::NOW);
        $this->db->update('student_account', ['login' => null, 'verified_at' => null], ['id' => $owner->getId()]);
        $this->assertInvalidToken('/api/decks', $token);
        $this->exchange(MaxLaunchData::forUser($owner->getMaxUserId()));
        self::assertResponseStatusCodeSame(403);
    }

    public function testDeckAndCardLifecycle(): void
    {
        $token = $this->tokenFor($this->student('stud123454'));
        $created = $this->api('POST', '/api/decks', $token, ['title' => ' <b>Физика</b> '], 201);
        $deckUrl = '/api/decks/'.$created['id'];
        self::assertSame('<b>Физика</b>', $created['title']);
        self::assertSame(1, $created['schemaVersion']);
        self::assertSame(['total' => 0, 'due' => 0, 'reviewed' => 0], $created['counts']);
        $renamed = $this->api('PATCH', $deckUrl, $token, ['title' => 'Механика']);
        self::assertSame($created['externalId'], $renamed['externalId']);
        self::assertSame('Механика', $renamed['title']);

        $content = ['front' => '<svg onload=alert(1)>', 'back' => "  Сила\r\nравна  ", 'sourcePages' => [3, 1, 3]];
        $card = $this->api('POST', $deckUrl.'/cards', $token, $content, 201);
        $cardUrl = $deckUrl.'/cards/'.$card['id'];
        self::assertSame([1, 3], $card['sourcePages']);
        self::assertSame("Сила\nравна", $card['back']);
        self::assertSame($content['front'], $card['front']);
        self::assertSame($card, $this->api('GET', $cardUrl, $token));
        self::assertSame([$card], $this->api('GET', $deckUrl.'/cards', $token)['cards']);
        self::assertSame(['error' => 'conflict'], $this->api('POST', $deckUrl.'/cards', $token, $content, 409));

        $another = $this->api('POST', $deckUrl.'/cards', $token, ['front' => 'Другая', 'back' => 'Карточка'], 201);
        self::assertSame(['error' => 'conflict'], $this->api('PATCH', $deckUrl.'/cards/'.$another['id'], $token, $content, 409));
        self::assertSame('Карточка', $this->api('GET', $deckUrl.'/cards/'.$another['id'], $token)['back']);

        $edited = $this->api('PATCH', $cardUrl, $token, ['back' => 'Исправлено']);
        self::assertSame('Исправлено', $edited['back']);
        self::assertSame($card['externalId'], $edited['externalId']);
        self::assertSame($card['sourcePages'], $edited['sourcePages']);
        self::assertSame(2, $this->api('GET', $deckUrl, $token)['counts']['due']);

        $this->api('DELETE', $cardUrl, $token, expected: 204);
        self::assertSame(['error' => 'not_found'], $this->api('GET', $cardUrl, $token, expected: 404));
        $this->api('DELETE', $deckUrl, $token, expected: 204);
        self::assertSame(['decks' => []], $this->api('GET', '/api/decks', $token));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM card WHERE deck_id = ?', [$created['id']]));
    }

    public function testAllWritesAndExportsRequireOwnership(): void
    {
        $owner = $this->student('stud123455');
        $other = $this->student('stud123456');
        [$deckId, $cardId] = $this->deck($owner, 'Своя');
        [$sameOwnerDeckId, $sameOwnerCardId] = $this->deck($owner, 'Другая своя');
        [$foreignDeckId, $foreignCardId] = $this->deck($other, 'Чужая');
        $token = $this->tokenFor($owner);
        $foreign = '/api/decks/'.$foreignDeckId;
        $own = '/api/decks/'.$deckId;

        foreach (['PATCH', 'DELETE'] as $method) {
            self::assertSame(['error' => 'not_found'], $this->api($method, $foreign, $token, expected: 404));
        }
        self::assertSame(['error' => 'not_found'], $this->api('GET', $foreign.'/export', $token, expected: 404));
        foreach (['GET', 'POST'] as $method) {
            self::assertSame(['error' => 'not_found'], $this->api($method, $foreign.'/cards', $token, expected: 404));
        }
        foreach ([
            "$foreign/cards/$foreignCardId",
            "$own/cards/$foreignCardId",
            "$own/cards/$sameOwnerCardId",
            "/api/decks/$sameOwnerDeckId/cards/$cardId",
        ] as $path) {
            foreach (['GET', 'PATCH', 'DELETE'] as $method) {
                self::assertSame(['error' => 'not_found'], $this->api($method, $path, $token, expected: 404));
            }
            self::assertSame(['error' => 'not_found'], $this->api('POST', $path.'/review', $token, expected: 404));
        }

        foreach ([
            ['POST', '/api/decks'], ['POST', '/api/decks/import'], ['PATCH', $own], ['DELETE', $own],
            ['GET', "$own/export"], ['POST', "$own/cards"], ['GET', "$own/cards"],
            ['PATCH', "$own/cards/$cardId"], ['DELETE', "$own/cards/$cardId"],
            ['POST', "$own/cards/$cardId/review"], ['POST', '/api/auth/refresh'],
        ] as [$method, $path]) {
            $this->browser->request($method, $path);
            self::assertResponseStatusCodeSame(401);
            self::assertSame(['error' => 'bearer_required'], $this->responseData());
        }
    }

    public function testRejectsInvalidJsonAndImportsWithoutOverwriting(): void
    {
        $owner = $this->student('stud123457');
        $other = $this->student('stud123458');
        [$deckId] = $this->deck($owner, 'Исходная');
        $token = $this->tokenFor($owner);
        $otherToken = $this->tokenFor($other);

        foreach ([['title' => 3], ['title' => ' '], ['title' => "Строка\0"], ['title' => 'Колода', 'id' => 2]] as $body) {
            self::assertSame(['error' => 'invalid_data'], $this->api('POST', '/api/decks', $token, $body, 400));
        }
        foreach ([
            ['front' => 'X', 'back' => 'Y', 'sourcePages' => [0]],
            ['front' => 'X', 'back' => 'Y', 'sourcePages' => (object) [1]],
            ['front' => str_repeat('я', 4001), 'back' => 'Y'],
        ] as $body) {
            self::assertSame(['error' => 'invalid_data'], $this->api('POST', "/api/decks/$deckId/cards", $token, $body, 400));
        }

        $data = $this->api('GET', "/api/decks/$deckId/export", $token);
        self::assertResponseHeaderSame('Content-Disposition', 'attachment; filename="deck-'.$data['externalId'].'.json"');
        self::assertArrayNotHasKey('id', $data);
        self::assertArrayNotHasKey('review', $data['cards'][0]);
        self::assertSame($deckId, $this->api('POST', '/api/decks/import', $token, $data)['id']);

        $copy = $this->api('POST', '/api/decks/import', $otherToken, $data, 201);
        self::assertNotSame($deckId, $copy['id']);
        self::assertSame($data['externalId'], $copy['externalId']);
        self::assertSame($copy, $this->api('POST', '/api/decks/import', $otherToken, $data));
        self::assertSame($data['cards'][0]['externalId'], $this->api('GET', '/api/decks/'.$copy['id'].'/cards', $otherToken)['cards'][0]['externalId']);

        $this->api('PATCH', '/api/decks/'.$copy['id'], $otherToken, ['title' => 'Исправленная']);
        self::assertSame(['error' => 'import_conflict'], $this->api('POST', '/api/decks/import', $otherToken, $data, 409));
        self::assertSame('Исправленная', $this->api('GET', '/api/decks/'.$copy['id'], $otherToken)['title']);

        $bad = $data;
        $bad['cards'][] = $bad['cards'][0];
        $bad['externalId'] = '7526c3d4-bc37-4bab-91b7-69e8d2a117ab';
        self::assertSame(['error' => 'invalid_data'], $this->api('POST', '/api/decks/import', $otherToken, $bad, 400));
        $bad = array_replace($data, ['externalId' => $bad['externalId'], 'updatedAt' => "bad\0date"]);
        self::assertSame(['error' => 'invalid_data'], $this->api('POST', '/api/decks/import', $otherToken, $bad, 400));
        self::assertCount(1, $this->api('GET', '/api/decks', $otherToken)['decks']);
    }

    public function testReviewPersistsAndRejectsStaleOrPrematureRatings(): void
    {
        $owner = $this->student('stud123459');
        [$deckId, $cardId] = $this->deck($owner, 'Повторение');
        $token = $this->tokenFor($owner);
        $cardUrl = "/api/decks/$deckId/cards/$cardId";
        $path = $cardUrl.'/review';

        self::assertSame(['error' => 'invalid_data'], $this->api('POST', $path, $token, ['rating' => 'done', 'reviewCount' => 0], 400));
        self::assertSame(['error' => 'invalid_data'], $this->api('POST', $path, $token, ['rating' => 'good', 'reviewCount' => '0'], 400));
        $result = $this->api('POST', $path, $token, ['rating' => 'again', 'reviewCount' => 0]);
        self::assertSame(['count' => 1, 'dueAt' => gmdate(DATE_ATOM, MaxLaunchData::NOW + 600), 'lastRating' => 'again'], $result['card']['review']);
        self::assertSame(['total' => 1, 'due' => 0, 'reviewed' => 1], $result['deck']['counts']);
        foreach ([0, 1] as $count) {
            self::assertSame(['error' => 'review_conflict'], $this->api('POST', $path, $token, ['rating' => 'good', 'reviewCount' => $count], 409));
        }

        $this->clock->sleep(600);
        self::assertSame(1, $this->api('GET', '/api/decks', $token)['decks'][0]['counts']['due']);
        self::assertSame(['error' => 'review_conflict'], $this->api('POST', $path, $token, ['rating' => 'good', 'reviewCount' => 0], 409));
        $result = $this->api('POST', $path, $token, ['rating' => 'good', 'reviewCount' => 1]);
        self::assertSame(['count' => 2, 'dueAt' => gmdate(DATE_ATOM, MaxLaunchData::NOW + 600 + 86400), 'lastRating' => 'good'], $result['card']['review']);
        self::assertSame($result['card'], $this->api('GET', $cardUrl, $token));
    }

    public function testRefreshExpiresAtSessionLimitAndChecksBinding(): void
    {
        $owner = $this->student('stud123460');
        $original = $token = $this->tokenFor($owner);
        for ($i = 1; $i <= 4; ++$i) {
            $this->clock->sleep(850);
            $renewed = $this->api('POST', '/api/auth/refresh', $token);
            self::assertSame($i === 4 ? 200 : 900, $renewed['expires_in']);
            self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
            $token = $renewed['access_token'];
        }

        $this->api('POST', '/api/auth/refresh', $original, expected: 401);
        $this->api('GET', '/api/decks', $token);
        $this->clock->sleep(200);
        $this->api('POST', '/api/auth/refresh', $token, expected: 401);

        $this->clock->modify('@'.MaxLaunchData::NOW);
        $this->db->update('student_account', ['login' => null, 'verified_at' => null], ['id' => $owner->getId()]);
        self::assertSame(['error' => 'invalid_token'], $this->api('POST', '/api/auth/refresh', $original, expected: 401));
    }

    public function testCspAndWebhookSecretRemainEnforced(): void
    {
        $this->browser->request('GET', '/launch');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        $csp = $this->browser->getResponse()->headers->get('Content-Security-Policy');
        self::assertStringContainsString('https://st.max.ru/js/max-web-app.js', $csp);
        self::assertStringContainsString("script-src-attr 'none'", $csp);
        self::assertStringContainsString('frame-ancestors https://max.ru https://*.max.ru', $csp);
        self::assertStringNotContainsString('unsafe-inline', $csp);

        foreach (['wrong', ''] as $secret) {
            $this->browser->jsonRequest('POST', '/webhook', ['update_type' => 'ignored'], [
                'HTTP_X_MAX_BOT_API_SECRET' => $secret,
                'HTTP_AUTHORIZATION' => 'Bearer ignored',
            ]);
            self::assertResponseStatusCodeSame(403);
            self::assertSame(['ok' => false], $this->responseData());
        }
        $this->browser->jsonRequest('POST', '/webhook', [], ['HTTP_X_MAX_BOT_API_SECRET' => 'fake-webhook-test-secret']);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(['ok' => false], $this->responseData());
    }

    public function testAiPreviewOwnershipQuotaAndManualSave(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        $card = ['front' => '<b>Что такое фотосинтез?</b>', 'back' => 'Превращение энергии света в химическую.'];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls, $card): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame('https://provider.invalid/chat/completions', $url);
            $calls[] = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);

            return new JsonMockResponse(['choices' => [['message' => ['content' => json_encode(['cards' => [$card]])]]]]);
        });
        self::getContainer()->set(HttpClientInterface::class, $http);
        $owner = $this->student('stud123480');
        $other = $this->student('stud123481');
        [$ownId] = $this->deck($owner, 'Биология');
        [$otherId] = $this->deck($other, 'Химия');
        $token = $this->tokenFor($owner);
        $path = '/api/ai/generate-cards';
        $body = ['deck_id' => $ownId, 'text' => 'Текст о фотосинтезе', 'count' => 2, 'request_id' => (string) Uuid::v4()];

        $this->getWithToken('/app', $token);
        self::assertCount(1, $this->browser->getCrawler()->filterXPath('//details[@data-ai and @data-url="/api/ai/generate-cards"]'));
        self::assertStringNotContainsString('fake-test-ai-key', (string) $this->browser->getResponse()->getContent());
        $this->browser->jsonRequest('POST', $path, $body);
        self::assertResponseStatusCodeSame(401);
        foreach ([$otherId, 9999999999] as $deckId) {
            self::assertSame(['error' => 'not_found'], $this->api('POST', $path, $token, ['deck_id' => $deckId] + $body, 404));
        }
        foreach ([['count' => 9], ['count' => 0], ['count' => '2'], ['text' => '  '], ['text' => str_repeat('я', 6001)],
            ['request_id' => 'bad'], ['model' => 'other'], ['deck_id' => null]] as $invalid) {
            self::assertSame(['error' => 'invalid_data'], $this->api('POST', $path, $token, $invalid + $body, 400));
        }
        self::assertSame([], $calls);

        $preview = $this->api('POST', $path, $token, $body);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSame(['cards' => [$card]], $preview);
        self::assertSame($preview, $this->api('POST', $path, $token, $body));
        self::assertSame(['error' => 'ai_request_conflict'], $this->api('POST', $path, $token, ['text' => 'Другой'] + $body, 409));
        self::assertCount(1, $calls);
        self::assertSame($body['text'], $calls[0]['messages'][1]['content']);
        foreach ([$owner->getLogin(), (string) $owner->getMaxUserId(), $token, $body['request_id']] as $private) {
            self::assertStringNotContainsString($private, json_encode($calls, JSON_THROW_ON_ERROR));
        }

        $cardsPath = "/api/decks/$ownId/cards";
        self::assertCount(1, $this->api('GET', $cardsPath, $token)['cards']);
        $edited = ['front' => 'Что такое фотосинтез?'] + $preview['cards'][0];
        $created = $this->api('POST', $cardsPath, $token, $edited, 201);
        self::assertSame($edited['front'], $created['front']);
        self::assertSame(['error' => 'conflict'], $this->api('POST', $cardsPath, $token, $edited, 409));
        self::assertCount(2, $this->api('GET', $cardsPath, $token)['cards']);

        $this->api('POST', $path, $token, ['deck_id' => $ownId, 'text' => 'Ещё текст']);
        self::assertSame(['error' => 'ai_quota_exceeded'], $this->api('POST', $path, $token, ['deck_id' => $ownId, 'text' => 'Ещё текст'], 429));
        self::assertCount(2, $calls);
        self::assertSame($preview, $this->api('POST', $path, $this->tokenFor($other), ['deck_id' => $otherId] + $body));
        self::assertCount(3, $calls);
        $this->clock->sleep(3601);
        $this->exchange(MaxLaunchData::forUser($owner->getMaxUserId(), MaxLaunchData::NOW + 3601));
        $this->api('POST', $path, $this->responseData()['access_token'], $body);
        self::assertCount(4, $calls);
    }

    public function testAiInvalidResponseAndFailureConsumeQuota(): void
    {
        $this->browser->disableReboot();
        self::getContainer()->set(HttpClientInterface::class, new MockHttpClient([
            new MockResponse('broken'),
            new JsonMockResponse(['choices' => [['message' => ['content' => '{"cards":[{"front":"private"}]}']]]]),
        ]));
        $owner = $this->student('stud123482');
        [$id] = $this->deck($owner, 'Колода');
        $token = $this->tokenFor($owner);
        $body = ['deck_id' => $id, 'text' => 'Текст'];
        foreach ([502, 502, 429] as $expected) {
            $error = $this->api('POST', '/api/ai/generate-cards', $token, $body, $expected);
            self::assertSame(['error' => $expected === 502 ? 'ai_invalid_response' : 'ai_quota_exceeded'], $error);
        }
        self::assertCount(1, $this->api('GET', "/api/decks/$id/cards", $token)['cards']);
    }

    public function testProviderRejectionIsNotABearerFailureAndRevokedAccountCannotGenerate(): void
    {
        $owner = $this->student('stud123483');
        [$id] = $this->deck($owner, 'Колода');
        $token = $this->tokenFor($owner);
        $path = '/api/ai/generate-cards';
        $body = ['deck_id' => $id, 'text' => 'Конспект'];
        $this->browser->disableReboot();
        self::getContainer()->set(HttpClientInterface::class, new MockHttpClient(
            new MockResponse('internal provider details', ['http_code' => 401]),
        ));
        self::assertSame(['error' => 'ai_unavailable'], $this->api('POST', $path, $token, $body, 503));

        $this->db->update('student_account', ['login' => null, 'verified_at' => null], ['id' => $owner->getId()]);
        self::assertSame(['error' => 'invalid_token'], $this->api('POST', $path, $token, $body, 401));
    }

    private function uploadPages(string $path, string $token, string $id, int $count, int $expected = 202, bool $valid = true): array
    {
        $file = tempnam(sys_get_temp_dir(), 'photo-test-');
        try {
            if ($valid) {
                imagejpeg(imagecreatetruecolor(180, 270), $file);
            }
            file_put_contents($file, 'private-metadata', FILE_APPEND);
            $upload = new UploadedFile($file, 'personal.jpg', 'image/jpeg', test: true);
            $this->browser->request('POST', $path, ['request_id' => $id], ['pages' => array_fill(0, $count, $upload)], [
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            ]);
            self::assertResponseStatusCodeSame($expected);

            return $this->responseData();
        } finally {
            unlink($file);
        }
    }

    private function consumePhotoMessage(): void
    {
        $container = self::getContainer();
        $transport = $container->get('messenger.transport.photos');
        $messages = [...$transport->get()];
        self::assertCount(1, $messages);
        $envelope = $messages[0];
        $container->get(EntityManagerInterface::class)->clear();
        $container->get('messenger.bus.default')->dispatch($envelope->with(new ReceivedStamp('photos')));
        $transport->ack($envelope);
    }

    public function testPhotoCancellationAndExpiryNeverSendImages(): void
    {
        $this->browser->disableReboot();
        self::getContainer()->set(HttpClientInterface::class, new MockHttpClient(static function () {
            self::fail('Cancelled or expired photos reached the model.');
        }));
        $owner = $this->student('stud123493');
        [$deck] = $this->deck($owner, 'Заметки');
        $token = $this->tokenFor($owner);
        $path = "/api/decks/$deck/photo-jobs";
        $dir = dirname(__DIR__, 2).'/var/photos/test/';
        $id = (string) Uuid::v4();
        $this->uploadPages($path, $token, $id, 1);
        self::assertFileExists($dir.hash('sha256', $id).'/1.jpg');
        self::assertSame('cancelled', $this->api('DELETE', "$path/$id", $token)['status']);
        self::assertNull($this->api('GET', $path, $token)['job']);
        self::assertDirectoryDoesNotExist($dir.hash('sha256', $id));
        $this->consumePhotoMessage();

        $id = (string) Uuid::v4();
        $this->uploadPages($path, $token, $id, 1);
        $this->clock->sleep(3601);
        $this->consumePhotoMessage();
        $this->exchange(MaxLaunchData::forUser($owner->getMaxUserId(), MaxLaunchData::NOW + 3601));
        $this->api('GET', "$path/$id", $this->responseData()['access_token'], expected: 404);
        self::assertSame(0, self::getContainer()->get(PrunePhotosCommand::class)());
        self::assertDirectoryDoesNotExist($dir.hash('sha256', $id));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM photo_job WHERE deck_id = ?', [$deck]));
    }

    public function testPhotoSaveOneSkipAndSaveRemaining(): void
    {
        $this->browser->disableReboot();
        $generated = [];
        foreach (range(0, 3) as $i) {
            $generated[] = ['front' => "Вопрос $i", 'back' => "Ответ $i", 'sourcePages' => [$i % 2 + 1]];
        }
        self::getContainer()->set(HttpClientInterface::class, new MockHttpClient(new JsonMockResponse([
            'choices' => [['message' => ['content' => json_encode(['cards' => $generated])]]],
        ])));
        $owner = $this->student('stud123494');
        [$deck] = $this->deck($owner, 'Фотографии');
        $token = $this->tokenFor($owner);
        $path = "/api/decks/$deck/photo-jobs";
        $id = (string) Uuid::v4();
        $save = "$path/$id/save";
        $this->uploadPages($path, $token, $id, 2);
        $this->consumePhotoMessage();

        $one = ['mode' => 'one', 'cards' => [['index' => 1, 'front' => 'Правка', 'back' => 'Ответ']]];
        $skip = ['mode' => 'skip', 'cards' => [['index' => 0]]];
        $all = ['mode' => 'all', 'cards' => [
            ['index' => 2, 'front' => 'Вопрос 2', 'back' => 'Изменено'],
            ['index' => 3, 'front' => 'Вопрос 3', 'back' => 'Ответ 3'],
        ]];
        $this->api('POST', $save, $token, ['mode' => 'one'] + $all, 400);
        $result = $this->api('POST', $save, $token, $one);
        self::assertSame('ready', $result['status']);
        self::assertSame([0, 2, 3], array_column($result['cards'], 'index'));
        self::assertSame(1, $result['added']);
        self::assertSame(1, $this->api('POST', $save, $token, $one)['added']);
        $this->api('POST', $save, $token, $skip);
        $this->api('POST', $save, $token, $skip);
        self::assertSame([2, 3], array_column($this->api('GET', $path, $token)['job']['cards'], 'index'));
        self::assertCount(2, $this->api('GET', "/api/decks/$deck/cards", $token)['cards']);
        $result = $this->api('POST', $save, $token, $all);
        self::assertSame('saved', $result['status']);
        self::assertSame(3, $this->api('POST', $save, $token, $all)['added']);
        $cards = $this->api('GET', "/api/decks/$deck/cards", $token)['cards'];
        self::assertSame(['Термин', 'Правка', 'Вопрос 2', 'Вопрос 3'], array_column($cards, 'front'));
        self::assertSame('Изменено', $cards[2]['back']);
        self::assertSame([[1, 2], [2], [1], [2]], array_column($cards, 'sourcePages'));
    }

    public function testPhotoBatchesResumeAndSaveOnce(): void
    {
        $this->browser->disableReboot();
        self::getContainer()->set(GenerationQuota::class, new GenerationQuota(
            self::getContainer()->get(EntityManagerInterface::class), $this->clock, self::getContainer()->get('cache.app'), 4,
        ));
        $calls = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls): MockResponse {
            $messages = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR)['messages'];
            $pages = [];
            foreach ($messages[1]['content'] as $part) {
                if ($part['type'] === 'text') {
                    $pages[] = $part['text'];
                } else {
                    self::assertStringStartsWith('data:image/jpeg;base64,', $part['image_url']['url']);
                    $jpeg = base64_decode(explode(',', $part['image_url']['url'])[1], true);
                    self::assertStringNotContainsString('private-metadata', $jpeg);
                    self::assertSame(IMAGETYPE_JPEG, getimagesizefromstring($jpeg)[2]);
                }
            }
            self::assertCount(count($pages) * 2, $messages[1]['content']);
            $calls[] = $pages;
            $cards = match (count($calls)) {
                1 => [['front' => 'A', 'back' => 'B', 'sourcePages' => [2, 1]]],
                2 => [['front' => 'A', 'back' => 'B', 'sourcePages' => [1]]], // outside current batch
                3 => [['front' => 'A', 'back' => 'B', 'sourcePages' => [3]], ['front' => 'C', 'back' => 'D', 'sourcePages' => [4]]],
                4 => [['front' => 'Термин', 'back' => 'Определение', 'sourcePages' => [5]]],
            };

            return new JsonMockResponse(['choices' => [['message' => ['content' => json_encode(['cards' => $cards])]]]]);
        });
        self::getContainer()->set(HttpClientInterface::class, $http);
        $owner = $this->student('stud123491');
        $other = $this->student('stud123492');
        [$deck] = $this->deck($owner, 'Фотографии');
        $token = $this->tokenFor($owner);
        $foreign = $this->tokenFor($other);
        $path = "/api/decks/$deck/photo-jobs";
        $id = (string) Uuid::v4();
        $job = "$path/$id";
        $this->browser->request('POST', $path);
        self::assertResponseStatusCodeSame(401);
        $this->uploadPages($path, $foreign, $id, 1, 404);
        $this->uploadPages($path, $token, $id, 6, 400);
        $this->uploadPages($path, $token, $id, 1, 400, false);
        self::assertSame('queued', $this->uploadPages($path, $token, $id, 5)['status']);
        $this->uploadPages($path, $token, $id, 5, 200);
        self::assertSame($id, $this->api('GET', $path, $token)['job']['id']);
        $this->api('GET', $path, $foreign, expected: 404);
        $this->uploadPages($path, $token, $id, 4, 409);
        foreach ([['GET', ''], ['DELETE', ''], ['POST', '/save'], ['POST', '/retry']] as [$method, $suffix]) {
            self::assertSame(['error' => 'not_found'], $this->api($method, $job.$suffix, $foreign, expected: 404));
        }
        self::assertSame([], $calls);
        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM messenger_messages WHERE queue_name='photos'"));
        $this->consumePhotoMessage();
        self::assertSame(2, $this->api('GET', $job, $token)['processed']);
        $this->consumePhotoMessage();
        $failed = $this->api('GET', $job, $token);
        self::assertSame('failed', $failed['status']);
        self::assertSame('ai_invalid_response', $failed['error']);
        self::assertSame(2, $failed['processed']);
        $this->api('POST', "$job/retry", $token);
        $this->api('POST', "$job/retry", $token);
        $this->consumePhotoMessage();
        $this->consumePhotoMessage();
        $ready = $this->api('GET', $job, $token);
        self::assertSame('ready', $ready['status']);
        self::assertSame(5, $ready['processed']);
        self::assertSame([['Страница 1', 'Страница 2'], ['Страница 3', 'Страница 4'], ['Страница 3', 'Страница 4'], ['Страница 5']], $calls);
        self::assertCount(3, $ready['cards']);
        self::assertSame([1, 2, 3], $ready['cards'][0]['sourcePages']);
        self::assertDirectoryDoesNotExist(dirname(__DIR__, 2).'/var/photos/test/'.hash('sha256', $id));
        self::assertSame('ai_quota_exceeded', $this->uploadPages($path, $token, (string) Uuid::v4(), 1, 429)['error']);
        $payload = ['cards' => [
            ['index' => 0, 'front' => 'Правка', 'back' => 'B'],
            ['index' => 2, 'front' => 'Термин', 'back' => 'Определение'],
        ]];
        $this->api('POST', "$job/save", $token, ['cards' => [...$payload['cards'], ['index' => 9]]], 400);
        self::assertCount(1, $this->api('GET', "/api/decks/$deck/cards", $token)['cards']);
        self::assertSame(1, $this->api('POST', "$job/save", $token, $payload)['added']);
        self::assertSame(1, $this->api('POST', "$job/save", $token, $payload)['added']);
        $payload['cards'][0]['front'] = 'Другая правка';
        $this->api('POST', "$job/save", $token, $payload, 409);
        $cards = $this->api('GET', "/api/decks/$deck/cards", $token)['cards'];
        self::assertCount(2, $cards);
        self::assertSame('Правка', $cards[1]['front']);
        self::assertSame([1, 2, 3], $cards[1]['sourcePages']);
    }

    private function api(string $method, string $path, string $token, ?array $body = null, int $expected = 200): array
    {
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        if ($body === null) {
            $this->browser->request($method, $path, server: $headers);
        } else {
            $this->browser->jsonRequest($method, $path, $body, $headers);
        }
        self::assertResponseStatusCodeSame($expected);

        return $expected === 204 ? [] : $this->responseData();
    }

    private function assertInvalidToken(string $path, string $token): void
    {
        $this->getWithToken($path, $token);
        self::assertResponseStatusCodeSame(401);
        self::assertSame(['error' => 'invalid_token'], $this->responseData());
    }

    private function exchange(?string $data): void
    {
        $this->browser->jsonRequest('POST', '/api/auth/max', ['initData' => $data], ['HTTP_AUTHORIZATION' => 'Bearer ignored']);
    }

    private function tokenFor(StudentAccount $account): string
    {
        $this->exchange(MaxLaunchData::forUser($account->getMaxUserId()));
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        $data = $this->responseData();
        self::assertSame($account->getId(), $data['account_id']);
        self::assertSame('Bearer', $data['token_type']);
        self::assertSame(900, $data['expires_in']);

        return $data['access_token'];
    }

    private function getWithToken(string $url, string $token): void
    {
        $this->browser->request('GET', $url, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
    }

    private function responseData(): array
    {
        return json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function student(?string $login): StudentAccount
    {
        if (!getenv('DB_NAME')) {
            self::markTestSkipped('Укажите DB_NAME отдельной тестовой базы PostgreSQL с применёнными миграциями.');
        }

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->db ??= $em->getConnection();
        $account = new StudentAccount(random_int(9007199254742000, 9007199255742000) * 2);
        if ($login !== null) {
            $account->confirmLogin($login, $this->clock->now());
        }
        $em->persist($account);
        $em->flush();
        $this->accountIds[] = $account->getId();

        return $account;
    }

    /** @return array{int, int} */
    private function deck(StudentAccount $account, string $title): array
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $deck = new Deck($account, $title);
        $card = new Card($deck, 'Термин', 'Определение', [1, 2]);
        $em->persist($deck);
        $em->persist($card);
        $em->flush();

        return [$deck->getId(), $card->getId()];
    }
}
