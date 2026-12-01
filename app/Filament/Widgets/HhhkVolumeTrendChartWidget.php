<?php

namespace App\Filament\Widgets;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Filament\Widgets\Concerns\BuildsShiftTrendBuckets;
use App\Filament\Widgets\Concerns\StylesDashboardChart;
use App\Models\Order;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Filament\Widgets\ChartWidget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/**
 * Xu hướng sản lượng Hàng không (HHHK) theo trọng lượng (Kg) cập nhật theo mã đơn hàng.
 */
class HhhkVolumeTrendChartWidget extends ChartWidget
{
    use BuildsShiftTrendBuckets;
    use HasWidgetShield;
    use StylesDashboardChart;

    protected ?string $heading = 'Sản lượng HHHK (Kg · ca 8h–8h+)';

    public ?string $filter = 'weekly';

    /** @var array{latest_orders: int, latest_weighed_orders: int, latest_packages: int, window_total_kg: float} */
    protected array $volumeMeta = [
        'latest_orders' => 0,
        'latest_weighed_orders' => 0,
        'latest_packages' => 0,
        'window_total_kg' => 0.0,
    ];

    protected function getFilters(): ?array
    {
        return $this->shiftTrendFilters();
    }

    /**
     * Sản lượng Kg kỳ hiện tại kèm chênh lệch so với kỳ trước, tổng kỳ và tiến độ cập nhật cân kiện.
     */
    public function getDescription(): string|Htmlable|null
    {
        $bucketMeta = $this->resolveShiftTrendBuckets($this->filter);
        $periodLabel = $bucketMeta['periodLabel'];
        $comparisonTitle = $bucketMeta['comparisonTitle'];

        $datasets = $this->getCachedData()['datasets'];
        $values = isset($datasets[0]['data']) ? array_values($datasets[0]['data']) : [];
        $count = count($values);
        $current = $count > 0 ? (float) $values[$count - 1] : 0.0;
        $previous = $count > 1 ? (float) $values[$count - 2] : 0.0;
        $delta = round($current - $previous, 1);

        $deltaClass = $delta > 0 ? 'text-emerald-600' : ($delta < 0 ? 'text-rose-600' : 'text-gray-400');
        $deltaText = $delta == 0.0
            ? '±0'
            : ($delta > 0 ? '+' : '-').number_format(abs($delta), 0, ',', '.');

        $color = $datasets[0]['borderColor'] ?? '#0284c7';
        $windowTotalKg = $this->volumeMeta['window_total_kg'];
        $latestOrders = $this->volumeMeta['latest_orders'];
        $latestWeighedOrders = $this->volumeMeta['latest_weighed_orders'];
        $latestPackages = $this->volumeMeta['latest_packages'];

        $metaBits = ['Tổng kỳ: '.number_format($windowTotalKg, 0, ',', '.').' kg'];
        if ($latestOrders > 0) {
            $metaBits[] = "{$latestWeighedOrders}/{$latestOrders} đơn đã cập nhật cân";
        }
        if ($latestPackages > 0) {
            $metaBits[] = number_format($latestPackages, 0, ',', '.').' kiện';
        }

        return new HtmlString(
            '<div>'
            .'<span class="mr-3 inline-flex items-baseline gap-1" title="'.e($comparisonTitle).'">'
            .'<span class="size-2 self-center rounded-full" style="background: '.e($color).'"></span>'
            .'Sản lượng '.e($periodLabel).' '
            .'<b class="text-sm font-bold tabular-nums text-gray-950 dark:text-white">'.number_format($current, 0, ',', '.').' kg</b>'
            .'<span class="text-xs tabular-nums '.$deltaClass.'">'.$deltaText.'</span>'
            .'</span>'
            .'<span class="inline-flex items-baseline gap-1 text-xs text-gray-500 dark:text-gray-400">· '.e(implode(' · ', $metaBits)).'</span>'
            .'</div>'
            .'<div class="mt-0.5 text-[11px] text-gray-400 dark:text-gray-500">Tổng trọng lượng (GW · Kg) đơn HHHK theo ca 8h–8h+ (cập nhật từ file cân kiện theo mã đơn hàng)</div>'
        );
    }

    protected function getData(): array
    {
        ['windowStart' => $windowStart, 'windowEnd' => $windowEnd, 'buckets' => $buckets] = $this->resolveShiftTrendBuckets($this->filter);

        $orders = Order::query()
            ->where('type', OrderType::Hhhk->value)
            ->whereNotIn('status', [
                OrderStatus::Draft->value,
                OrderStatus::Cancelled->value,
            ])
            ->where(function (Builder $q) use ($windowStart, $windowEnd): void {
                $q->where(fn (Builder $sq) => $sq->where('planned_loading_at', '>=', $windowStart)->where('planned_loading_at', '<', $windowEnd))
                    ->orWhere(fn (Builder $sq) => $sq->whereNull('planned_loading_at')->where('created_at', '>=', $windowStart)->where('created_at', '<', $windowEnd));
            })
            ->get(['total_weight', 'total_packages', 'planned_loading_at', 'created_at']);

        $labels = array_column($buckets, 'label');
        $bucketCount = count($buckets);
        $lastIdx = $bucketCount - 1;

        $kgData = array_fill(0, $bucketCount, 0.0);
        $latestOrders = 0;
        $latestWeighedOrders = 0;
        $latestPackages = 0;
        $windowTotalKg = 0.0;

        foreach ($orders as $order) {
            $effectiveAt = $order->planned_loading_at ?? $order->created_at;
            if ($effectiveAt === null) {
                continue;
            }

            $weight = max(0.0, (float) ($order->total_weight ?? 0.0));
            $packages = max(0, (int) ($order->total_packages ?? 0));

            foreach ($buckets as $idx => $bucket) {
                if ($effectiveAt->gte($bucket['start']) && $effectiveAt->lt($bucket['end'])) {
                    $kgData[$idx] += $weight;
                    $windowTotalKg += $weight;

                    if ($idx === $lastIdx) {
                        $latestOrders++;
                        if ($weight > 0.0) {
                            $latestWeighedOrders++;
                        }
                        $latestPackages += $packages;
                    }

                    break;
                }
            }
        }

        $this->volumeMeta = [
            'latest_orders' => $latestOrders,
            'latest_weighed_orders' => $latestWeighedOrders,
            'latest_packages' => $latestPackages,
            'window_total_kg' => round($windowTotalKg, 1),
        ];

        $roundedKg = array_map(static fn (float $v): float => round($v, 1), $kgData);

        return [
            'datasets' => [
                $this->buildTrendLineDataset('Sản lượng HHHK (Kg)', $roundedKg, '#0284c7', 'rgba(2, 132, 199, 0.12)', true),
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
