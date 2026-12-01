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
 * Tỷ lệ đơn Hàng không (HHHK) vs Hàng ngoài và xu hướng 2 đường theo ca 8h–8h+.
 */
class OrderTypeChartWidget extends ChartWidget
{
    use BuildsShiftTrendBuckets;
    use HasWidgetShield;
    use StylesDashboardChart;

    protected ?string $heading = 'Cơ cấu loại hàng hoá (ca 8h–8h+)';

    public ?string $filter = '7days';

    protected function getFilters(): ?array
    {
        return $this->shiftTrendFilters();
    }

    /**
     * Hiển thị tỷ lệ % tổng kỳ, thanh tỷ trọng và số đơn kỳ hiện tại kèm chênh lệch so với kỳ trước.
     */
    public function getDescription(): string|Htmlable|null
    {
        $bucketMeta = $this->resolveShiftTrendBuckets($this->filter);
        $periodLabel = $bucketMeta['periodLabel'];
        $comparisonTitle = $bucketMeta['comparisonTitle'];
        $datasets = $this->getCachedData()['datasets'];

        $hhhkTotal = isset($datasets[0]['data']) ? (int) array_sum($datasets[0]['data']) : 0;
        $externalTotal = isset($datasets[1]['data']) ? (int) array_sum($datasets[1]['data']) : 0;
        $grandTotal = $hhhkTotal + $externalTotal;

        $hhhkPct = $grandTotal > 0 ? (int) round($hhhkTotal / $grandTotal * 100) : 0;
        $externalPct = $grandTotal > 0
            ? ($externalTotal === 0 ? 0 : ($hhhkTotal === 0 ? 100 : 100 - $hhhkPct))
            : 0;
        $pcts = [$hhhkPct, $externalPct];
        $totals = [$hhhkTotal, $externalTotal];

        $fmt = static fn (int $value): string => number_format($value, 0, ',', '.');

        $parts = collect($datasets)->values()->map(function (array $dataset, int $index) use ($periodLabel, $comparisonTitle, $pcts, $totals, $fmt): string {
            $values = array_values($dataset['data']);
            $count = count($values);
            $current = $count > 0 ? (int) $values[$count - 1] : 0;
            $previous = $count > 1 ? (int) $values[$count - 2] : 0;
            $delta = $current - $previous;
            $deltaClass = $delta > 0 ? 'text-emerald-600' : ($delta < 0 ? 'text-rose-600' : 'text-gray-400');
            $deltaText = $delta === 0 ? '±0' : sprintf('%+d', $delta);

            return '<span class="mr-3 inline-flex items-baseline gap-1" title="'.e($comparisonTitle).'">'
                .'<span class="size-2 self-center rounded-full" style="background: '.e($dataset['borderColor']).'"></span>'
                .e($dataset['label']).' '
                .'<b class="text-sm font-bold tabular-nums text-gray-950 dark:text-white">'.$pcts[$index].'%</b>'
                .'<span class="text-xs tabular-nums text-gray-500 dark:text-gray-400">('.$fmt($totals[$index]).' đơn)</span>'
                .'<span class="text-xs tabular-nums text-gray-500 dark:text-gray-400">· '.e($periodLabel).' '.$fmt($current).'</span>'
                .'<span class="text-xs tabular-nums '.$deltaClass.'">'.$deltaText.'</span>'
                .'</span>';
        });

        $barSegments = '';
        if ($grandTotal > 0) {
            foreach ($datasets as $index => $dataset) {
                if ($totals[$index] > 0) {
                    $width = round($totals[$index] / $grandTotal * 100, 2);
                    $barSegments .= '<div style="width: '.$width.'%; background: '.e($dataset['borderColor']).'" title="'.e($dataset['label']).': '.$fmt($totals[$index]).' đơn ('.$pcts[$index].'%)"></div>';
                }
            }
        }

        return new HtmlString(
            '<div>'.$parts->implode('').'</div>'
            .'<div class="mt-1.5 flex h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-white/5">'.$barSegments.'</div>'
            .'<div class="mt-1 text-[11px] text-gray-400 dark:text-gray-500">Tổng '.$fmt($grandTotal).' đơn đã gán xe theo ca 8h–8h+ (không tính Nháp &amp; Đã huỷ)</div>'
        );
    }

    protected function getData(): array
    {
        ['windowStart' => $windowStart, 'windowEnd' => $windowEnd, 'buckets' => $buckets] = $this->resolveShiftTrendBuckets($this->filter);

        $orders = Order::query()
            ->whereNotIn('status', [
                OrderStatus::Draft->value,
                OrderStatus::Cancelled->value,
            ])
            ->where(function (Builder $q) use ($windowStart, $windowEnd): void {
                $q->where(fn (Builder $sq) => $sq->where('planned_loading_at', '>=', $windowStart)->where('planned_loading_at', '<', $windowEnd))
                    ->orWhere(fn (Builder $sq) => $sq->whereNull('planned_loading_at')->where('created_at', '>=', $windowStart)->where('created_at', '<', $windowEnd));
            })
            ->get(['type', 'planned_loading_at', 'created_at']);

        $labels = array_column($buckets, 'label');
        $bucketCount = count($buckets);
        $hhhkCounts = array_fill(0, $bucketCount, 0);
        $externalCounts = array_fill(0, $bucketCount, 0);

        foreach ($orders as $order) {
            $effectiveAt = $order->planned_loading_at ?? $order->created_at;
            if ($effectiveAt === null) {
                continue;
            }

            foreach ($buckets as $idx => $bucket) {
                if ($effectiveAt->gte($bucket['start']) && $effectiveAt->lt($bucket['end'])) {
                    if ($order->type === OrderType::Hhhk) {
                        $hhhkCounts[$idx]++;
                    } elseif ($order->type === OrderType::External) {
                        $externalCounts[$idx]++;
                    }

                    break;
                }
            }
        }

        return [
            'datasets' => [
                $this->buildTrendLineDataset('Hàng không (HHHK)', $hhhkCounts, '#0284c7', 'rgba(2, 132, 199, 0.10)', true),
                $this->buildTrendLineDataset('Hàng ngoài', $externalCounts, '#10b981', 'rgba(16, 185, 129, 0.08)', true),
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
