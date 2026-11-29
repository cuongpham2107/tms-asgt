<?php

namespace App\Filament\Widgets;

use App\Enums\CheckpointType;
use App\Enums\TripStatus;
use App\Enums\VehicleOwnerType;
use App\Filament\Widgets\Concerns\BuildsShiftTrendBuckets;
use App\Filament\Widgets\Concerns\StylesDashboardChart;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Carbon\Carbon;
use Filament\Widgets\ChartWidget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

class TripOperatingTimeChartWidget extends ChartWidget
{
    use BuildsShiftTrendBuckets;
    use HasWidgetShield;
    use StylesDashboardChart;

    protected ?string $heading = 'Thời gian khai thác (ca 8h–8h+)';

    public ?string $filter = '7days';

    /** @var array{active_vehicles: int, trip_count: int} */
    protected array $latestPeriodMeta = ['active_vehicles' => 0, 'trip_count' => 0];

    protected function getFilters(): ?array
    {
        return $this->shiftTrendFilters();
    }

    /**
     * Tổng giờ khai thác kỳ hiện tại, so sánh kỳ trước và trung bình giờ/xe, giờ/chuyến.
     */
    public function getDescription(): string|Htmlable|null
    {
        $bucketMeta = $this->resolveShiftTrendBuckets($this->filter);
        $periodLabel = $bucketMeta['periodLabel'];
        $comparisonTitle = $bucketMeta['comparisonTitle'];

        $datasets = $this->getCachedData()['datasets'];
        $parts = collect($datasets)->map(function (array $dataset) use ($periodLabel, $comparisonTitle): string {
            $values = array_values($dataset['data']);
            $count = count($values);
            $current = $count > 0 ? (float) $values[$count - 1] : 0.0;
            $previous = $count > 1 ? (float) $values[$count - 2] : 0.0;
            $delta = round($current - $previous, 1);

            $deltaClass = $delta > 0 ? 'text-emerald-600' : ($delta < 0 ? 'text-rose-600' : 'text-gray-400');
            $deltaText = $delta == 0.0
                ? '±0'
                : ($delta > 0 ? '+' : '-').number_format(abs($delta), 1, ',', '.');

            return '<span class="mr-3 inline-flex items-baseline gap-1" title="'.e($comparisonTitle).'"><span class="size-2 self-center rounded-full" style="background: '.e($dataset['borderColor']).'"></span>'
                .e($dataset['label']).' '.e($periodLabel).' <b class="text-sm font-bold tabular-nums text-gray-950 dark:text-white">'.number_format($current, 1, ',', '.').' giờ</b>'
                .'<span class="text-xs tabular-nums '.$deltaClass.'">'.$deltaText.'</span></span>';
        });

        $totalCurrent = 0.0;
        if (isset($datasets[0]['data']) && is_array($datasets[0]['data']) && $datasets[0]['data'] !== []) {
            $totalCurrent = (float) end($datasets[0]['data']);
        }

        $activeVehicles = $this->latestPeriodMeta['active_vehicles'];
        $tripCount = $this->latestPeriodMeta['trip_count'];

        if ($activeVehicles > 0 || $tripCount > 0) {
            $efficiencyBits = [];
            if ($activeVehicles > 0) {
                $efficiencyBits[] = 'TB '.number_format($totalCurrent / $activeVehicles, 1, ',', '.').' giờ/xe ('.$activeVehicles.' xe)';
            }
            if ($tripCount > 0) {
                $efficiencyBits[] = number_format($totalCurrent / $tripCount, 1, ',', '.').' giờ/chuyến';
            }

            $parts->push(
                '<span class="inline-flex items-baseline gap-1 text-xs text-gray-500 dark:text-gray-400">· '
                .e(implode(' · ', $efficiencyBits))
                .'</span>'
            );
        }

        return new HtmlString(
            '<div>'.$parts->implode('').'</div>'
            .'<div class="mt-0.5 text-[11px] text-gray-400 dark:text-gray-500">Tính từ lúc đến đóng hàng đến khi giao hàng xong điểm cuối trong ca 8h–8h+ (không tính chuyến Huỷ &amp; xe chạy không)</div>'
        );
    }

