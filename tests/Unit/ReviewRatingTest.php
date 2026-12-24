<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Study\ReviewRating;
use PHPUnit\Framework\TestCase;

final class ReviewRatingTest extends TestCase
{
    public function testIntervalsApplyRatingAndStayWithinOneYear(): void
    {
        self::assertSame(0, ReviewRating::Again->intervalDays(20));
        self::assertSame(1, ReviewRating::Hard->intervalDays(0));
        self::assertSame(3, ReviewRating::Hard->intervalDays(2));
        self::assertSame(1, ReviewRating::Good->intervalDays(0));
        self::assertSame(4, ReviewRating::Good->intervalDays(2));
        self::assertSame(4, ReviewRating::Easy->intervalDays(0));
        self::assertSame(12, ReviewRating::Easy->intervalDays(4));
        self::assertSame(365, ReviewRating::Easy->intervalDays(365));
    }
}
