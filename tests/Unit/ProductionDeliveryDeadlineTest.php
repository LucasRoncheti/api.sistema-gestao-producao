<?php

namespace Tests\Unit;

use App\Services\Orders\ProductionDeliveryDeadline;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProductionDeliveryDeadlineTest extends TestCase
{
    #[DataProvider('calendarCases')]
    public function test_it_classifies_relative_calendar_days(string $today, int $warning, int $late, string $status): void
    {
        $this->assertSame($status, ProductionDeliveryDeadline::classify('2026-12-01', $today, $warning, $late));
    }

    public static function calendarCases(): array
    {
        return [
            'green across months' => ['2026-11-29', -1, 0, 'on_time'],
            'orange before due' => ['2026-11-30', -1, 0, 'warning'],
            'red on due date' => ['2026-12-01', -1, 0, 'late'],
            'red after due date' => ['2026-12-02', -1, 0, 'late'],
            'green through due date' => ['2026-12-01', 1, 3, 'on_time'],
            'first tolerable day' => ['2026-12-02', 1, 3, 'warning'],
            'last tolerable day' => ['2026-12-03', 1, 3, 'warning'],
            'red after tolerance' => ['2026-12-04', 1, 3, 'late'],
            'red before due date' => ['2026-11-30', -3, -1, 'late'],
        ];
    }
}