    protected function getData(): array
    {
        ['windowStart' => $windowStart, 'windowEnd' => $windowEnd, 'buckets' => $buckets] = $this->resolveShiftTrendBuckets($this->filter);

        $arrivedType = CheckpointType::ArrivedPickup->value;
        $completedType = CheckpointType::Completed->value;

        $rows = DB::table('trips')
            ->leftJoin('vehicles', 'vehicles.id', '=', 'trips.vehicle_id')
            ->join('trip_checkpoints', function ($join) use ($arrivedType, $completedType): void {
                $join->on('trip_checkpoints.trip_id', '=', 'trips.id')
                    ->whereIn('trip_checkpoints.checkpoint_type', [$arrivedType, $completedType]);
            })
            ->where('trips.status', '!=', TripStatus::Cancelled->value)
            ->where('trips.is_empty_run', false)
            ->groupBy('trips.id', 'trips.vehicle_id', 'vehicles.type')
            ->selectRaw(
                'trips.id, trips.vehicle_id, vehicles.type as vehicle_owner_type, '
                .'MIN(CASE WHEN trip_checkpoints.checkpoint_type = ? THEN COALESCE(trip_checkpoints.adjusted_at, trip_checkpoints.occurred_at) END) as first_arrived_pickup, '
                .'MAX(CASE WHEN trip_checkpoints.checkpoint_type = ? THEN COALESCE(trip_checkpoints.adjusted_at, trip_checkpoints.occurred_at) END) as last_completed',
                [$arrivedType, $completedType]
            )
            ->havingRaw(
                'MAX(CASE WHEN trip_checkpoints.checkpoint_type = ? THEN COALESCE(trip_checkpoints.adjusted_at, trip_checkpoints.occurred_at) END) >= ?',
                [$completedType, $windowStart->toDateTimeString()]
            )
            ->havingRaw(
                'MAX(CASE WHEN trip_checkpoints.checkpoint_type = ? THEN COALESCE(trip_checkpoints.adjusted_at, trip_checkpoints.occurred_at) END) < ?',
                [$completedType, $windowEnd->toDateTimeString()]
            )
            ->get();

        $labels = array_column($buckets, 'label');
        $bucketCount = count($buckets);
        $lastIdx = $bucketCount - 1;

        $totalMinutes = array_fill(0, $bucketCount, 0.0);
        $companyMinutes = array_fill(0, $bucketCount, 0.0);
        $rentMinutes = array_fill(0, $bucketCount, 0.0);
        $latestVehicles = [];
        $latestTrips = 0;

        foreach ($rows as $row) {
            if ($row->first_arrived_pickup === null || $row->last_completed === null) {
                continue;
            }

            $arrivedAt = Carbon::parse($row->first_arrived_pickup);
            $lastCompletedAt = Carbon::parse($row->last_completed);

            if ($lastCompletedAt->lt($arrivedAt)) {
                continue;
            }

            $minutes = (float) $arrivedAt->diffInMinutes($lastCompletedAt);
            if ($minutes <= 0.0) {
                continue;
            }

            $isRent = $row->vehicle_owner_type === VehicleOwnerType::Rent->value;

            foreach ($buckets as $idx => $bucket) {
                if ($lastCompletedAt->gte($bucket['start']) && $lastCompletedAt->lt($bucket['end'])) {
                    $totalMinutes[$idx] += $minutes;
                    if ($isRent) {
                        $rentMinutes[$idx] += $minutes;
                    } else {
                        $companyMinutes[$idx] += $minutes;
                    }

                    if ($idx === $lastIdx) {
                        $latestTrips++;
                        if ($row->vehicle_id !== null) {
                            $latestVehicles[(int) $row->vehicle_id] = true;
                        }
                    }

                    break;
                }
            }
        }

        $this->latestPeriodMeta = [
            'active_vehicles' => count($latestVehicles),
            'trip_count' => $latestTrips,
        ];

        $toHours = static fn (array $items): array => array_map(static fn (float $m): float => round($m / 60, 1), $items);

        return [
            'datasets' => [
                $this->buildTrendLineDataset('Tổng khai thác', $toHours($totalMinutes), '#6366f1', 'rgba(99, 102, 241, 0.10)', true),
                $this->buildTrendLineDataset('Xe công ty', $toHours($companyMinutes), '#0ea5e9', 'rgba(14, 165, 233, 0.05)', false),
                $this->buildTrendLineDataset('Xe thuê ngoài', $toHours($rentMinutes), '#f97316', 'rgba(249, 115, 22, 0.05)', false),
            ],
            'labels' => $labels,
        ];
    }

    protected function getOptions(): array
    {
        return $this->dashboardChartOptions([
            'plugins' => ['tooltip' => ['mode' => 'index', 'intersect' => false]],
            'interaction' => ['mode' => 'index', 'intersect' => false],
        ]);
    }

    protected function getType(): string
    {
        return 'line';
    }
}
