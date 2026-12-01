<?php

namespace App\Filament\Widgets;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Filament\Widgets\Concerns\StylesDashboardChart;
use App\Models\OrderCharge;
use App\Services\Shift\ShiftScheduleService;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Carbon\Carbon;
use Filament\Widgets\ChartWidget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\HtmlString;

/**
 * So sánh tiền cước Hàng ngoài theo tháng (1T, 3T, 6T, 1 năm hoặc so sánh 2 năm gần nhất).
 */
class ExternalRevenueChartWidget extends ChartWidget
{
    use HasWidgetShield;
    use StylesDashboardChart;

    protected ?string $heading = 'So sánh cước Hàng ngoài theo tháng';

    protected int|string|array $columnSpan = 'full';

    public ?string $filter = '3months';

    /** @var array{mode: string, current_total: float, previous_total: float, window_total: float, order_count: int, prev_year: int, curr_year: int, prev_year_total: float, curr_year_total: float} */
    protected array $revenueMeta = [
        'mode' => '3months',
        'current_total' => 0.0,
        'previous_total' => 0.0,
        'window_total' => 0.0,
        'order_count' => 0,
        'prev_year' => 0,
        'curr_year' => 0,
        'prev_year_total' => 0.0,
        'curr_year_total' => 0.0,
    ];

    protected function getFilters(): ?array
    {
        return [
            '1month' => '1 tháng gần nhất',
            '3months' => '3 tháng gần nhất',
            '6months' => '6 tháng gần nhất',
            '1year' => '1 năm gần nhất',
            'compare_2years' => 'So sánh 2 năm gần nhất',
        ];
    }

    /**
     * Tổng hợp tiền cước Hàng ngoài trong kỳ kèm chênh lệch so với tháng liền trước hoặc năm trước.
     */
    public function getDescription(): string|Htmlable|null
    {
        $this->getCachedData();

        $meta = $this->revenueMeta;
        $fmtMoney = static fn (float $value): string => number_format($value, 0, ',', '.').' đ';

        if ($meta['mode'] === 'compare_2years') {
            $currYear = $meta['curr_year'];
            $prevYear = $meta['prev_year'];
            $currTotal = $meta['curr_year_total'];
            $prevTotal = $meta['prev_year_total'];
            $delta = round($currTotal - $prevTotal, 0);

            $deltaClass = $delta > 0 ? 'text-emerald-600' : ($delta < 0 ? 'text-rose-600' : 'text-gray-400');
            $pctSuffix = $prevTotal > 0 ? ' ('.($delta >= 0 ? '+' : '-').number_format(abs($delta) / $prevTotal * 100, 1, ',', '.').'%)' : '';
            $deltaText = $delta == 0.0
                ? '±0 đ'
                : ($delta > 0 ? '+' : '-').$fmtMoney(abs($delta)).$pctSuffix;

            return new HtmlString(
                '<div>'
                .'<span class="mr-3 inline-flex items-baseline gap-1">'
                .'<span class="size-2 self-center rounded-full" style="background: #0284c7"></span>'
                .'Năm '.$currYear.' <b class="text-sm font-bold tabular-nums text-gray-950 dark:text-white">'.$fmtMoney($currTotal).'</b>'
                .'</span>'
                .'<span class="mr-3 inline-flex items-baseline gap-1">'
                .'<span class="size-2 self-center rounded-full" style="background: #94a3b8"></span>'
                .'Năm '.$prevYear.' <b class="text-sm font-bold tabular-nums text-gray-950 dark:text-white">'.$fmtMoney($prevTotal).'</b>'
                .'</span>'
                .'<span class="mr-3 inline-flex items-baseline gap-1 text-xs tabular-nums '.$deltaClass.'" title="Chênh lệch năm '.$currYear.' so với '.$prevYear.'">'.$deltaText.'</span>'
                .'<span class="inline-flex items-baseline gap-1 text-xs text-gray-500 dark:text-gray-400">· '.number_format($meta['order_count'], 0, ',', '.').' đơn có cước</span>'
                .'</div>'
                .'<div class="mt-0.5 text-[11px] text-gray-400 dark:text-gray-500">Tính tổng cước (order_charges.total) các đơn Hàng ngoài không huỷ theo tháng ca 8h–8h+</div>'
            );
        }

        $current = $meta['current_total'];
        $previous = $meta['previous_total'];
        $delta = round($current - $previous, 0);
        $deltaClass = $delta > 0 ? 'text-emerald-600' : ($delta < 0 ? 'text-rose-600' : 'text-gray-400');
        $pctSuffix = $previous > 0 ? ' ('.($delta >= 0 ? '+' : '-').number_format(abs($delta) / $previous * 100, 1, ',', '.').'%)' : '';
        $deltaText = $delta == 0.0
            ? '±0 đ'
            : ($delta > 0 ? '+' : '-').$fmtMoney(abs($delta)).$pctSuffix;

        $extraParts = [];
        if ($meta['mode'] !== '1month') {
            $extraParts[] = 'Tổng kỳ: '.$fmtMoney($meta['window_total']);
        }
        $extraParts[] = number_format($meta['order_count'], 0, ',', '.').' đơn có cước';

        return new HtmlString(
            '<div>'
            .'<span class="mr-3 inline-flex items-baseline gap-1" title="So với tháng trước">'
            .'<span class="size-2 self-center rounded-full" style="background: #0284c7"></span>'
            .'Tháng này <b class="text-sm font-bold tabular-nums text-gray-950 dark:text-white">'.$fmtMoney($current).'</b>'
            .'<span class="text-xs tabular-nums '.$deltaClass.'">'.$deltaText.'</span>'
            .'</span>'
            .'<span class="inline-flex items-baseline gap-1 text-xs text-gray-500 dark:text-gray-400">· '.e(implode(' · ', $extraParts)).'</span>'
            .'</div>'
            .'<div class="mt-0.5 text-[11px] text-gray-400 dark:text-gray-500">Tính tổng cước (order_charges.total) các đơn Hàng ngoài không huỷ theo tháng ca 8h–8h+</div>'
        );
    }

