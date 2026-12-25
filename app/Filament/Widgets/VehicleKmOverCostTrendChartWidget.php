<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\StylesDashboardChart;
use App\Models\VehicleKmCycle;
use App\Services\Km\VehicleKmCycleRecorder;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Carbon;

/**
 * Tổng tiền vượt km định mức theo tháng, cùng số liệu với trang "Chốt KM over" (kỳ đang chạy là số tạm tính).
 */
class VehicleKmOverCostTrendChartWidget extends ChartWidget
{
    use HasWidgetShield;
    use StylesDashboardChart;

    protected ?string $heading = 'Tiền vượt KM theo tháng';

    protected int|string|array $columnSpan = 'full';

    public ?string $filter = '6';

    protected function getFilters(): ?array
    {
        return [
            '3' => '3 tháng gần nhất',
            '6' => '6 tháng gần nhất',
            '12' => '1 năm gần nhất',
        ];
    }

    public function getDescription(): ?string
    {
        $data = $this->getCachedData();
        $running = end($data['datasets'][0]['data']);

        return 'Kỳ đang chạy: '.($running === null ? 'chưa có số liệu' : 'tạm tính '.number_format($running, 0, ',', '.').' đ, cập nhật 12:10 hằng ngày')
            .' · Tháng tính từ 12:00 ngày 23 tháng trước đến 12:00 ngày 23';
    }

    /**
     * Tháng chưa có kỳ nào được lưu trả về null để trống trên biểu đồ, khác với 0 đ (có số liệu, không xe nào vượt).
     */
    protected function getData(): array
    {
        $monthCount = array_key_exists((string) $this->filter, $this->getFilters()) ? (int) $this->filter : 6;
        $current = VehicleKmCycleRecorder::cycleStartFor(now());
        $starts = collect(range($monthCount - 1, 0))
            ->map(fn (int $monthsAgo): Carbon => $current->copy()->subMonthsNoOverflow($monthsAgo));

        $feeByCycle = VehicleKmCycle::query()
            ->where('tracks_km_over', true)
            ->where('cycle_start', '>=', $starts->first())
            ->groupBy('cycle_start')
            ->selectRaw('cycle_start, sum(over_fee) as total_fee')
            ->get()
            ->mapWithKeys(fn (VehicleKmCycle $row): array => [$row->cycle_start->toDateTimeString() => (int) $row->getAttribute('total_fee')]);

        return [
            'datasets' => [[
                'label' => 'Tiền vượt KM (VNĐ)',
                'data' => $starts->map(fn (Carbon $start): ?int => $feeByCycle->get($start->toDateTimeString()))->all(),
                'backgroundColor' => $starts->map(fn (Carbon $start): string => $start->equalTo($current) ? 'rgba(251, 146, 60, 0.6)' : 'rgba(225, 29, 72, 0.85)')->all(),
                'borderRadius' => 6,
                'maxBarThickness' => 48,
            ]],
            'labels' => $starts->map(fn (Carbon $start): string => 'T'.VehicleKmCycleRecorder::monthOf($start).($start->equalTo($current) ? ' (tạm tính)' : ''))->all(),
        ];
    }

    protected function getOptions(): array
    {
        return $this->dashboardChartOptions(['plugins' => ['legend' => ['display' => false]]]);
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
