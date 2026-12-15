<?php

namespace Tests\Unit;

use App\Services\Dashboard\ProductionAnalysisTiming;
use PHPUnit\Framework\TestCase;

class ProductionAnalysisTimingTest extends TestCase
{
    private function execution(int $start, int $end, array $pauses = []): array
    {
        return ['valid' => true, 'started_at' => gmdate('c', $start), 'ended_at' => gmdate('c', $end), 'pause_intervals' => $pauses];
    }

    public function test_parallel_productive_work_takes_precedence_over_a_paused_execution(): void
    {
        $result = (new ProductionAnalysisTiming)->distribution([
            $this->execution(0, 100, [[20, 80]]), $this->execution(30, 90),
        ], 100);
        $this->assertSame(['productive_seconds' => 90, 'paused_seconds' => 10, 'waiting_seconds' => 0], $result);
        $this->assertSame(100, array_sum($result));
    }

    public function test_waiting_is_the_gap_between_execution_intervals(): void
    {
        $result = (new ProductionAnalysisTiming)->distribution([$this->execution(0, 10), $this->execution(20, 30)], 30);
        $this->assertSame(['productive_seconds' => 20, 'paused_seconds' => 0, 'waiting_seconds' => 10], $result);
    }

    public function test_simultaneous_pauses_count_once_in_wall_clock_distribution(): void
    {
        $result = (new ProductionAnalysisTiming)->distribution([$this->execution(0, 100, [[20, 80]]), $this->execution(0, 100, [[30, 90]])], 100);
        $this->assertSame(['productive_seconds' => 50, 'paused_seconds' => 50, 'waiting_seconds' => 0], $result);
    }

    public function test_open_execution_uses_the_snapshot_and_short_execution_is_preserved(): void
    {
        $open = $this->execution(10, 20);
        $open['ended_at'] = null;
        $result = (new ProductionAnalysisTiming)->distribution([$open, $this->execution(0, 3)], 20);
        $this->assertSame(['productive_seconds' => 13, 'paused_seconds' => 0, 'waiting_seconds' => 7], $result);
    }

    public function test_invalid_or_missing_executions_do_not_become_zero_duration_data(): void
    {
        $invalid = $this->execution(10, 20);
        $invalid['valid'] = false;
        $this->assertNull((new ProductionAnalysisTiming)->distribution([$invalid], 20));
        $this->assertNull((new ProductionAnalysisTiming)->distribution([], 20));
    }
}