    protected function getData(): array
    {
        $shiftNow = ShiftScheduleService::getShiftWindow()[0];
        $activeFilter = $this->filter ?: '3months';

        if ($activeFilter === 'compare_2years') {
            $currYear = (int) $shiftNow->year;
            $prevYear = $currYear - 1;

            $prevYearBuckets = $this->buildYearMonthBuckets($prevYear);
            $currYearBuckets = $this->buildYearMonthBuckets($currYear);

            $charges = $this->queryExternalCharges($prevYearBuckets[0]['start'], $currYearBuckets[11]['end']);

            $prevYearData = array_fill(0, 12, 0.0);
            $currYearData = array_fill(0, 12, 0.0);
            $orderCount = 0;

            foreach ($charges as $row) {
                $effectiveAt = $this->resolveEffectiveDate($row);
                if ($effectiveAt === null) {
                    continue;
                }

                $amount = max(0.0, (float) ($row->total ?? 0.0));
                $matched = false;

                foreach ($currYearBuckets as $idx => $bucket) {
                    if ($effectiveAt->gte($bucket['start']) && $effectiveAt->lt($bucket['end'])) {
                        $currYearData[$idx] += $amount;
                        $matched = true;
                        break;
                    }
                }

                if (! $matched) {
                    foreach ($prevYearBuckets as $idx => $bucket) {
                        if ($effectiveAt->gte($bucket['start']) && $effectiveAt->lt($bucket['end'])) {
                            $prevYearData[$idx] += $amount;
                            $matched = true;
                            break;
                        }
                    }
                }

                if ($matched) {
                    $orderCount++;
                }
            }

            $roundAll = static fn (array $items): array => array_map(static fn (float $v): float => round($v, 0), $items);
            $prevYearRounded = $roundAll($prevYearData);
            $currYearRounded = $roundAll($currYearData);

            $this->revenueMeta = [
                'mode' => 'compare_2years',
                'current_total' => (float) array_sum($currYearRounded),
                'previous_total' => (float) array_sum($prevYearRounded),
                'window_total' => (float) (array_sum($currYearRounded) + array_sum($prevYearRounded)),
                'order_count' => $orderCount,
                'prev_year' => $prevYear,
                'curr_year' => $currYear,
                'prev_year_total' => (float) array_sum($prevYearRounded),
                'curr_year_total' => (float) array_sum($currYearRounded),
            ];

            $labels = array_map(static fn (int $m): string => sprintf('T%02d', $m), range(1, 12));

            return [
                'datasets' => [
                    [
                        'label' => 'Năm '.$prevYear,
                        'data' => $prevYearRounded,
                        'backgroundColor' => 'rgba(148, 163, 184, 0.75)',
                        'borderColor' => '#94a3b8',
                        'borderWidth' => 1,
                        'borderRadius' => 4,
                        'maxBarThickness' => 28,
                    ],
                    [
                        'label' => 'Năm '.$currYear,
                        'data' => $currYearRounded,
                        'backgroundColor' => 'rgba(14, 165, 233, 0.85)',
                        'borderColor' => '#0284c7',
                        'borderWidth' => 1,
                        'borderRadius' => 4,
                        'maxBarThickness' => 28,
                    ],
                ],
                'labels' => $labels,
            ];
        }

        if ($activeFilter === '1month') {
            $currentMonthStart = $shiftNow->copy()->startOfMonth()->setTime(8, 0, 0);
            $previousMonthStart = $currentMonthStart->copy()->subMonthNoOverflow();
            $daysInMonth = $shiftNow->daysInMonth;

            $buckets = [];
            for ($day = 0; $day < $daysInMonth; $day++) {
                $date = $currentMonthStart->copy()->addDays($day);
                $buckets[] = [
                    'label' => $date->format('d/m'),
                    'start' => $date,
                    'end' => $date->copy()->addDay(),
                ];
            }

            $monthEnd = $buckets[$daysInMonth - 1]['end'];
            $charges = $this->queryExternalCharges($previousMonthStart, $monthEnd);

            $dayData = array_fill(0, $daysInMonth, 0.0);
            $currentMonthTotal = 0.0;
            $previousMonthTotal = 0.0;
            $orderCount = 0;

            foreach ($charges as $row) {
                $effectiveAt = $this->resolveEffectiveDate($row);
                if ($effectiveAt === null) {
                    continue;
                }

                $amount = max(0.0, (float) ($row->total ?? 0.0));

                if ($effectiveAt->gte($previousMonthStart) && $effectiveAt->lt($currentMonthStart)) {
                    $previousMonthTotal += $amount;

                    continue;
                }

                foreach ($buckets as $idx => $bucket) {
                    if ($effectiveAt->gte($bucket['start']) && $effectiveAt->lt($bucket['end'])) {
                        $dayData[$idx] += $amount;
                        $currentMonthTotal += $amount;
                        $orderCount++;
                        break;
                    }
                }
            }

            $roundedDays = array_map(static fn (float $v): float => round($v, 0), $dayData);
            $currentMonthTotal = round($currentMonthTotal, 0);
            $previousMonthTotal = round($previousMonthTotal, 0);

            $this->revenueMeta = [
                'mode' => '1month',
                'current_total' => $currentMonthTotal,
                'previous_total' => $previousMonthTotal,
                'window_total' => $currentMonthTotal,
                'order_count' => $orderCount,
                'prev_year' => 0,
                'curr_year' => 0,
                'prev_year_total' => 0.0,
                'curr_year_total' => 0.0,
            ];

            return [
                'datasets' => [
                    [
                        'label' => 'Cước Hàng ngoài (VNĐ)',
                        'data' => $roundedDays,
                        'backgroundColor' => 'rgba(14, 165, 233, 0.85)',
                        'borderColor' => '#0284c7',
                        'borderWidth' => 1,
                        'borderRadius' => 4,
                        'maxBarThickness' => 24,
                    ],
                ],
                'labels' => array_column($buckets, 'label'),
            ];
        }

        $monthCount = match ($activeFilter) {
            '6months' => 6,
            '1year' => 12,
            default => 3,
        };

        $currentMonthStart = $shiftNow->copy()->startOfMonth()->setTime(8, 0, 0);
        $buckets = [];
        for ($i = $monthCount - 1; $i >= 0; $i--) {
            $start = $currentMonthStart->copy()->subMonthsNoOverflow($i);
            $buckets[] = [
                'label' => 'T'.$start->format('m/Y'),
                'start' => $start,
                'end' => $start->copy()->addMonthNoOverflow(),
            ];
        }

        $charges = $this->queryExternalCharges($buckets[0]['start'], $buckets[$monthCount - 1]['end']);
        $monthData = array_fill(0, $monthCount, 0.0);
        $orderCount = 0;

        foreach ($charges as $row) {
            $effectiveAt = $this->resolveEffectiveDate($row);
            if ($effectiveAt === null) {
                continue;
            }

            $amount = max(0.0, (float) ($row->total ?? 0.0));

            foreach ($buckets as $idx => $bucket) {
                if ($effectiveAt->gte($bucket['start']) && $effectiveAt->lt($bucket['end'])) {
                    $monthData[$idx] += $amount;
                    $orderCount++;
                    break;
                }
            }
        }

        $roundedMonths = array_map(static fn (float $v): float => round($v, 0), $monthData);
        $currentTotal = $monthCount > 0 ? (float) $roundedMonths[$monthCount - 1] : 0.0;
        $previousTotal = $monthCount > 1 ? (float) $roundedMonths[$monthCount - 2] : 0.0;

        $this->revenueMeta = [
            'mode' => $activeFilter,
            'current_total' => $currentTotal,
            'previous_total' => $previousTotal,
            'window_total' => (float) array_sum($roundedMonths),
            'order_count' => $orderCount,
            'prev_year' => 0,
            'curr_year' => 0,
            'prev_year_total' => 0.0,
            'curr_year_total' => 0.0,
        ];

        return [
            'datasets' => [
                [
                    'label' => 'Cước Hàng ngoài (VNĐ)',
                    'data' => $roundedMonths,
                    'backgroundColor' => 'rgba(14, 165, 233, 0.85)',
                    'borderColor' => '#0284c7',
                    'borderWidth' => 1,
                    'borderRadius' => 6,
                    'maxBarThickness' => 48,
                ],
            ],
            'labels' => array_column($buckets, 'label'),
        ];
    }

