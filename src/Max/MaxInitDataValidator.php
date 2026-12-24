<?php

declare(strict_types=1);

namespace App\Max;

use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class MaxInitDataValidator
{
    private const FUTURE_TOLERANCE_SECONDS = 30;

    public function __construct(
        private readonly ClockInterface $clock,
        #[Autowire('%env(MAX_BOT_TOKEN)%')]
        #[\SensitiveParameter]
        private readonly string $botToken,
        #[Autowire('%env(int:MAX_INIT_DATA_TTL)%')]
        private readonly int $ttl,
    ) {
    }

    public function isConfigured(): bool
    {
        return trim($this->botToken) !== '' && $this->ttl >= 1 && $this->ttl <= 900;
    }

    public function verifiedMaxUserId(#[\SensitiveParameter] string $initData): ?int
    {
        if (!$this->isConfigured() || strlen($initData) > 16384) {
            return null;
        }

        $parameters = [];
        foreach (explode('&', $initData) as $pair) {
            $parts = explode('=', $pair, 2);
            $key = $parts[0];
            if (!isset($parts[1]) || preg_match('/\A[A-Za-z0-9_]+\z/', $key) !== 1 || isset($parameters[$key])
                || preg_match('/%(?![0-9A-Fa-f]{2})/', $parts[1]) === 1) {
                return null;
            }

            $value = urldecode($parts[1]);
            // Разделитель подписываемых строк не должен встречаться внутри значения.
            if (strpbrk($value, "\r\n") !== false) {
                return null;
            }
            $parameters[$key] = $value;
        }

        $hash = $parameters['hash'] ?? '';
        if (preg_match('/\A[0-9a-f]{64}\z/', $hash) !== 1) {
            return null;
        }
        unset($parameters['hash']);
        ksort($parameters, SORT_STRING);

        $lines = [];
        foreach ($parameters as $key => $value) {
            $lines[] = $key.'='.$value;
        }
        $key = hash_hmac('sha256', $this->botToken, 'WebAppData', true);
        if (!hash_equals(hash_hmac('sha256', implode("\n", $lines), $key), $hash)) {
            return null;
        }

        $date = $parameters['auth_date'] ?? '';
        if (preg_match('/\A[1-9][0-9]*\z/', $date) !== 1) {
            return null;
        }
        $authDate = filter_var($date, FILTER_VALIDATE_INT);
        $now = $this->clock->now()->getTimestamp();
        if ($authDate === false || $authDate < $now - $this->ttl || $authDate > $now + self::FUTURE_TOLERANCE_SECONDS) {
            return null;
        }

        $user = json_decode($parameters['user'] ?? '', true, 16);
        $id = $user['id'] ?? null;

        return is_int($id) && $id > 0 ? $id : null;
    }
}
