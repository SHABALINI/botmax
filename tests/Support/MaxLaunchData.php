<?php

declare(strict_types=1);

namespace App\Tests\Support;

final class MaxLaunchData
{
    public const BOT_TOKEN = 'fake-max-mini-app-token';
    public const NOW = 1771409719;
    public const MAX_USER_ID = 9007199254742001;

    public static function forUser(int $id, int $timestamp = self::NOW): string
    {
        return self::sign([
            'user' => json_encode(['id' => $id, 'first_name' => 'Макс + & = 100%'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'auth_date' => (string) $timestamp,
            'chat' => '{"id":12345,"type":"DIALOG"}',
            'start_param' => 'test',
        ]);
    }

    /** @param array<string, string> $fields */
    public static function sign(array $fields, string $botToken = self::BOT_TOKEN): string
    {
        $sorted = $fields;
        ksort($sorted, SORT_STRING);
        $signedData = urldecode(http_build_query($sorted, '', "\n"));
        $key = hash_hmac('sha256', $botToken, 'WebAppData', true);
        $fields['hash'] = hash_hmac('sha256', $signedData, $key);

        return http_build_query($fields, '', '&');
    }
}