    /**
     * @return list<array{start: Carbon, end: Carbon}>
     */
    private function buildYearMonthBuckets(int $year): array
    {
        $buckets = [];
        for ($month = 1; $month <= 12; $month++) {
            $start = Carbon::create($year, $month, 1, 8, 0, 0);
            $buckets[] = [
                'start' => $start,
                'end' => $start->copy()->addMonthNoOverflow(),
            ];
        }

        return $buckets;
    }

    /**
     * @return Collection<int, OrderCharge>
     */
    private function queryExternalCharges(Carbon $windowStart, Carbon $windowEnd): Collection
    {
        return OrderCharge::query()
            ->join('orders', 'orders.id', '=', 'order_charges.order_id')
            ->where('orders.type', OrderType::External->value)
            ->where('orders.status', '!=', OrderStatus::Cancelled->value)
            ->where(function (Builder $q) use ($windowStart, $windowEnd): void {
                $q->where(fn (Builder $sq) => $sq->where('orders.planned_loading_at', '>=', $windowStart)->where('orders.planned_loading_at', '<', $windowEnd))
                    ->orWhere(fn (Builder $sq) => $sq->whereNull('orders.planned_loading_at')->where('orders.created_at', '>=', $windowStart)->where('orders.created_at', '<', $windowEnd));
            })
            ->get(['order_charges.total', 'orders.planned_loading_at', 'orders.created_at']);
    }

    private function resolveEffectiveDate(OrderCharge $row): ?Carbon
    {
        $raw = $row->getAttribute('planned_loading_at') ?? $row->getAttribute('created_at');

        return $raw !== null ? Carbon::parse((string) $raw) : null;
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
        return 'bar';
    }
}
