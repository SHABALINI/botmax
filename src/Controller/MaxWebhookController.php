<?php

declare(strict_types=1);

namespace App\Controller;

use App\Max\MaxBotClient;
use App\Max\MaxDeliveryFailed;
use App\Verification\StudentVerification;
use App\Verification\VerificationReplyDelivery;
use Doctrine\DBAL\Exception as DatabaseException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class MaxWebhookController
{
    public function __construct(
        private readonly MaxBotClient $bot,
        private readonly StudentVerification $verification,
        private readonly VerificationReplyDelivery $delivery,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(MAX_WEBHOOK_SECRET)%')]
        #[\SensitiveParameter]
        private readonly string $webhookSecret,
    ) {
    }

    #[Route('/webhook', name: 'max_webhook', methods: ['POST'])]
    public function __invoke(#[\SensitiveParameter] Request $request): JsonResponse
    {
        if (preg_match('/\A[A-Za-z0-9_-]{5,256}\z/', $this->webhookSecret) !== 1) {
            return new JsonResponse(['ok' => false], 503);
        }

        $providedSecret = $request->headers->get('X-Max-Bot-Api-Secret', '');
        if (!hash_equals($this->webhookSecret, $providedSecret)) {
            return new JsonResponse(['ok' => false], 403);
        }

        $update = json_decode($request->getContent(), true, 64);
        if (!is_array($update) || !is_string($update['update_type'] ?? null)) {
            return new JsonResponse(['ok' => false], 400);
        }

        try {
            $this->handleUpdate($update);
        } catch (MaxDeliveryFailed $exception) {
            $this->logger->error($exception->getMessage());

            return new JsonResponse(['ok' => false], 503);
        } catch (DatabaseException) {
            $this->logger->error('Ошибка PostgreSQL при обработке вебхука MAX.');

            return new JsonResponse(['ok' => false], 503);
        }

        return new JsonResponse(['ok' => true]);
    }

    private function handleUpdate(#[\SensitiveParameter] array $update): void
    {
        $timestamp = $update['timestamp'] ?? null;
        if (!is_int($timestamp) || $timestamp <= 0) {
            return;
        }

        $message = $update['message'] ?? [];
        switch ($update['update_type']) {
            case 'bot_started':
                $user = $update['user'] ?? [];
                $messageId = 'bot_started:'.$timestamp;
                $text = null;
                break;
            case 'message_created':
                if (($message['recipient']['chat_type'] ?? null) !== 'dialog') {
                    return;
                }
                $user = $message['sender'] ?? [];
                $messageId = $message['body']['mid'] ?? null;
                $text = $message['body']['text'] ?? null;
                if (!is_string($messageId) || $messageId === '' || !is_string($text) || $text === '') {
                    return;
                }
                break;
            default:
                return;
        }

        $maxUserId = $user['user_id'] ?? null;
        if (!is_int($maxUserId) || $maxUserId <= 0 || ($user['is_bot'] ?? false) === true) {
            return;
        }
        if (!$this->bot->isConfigured()) {
            throw new MaxDeliveryFailed('Не настроены MAX_BOT_TOKEN или MINI_APP_URL.');
        }

        $receiptId = hash('sha256', $maxUserId.':'.$messageId);
        $reply = $text === null
            ? $this->verification->welcome($maxUserId, $timestamp)
            : $this->verification->handleMessage($maxUserId, $receiptId, $timestamp, $text);
        $this->delivery->sendOnce($receiptId, $maxUserId, $reply);
    }
}
