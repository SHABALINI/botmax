<?php

declare(strict_types=1);

namespace App\Max;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class MaxBotClient
{
    public function __construct(
        private readonly HttpClientInterface $http,
        #[Autowire('%env(MAX_BOT_TOKEN)%')]
        #[\SensitiveParameter]
        private readonly string $token,
        #[Autowire('%env(MINI_APP_URL)%')]
        private readonly string $miniAppUrl,
        #[Autowire('%env(MAX_CA_FILE)%')]
        private readonly string $caFile,
    ) {
    }

    public function isConfigured(): bool
    {
        return preg_match('/\A[\x21-\x7e]+\z/', $this->token) === 1
            && preg_match('~\Ahttps://max\.ru/[A-Za-z0-9_-]+\z~', $this->miniAppUrl) === 1;
    }

    public function send(
        int $maxUserId,
        #[\SensitiveParameter] string $text,
        bool $withMiniApp = false,
    ): void {
        $body = ['text' => $text];
        if ($withMiniApp) {
            $body['attachments'] = [[
                'type' => 'inline_keyboard',
                'payload' => ['buttons' => [[[
                    'type' => 'open_app',
                    'text' => 'Открыть ФлешКонспект',
                    'web_app' => $this->miniAppUrl,
                ]]]],
            ]];
        }

        $options = [
            'query' => ['user_id' => $maxUserId],
            'headers' => ['Authorization' => $this->token],
            'json' => $body,
            'max_duration' => 5,
            'max_redirects' => 0,
            'extra' => ['trace_content' => false],
        ];
        if ($this->caFile !== '') {
            $options['cafile'] = $this->caFile;
        }

        try {
            $response = $this->http->request('POST', 'https://platform-api2.max.ru/messages', $options);
            $status = $response->getStatusCode();
            $response->cancel();
        } catch (TransportExceptionInterface) {
            throw new MaxDeliveryFailed('Сбой соединения с MAX.');
        }

        if ($status < 200 || $status >= 300) {
            throw new MaxDeliveryFailed('MAX отклонил отправку сообщения.');
        }
    }
}
