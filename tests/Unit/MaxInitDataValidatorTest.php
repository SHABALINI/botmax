<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Max\MaxInitDataValidator;
use App\Tests\Support\MaxLaunchData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class MaxInitDataValidatorTest extends TestCase
{
    public function testVerifiesUnsortedLaunchDataAndPreservesBigintId(): void
    {
        $validator = $this->validator();
        self::assertSame(MaxLaunchData::MAX_USER_ID, $validator->verifiedMaxUserId(MaxLaunchData::forUser(MaxLaunchData::MAX_USER_ID)));
        self::assertSame(123, $validator->verifiedMaxUserId(MaxLaunchData::forUser(123, MaxLaunchData::NOW - 300)));
        self::assertSame(123, $validator->verifiedMaxUserId(MaxLaunchData::forUser(123, MaxLaunchData::NOW + 30)));
    }

    #[DataProvider('invalidLaunchData')]
    public function testRejectsInvalidLaunchData(string $data): void
    {
        self::assertNull($this->validator()->verifiedMaxUserId($data));
    }

    public static function invalidLaunchData(): iterable
    {
        $valid = MaxLaunchData::forUser(MaxLaunchData::MAX_USER_ID);
        yield 'changed user' => [str_replace((string) MaxLaunchData::MAX_USER_ID, '345', $valid)];
        yield 'different bot' => [MaxLaunchData::sign(['auth_date' => (string) MaxLaunchData::NOW, 'user' => '{"id":123}'], 'other-bot')];
        yield 'expired' => [MaxLaunchData::forUser(123, MaxLaunchData::NOW - 301)];
        yield 'future' => [MaxLaunchData::forUser(123, MaxLaunchData::NOW + 31)];
        yield 'malformed date' => [MaxLaunchData::sign(['auth_date' => ' '.MaxLaunchData::NOW, 'user' => '{"id":123}'])];
        yield 'missing date' => [MaxLaunchData::sign(['user' => '{"id":123}'])];
        yield 'duplicate field' => [$valid.'&auth_date='.MaxLaunchData::NOW];
        yield 'duplicate hash' => [$valid.'&hash='.substr($valid, -64)];
        yield 'ambiguous line delimiter' => [MaxLaunchData::sign(['auth_date' => (string) MaxLaunchData::NOW, 'user' => '{"id":123}', 'query_id' => "test\nstart_param=test"])];
        yield 'broken URL encoding' => [$valid.'&other=%ZZ'];
        yield 'invalid user JSON' => [MaxLaunchData::sign(['auth_date' => (string) MaxLaunchData::NOW, 'user' => '{"id":'])];
        yield 'invalid user id' => [MaxLaunchData::sign(['auth_date' => (string) MaxLaunchData::NOW, 'user' => '{"id":"123"}'])];
        yield 'id out of range' => [MaxLaunchData::sign(['auth_date' => (string) MaxLaunchData::NOW, 'user' => '{"id":9223372036854775808}'])];
        yield 'empty' => [''];
    }

    private function validator(): MaxInitDataValidator
    {
        return new MaxInitDataValidator(new MockClock('@'.MaxLaunchData::NOW), MaxLaunchData::BOT_TOKEN, 300);
    }
}
