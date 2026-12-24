<?php

declare(strict_types=1);

namespace App\Verification;

use App\Max\MaxBotClient;
use App\Max\MaxDeliveryFailed;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class ChatVerificationCodeDelivery implements VerificationCodeDelivery
{
    public function __construct(
        private readonly MaxBotClient $bot,
        #[Autowire('%env(bool:VERIFICATION_DEMO_CHAT_ENABLED)%')]
        private readonly bool $enabled,
    ) {
    }

    public function send(int $maxUserId, string $login, #[\SensitiveParameter] string $code): void
    {
        if (!$this->enabled) {
            throw new MaxDeliveryFailed('Демо-доставка кода отключена.');
        }

        $this->bot->send($maxUserId, "Код подтверждения: $code. Он действует 5 минут. Введи его в этом чате.");
    }
}
