<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\StudentAccount;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class MiniAppToken
{
    private readonly string $signingKey;

    public function __construct(
        private readonly ClockInterface $clock,
        #[Autowire('%env(APP_SECRET)%')]
        #[\SensitiveParameter] string $secret,
        #[Autowire('%env(int:MINI_APP_TOKEN_TTL)%')]
        private readonly int $ttl,
    ) {
        $this->signingKey = strlen($secret) >= 32 && $secret !== 'replace-with-a-generated-secret'
            ? hash_hkdf('sha256', $secret, 32, 'flashnotes/mini-app/bearer/v1')
            : '';
    }

    public function isConfigured(): bool
    {
        return $this->signingKey !== '' && $this->ttl >= 1 && $this->ttl <= 3600;
    }

    /** @return array{access_token: string, token_type: string, expires_in: int} */
    public function issue(StudentAccount $account): array
    {
        $login = $account->getLogin();
        $id = $account->getId();
        if (!$this->isConfigured() || $id === null || $login === null || !$account->isVerified()) {
            throw new \LogicException('Нельзя выдать токен Mini App.');
        }

        $now = $this->clock->now()->getTimestamp();
        $json = json_encode([
            'sub' => $id,
            'max_user_id' => $account->getMaxUserId(),
            'student_code' => $login,
            'iat' => $now,
            'exp' => $now + $this->ttl,
        ], JSON_THROW_ON_ERROR);
        $payload = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');

        return [
            'access_token' => $payload.'.'.hash_hmac('sha256', $payload, $this->signingKey),
            'token_type' => 'Bearer',
            'expires_in' => $this->ttl,
        ];
    }

    /** @return array{sub: int, max_user_id: int, student_code: string, iat: int, exp: int}|null */
    public function verifiedClaims(#[\SensitiveParameter] string $token): ?array
    {
        if (!$this->isConfigured() || preg_match('/\A([A-Za-z0-9_-]{1,512})\.([0-9a-f]{64})\z/', $token, $matches) !== 1) {
            return null;
        }

        [, $payload, $signature] = $matches;
        if (!hash_equals(hash_hmac('sha256', $payload, $this->signingKey), $signature)) {
            return null;
        }

        $json = base64_decode(strtr($payload, '-_', '+/'), true);
        $claims = $json === false ? null : json_decode($json, true, 8);
        $now = $this->clock->now()->getTimestamp();
        if (!is_int($claims['sub'] ?? null) || $claims['sub'] < 1 || $claims['sub'] > 2147483647
            || !is_int($claims['max_user_id'] ?? null) || $claims['max_user_id'] < 1
            || !is_string($claims['student_code'] ?? null) || preg_match(StudentAccount::LOGIN_PATTERN, $claims['student_code']) !== 1
            || !is_int($claims['iat'] ?? null) || $claims['iat'] < 1 || $claims['iat'] > $now
            || !is_int($claims['exp'] ?? null) || $claims['exp'] <= $now || $claims['exp'] - $claims['iat'] > $this->ttl) {
            return null;
        }

        return $claims;
    }
}
