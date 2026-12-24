<?php

declare(strict_types=1);

namespace App\Ai;

final class GenerationFailed extends \RuntimeException
{
    public function __construct(string $error = 'ai_unavailable', int $status = 503)
    {
        parent::__construct($error, $status);
    }
}
