<?php

declare(strict_types=1);

namespace App\Study;

enum ReviewRating: string
{
    case Again = 'again';
    case Hard = 'hard';
    case Good = 'good';
    case Easy = 'easy';

    public function intervalDays(int $previous): int
    {
        return min(365, match ($this) {
            self::Again => 0,
            self::Hard => max(1, (int) ceil($previous * 1.2)),
            self::Good => max(1, $previous * 2),
            self::Easy => max(4, $previous * 3),
        });
    }
}
