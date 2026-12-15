<?php

namespace App\Services\Dashboard;

class ProductionAnalysisTiming
{
    /** Wall-clock categories are exclusive, unlike accumulated execution effort. */
    public function distribution(array $executions, int $asOf): ?array
    {
        $events = [];
        foreach ($executions as $execution) {
            if (! $execution['valid']) {
                continue;
            }
            $start = strtotime($execution['started_at']);
            $end = $execution['ended_at'] ? strtotime($execution['ended_at']) : $asOf;
            $events[$start] ??= [0, 0];
            $events[$end] ??= [0, 0];
            $events[$start][0]++;
            $events[$end][0]--;
            foreach ($execution['pause_intervals'] as [$a, $b]) {
                $events[$a] ??= [0, 0];
                $events[$b] ??= [0, 0];
                $events[$a][1]++;
                $events[$b][1]--;
            }
        }
        if ($events === []) {
            return null;
        }
        ksort($events, SORT_NUMERIC);
        $active = $paused = $productiveSeconds = $pausedSeconds = $waitingSeconds = 0;
        $previous = array_key_first($events);
        foreach ($events as $time => [$activeDelta, $pausedDelta]) {
            $seconds = $time - $previous;
            if ($active === 0) {
                $waitingSeconds += $seconds;
            } elseif ($active > $paused) {
                $productiveSeconds += $seconds;
            } else {
                $pausedSeconds += $seconds;
            }
            $active += $activeDelta;
            $paused += $pausedDelta;
            $previous = $time;
        }

        return ['productive_seconds' => $productiveSeconds, 'paused_seconds' => $pausedSeconds, 'waiting_seconds' => $waitingSeconds];
    }
}
