<?php

declare(strict_types=1);

namespace App\Photo;

final readonly class ProcessPages
{
    public function __construct(public string $id, public int $offset)
    {
    }
}
