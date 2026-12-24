<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\StudentAccount;
use App\Security\MiniAppToken;
use App\Tests\Support\MaxLaunchData;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class MiniAppTokenTest extends TestCase
{
    public function testSecretRotationRevokesAlreadyIssuedAndRefreshedTokens(): void
    {
        $clock = new MockClock('@'.MaxLaunchData::NOW);
        $tokens = new MiniAppToken($clock, str_repeat('a', 32), 900);
        $rotated = new MiniAppToken($clock, str_repeat('b', 32), 900);
        $account = new StudentAccount(MaxLaunchData::MAX_USER_ID);
        (new \ReflectionProperty(StudentAccount::class, 'id'))->setValue($account, 1);
        $account->confirmLogin('stud123499', $clock->now());
        $token = $tokens->issue($account)['access_token'];

        self::assertNotNull($tokens->verifiedClaims($token));
        self::assertNull($rotated->verifiedClaims($token));
        self::assertNull($rotated->refresh($account, $token));

        $clock->sleep(850);
        $refreshed = $tokens->refresh($account, $token)['access_token'];
        self::assertNotSame($token, $refreshed);
        self::assertNull($rotated->verifiedClaims($refreshed));
        $clock->sleep(50);
        self::assertNull($tokens->verifiedClaims($token));
        self::assertNotNull($tokens->verifiedClaims($refreshed));
    }
}
