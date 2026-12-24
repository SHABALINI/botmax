<?php

declare(strict_types=1);

namespace App\Tests\Functional;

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
