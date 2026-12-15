<?php

namespace App\Services\Orders;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ProductionDeliveryDeadline
{
    public const TIMEZONE = 'America/Sao_Paulo';

    private ?array $settings = null;

    public function settings(): array
    {
        if ($this->settings === null) {
            $row = DB::table('production_deadline_settings')->find(1);
            $this->settings = [
                'warning_starts_day' => (int) $row->warning_starts_day,
                'late_starts_day' => (int) $row->late_starts_day,
            ];
        }

        return $this->settings;
    }

    public function updateSettings(array $settings): void
    {
        $this->settings = array_map('intval', $settings);
        DB::table('production_deadline_settings')->where('id', 1)->update($this->settings);
    }

    public function forOrder(?string $date, bool $active): array
    {
        if (! $active || $date === null) {
            return ['date' => $date, 'status' => $active ? 'unscheduled' : null];
        }

        $settings = $this->settings();

        return [
            'date' => $date,
            'status' => self::classify(
                $date,
                CarbonImmutable::now(self::TIMEZONE)->toDateString(),
                $settings['warning_starts_day'],
                $settings['late_starts_day'],
            ),
        ];
    }

    public static function classify(string $date, string $today, int $warningStarts, int $lateStarts): string
    {
        $deliveryDay = CarbonImmutable::parse($date, 'UTC');
        $currentDay = CarbonImmutable::parse($today, 'UTC');
        $daysSinceDelivery = (int) $deliveryDay->diffInDays($currentDay);

        return match (true) {
            $daysSinceDelivery >= $lateStarts => 'late',
            $daysSinceDelivery >= $warningStarts => 'warning',
            default => 'on_time',
        };
    }
}
