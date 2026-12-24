<?php

declare(strict_types=1);

namespace App\Verification;

interface VerificationCodeDelivery
{
    public function send(int $maxUserId, string $login, #[\SensitiveParameter] string $code): void;
}
