<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Ai\CardGenerator;
use App\Ai\GenerationFailed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CardGeneratorTest extends TestCase
{
    private function generator(MockHttpClient $http, ?LoggerInterface $logger = null, bool $enabled = true): CardGenerator
    {
        return new CardGenerator(
            $http, $logger ?? new NullLogger(), new MockClock(), $enabled, 'https://provider.invalid/chat/completions',
            'fake-key', 'test-model', 10, 1, 900, 6000, 8,
        );
    }

    public function testRetryAndSafeUsageMetrics(): void
    {
        $success = new JsonMockResponse([
            'choices' => [['message' => ['content' => '{"cards":[{"front":" Вопрос ","back":"Ответ"}]}']]],
            'usage' => ['total_tokens' => 52, 'completion_tokens' => 'sensitive', 'extra' => 'sensitive'],
        ]);
        $http = new MockHttpClient([new MockResponse('sensitive', ['http_code' => 503]), $success]);
        $metrics = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('info')->willReturnCallback(
            static function (string $message, array $context) use (&$metrics): void {
                self::assertStringNotContainsString('sensitive', $message.json_encode($context));
                self::assertStringNotContainsString('fake-key', $message.json_encode($context));
                $metrics[] = json_decode($context['metrics'], true, flags: JSON_THROW_ON_ERROR);
            },
        );
        self::assertSame([['front' => 'Вопрос', 'back' => 'Ответ']], $this->generator($http, $logger)->generate('sensitive', 2));
        self::assertSame([503, 200], array_column($metrics, 'http_status'));
        self::assertSame('test-model', $metrics[1]['model']);
        self::assertSame(52, $metrics[1]['total_tokens']);
        self::assertArrayHasKey('latency_ms', $metrics[1]);

        $options = $success->getRequestOptions();
        self::assertContains('Authorization: Bearer fake-key', $options['headers']);
        self::assertSame(0, $options['max_redirects']);
        self::assertSame(10.0, (float) $options['max_duration']);
        self::assertFalse($options['extra']['trace_content']);
        $payload = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(900, $payload['max_tokens']);
        self::assertSame(['role' => 'user', 'content' => 'sensitive'], $payload['messages'][1]);
    }

    public static function invalidContents(): iterable
    {
        yield 'broken JSON' => ['{'];
        yield 'not a list' => ['{"cards":{"0":{"front":"A","back":"B"}}}'];
        yield 'empty' => ['{"cards":[]}'];
        yield 'blank' => ['{"cards":[{"front":" ","back":"B"}]}'];
        yield 'wrong type' => ['{"cards":[{"front":123,"back":"B"}]}'];
        yield 'missing back' => ['{"cards":[{"front":"A"}]}'];
        yield 'extra root key' => ['{"cards":[{"front":"A","back":"B"}],"data":{}}'];
        yield 'extra card key' => ['{"cards":[{"front":"A","back":"B","sourcePages":[1]}]}'];
        yield 'duplicate' => ['{"cards":[{"front":"A","back":"B"},{"front":" A","back":"B"}]}'];
        yield 'too many' => ['{"cards":[{"front":"A","back":"B"},{"front":"C","back":"D"},{"front":"E","back":"F"}]}'];
        yield 'too long' => ['{"cards":[{"front":"'.str_repeat('я', 4001).'","back":"B"}]}'];
        yield 'oversized response' => [str_repeat(' ', 262144).'{"cards":[{"front":"A","back":"B"}]}'];
    }

    #[DataProvider('invalidContents')]
    public function testInvalidPreviewIsRejectedWithoutRetry(string $content): void
    {
        $http = new MockHttpClient(new JsonMockResponse(['choices' => [['message' => ['content' => $content]]]]));
        $this->expectException(GenerationFailed::class);
        $this->expectExceptionCode(502);
        $this->expectExceptionMessage('ai_invalid_response');
        try {
            $this->generator($http)->generate('Текст', 2);
        } finally {
            self::assertSame(1, $http->getRequestsCount());
        }
    }

    public function testProviderErrorsAreBoundedAndRedacted(): void
    {
        foreach ([
            [false, [], 0],
            [true, [new MockResponse('sensitive', ['http_code' => 401])], 1],
            [true, [new MockResponse('', ['error' => 'sensitive']), new MockResponse('', ['http_code' => 502])], 2],
        ] as [$enabled, $responses, $expected]) {
            $http = new MockHttpClient($responses);
            try {
                $this->generator($http, enabled: $enabled)->generate('Текст', 1);
                self::fail('Expected a safe provider error');
            } catch (GenerationFailed $error) {
                self::assertSame('ai_unavailable', $error->getMessage());
                self::assertSame(503, $error->getCode());
                self::assertNull($error->getPrevious());
                self::assertSame($expected, $http->getRequestsCount());
            }
        }
    }
}
