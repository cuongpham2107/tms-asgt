<?php

namespace App\Filament\Widgets;

use App\Enums\CheckpointType;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TripStatus;
use App\Enums\VehicleOwnerType;
use App\Enums\VehicleType;
use App\Filament\Widgets\Concerns\BuildsShiftTrendBuckets;
use App\Filament\Widgets\Concerns\StylesDashboardChart;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use App\Models\Trip;
use App\Services\Shift\ShiftScheduleService;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Carbon\Carbon;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\ChartWidget\Concerns\HasFiltersForm;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * Biểu đồ 5 đường so sánh 5 chỉ số vận hành theo tuần / tháng / quý / năm (mốc ca 8h–8h+),
 * lọc được theo khách hàng, loại đơn, điểm đi, điểm đến. Các hệ số ÷1.000.000 và ÷10 theo yêu cầu để 5 đường chung một trục.
 */
class OperationsKpiTrendChartWidget extends ChartWidget
{
    use BuildsShiftTrendBuckets;
    use HasFiltersForm;
    use HasWidgetShield;
    use StylesDashboardChart;

    protected ?string $heading = 'So sánh 5 chỉ số vận hành';

    protected int|string|array $columnSpan = 'full';

    /** Truy vấn tới 3 năm dữ liệu nên không tự tải lại mỗi 5 giây như widget mặc định. */
    protected ?string $pollingInterval = null;

    private const REVENUE_DIVISOR = 1_000_000;

    private const KM_DIVISOR = 10;

    /** Số kỳ hiển thị và đơn vị Carbon cho mỗi chế độ báo cáo. */
    private const PERIODS = [
        'week' => ['label' => 'Theo tuần', 'count' => 12, 'unit' => 'week'],
        'month' => ['label' => 'Theo tháng', 'count' => 12, 'unit' => 'month'],
        'quarter' => ['label' => 'Theo quý', 'count' => 8, 'unit' => 'quarter'],
        'year' => ['label' => 'Theo năm', 'count' => 3, 'unit' => 'year'],
    ];

    /** @var list<float> */
    protected array $latestValues = [];

    public function getMaxHeight(): ?string
    {
        return '340px';
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('period')
                ->label('Kỳ báo cáo')
                ->options(collect(self::PERIODS)->map(fn (array $p): string => $p['label'])->all())
                ->default('month')
                ->selectablePlaceholder(false),
            Select::make('customer_id')
                ->label('Khách hàng')
                ->options(fn (): array => Customer::query()->orderBy('name')->pluck('name', 'id')->all())
                ->placeholder('Tất cả'),
            Select::make('order_type')
                ->label('Loại đơn')
                ->options(OrderType::class)
                ->placeholder('Tất cả'),
            Select::make('pickup_location_id')
                ->label('Điểm đi')
                ->options(fn (): array => Location::query()->orderBy('name')->pluck('name', 'id')->all())
                ->placeholder('Tất cả'),
            Select::make('delivery_location_id')
                ->label('Điểm đến')
                ->options(fn (): array => Location::query()->orderBy('name')->pluck('name', 'id')->all())
                ->placeholder('Tất cả'),
        ]);
    }

    public function getDescription(): string|Htmlable|null
    {
        $this->getCachedData();
        [$hours, $rentTrips, $revenue, $externalOrders, $km] = $this->latestValues + [0.0, 0.0, 0.0, 0.0, 0.0];
        $minutes = (int) round($hours * 60);

        $bits = [
            '① '.intdiv($minutes, 60).'h '.($minutes % 60).'p/chuyến HHHK',
            '② '.number_format($rentTrips, 1, ',', '.').' chuyến thuê/ngày',
            '③ '.number_format($revenue, 2, ',', '.').' tr.đ/chuyến HHHK',
            '④ '.number_format($externalOrders, 1, ',', '.').' đơn hàng ngoài/ngày',
            '⑤ '.number_format($km * self::KM_DIVISOR, 1, ',', '.').' km/chuyến xe nhà',
        ];

        return new HtmlString(
            '<div class="text-xs text-gray-600 dark:text-gray-300">Kỳ hiện tại: '.e(implode(' · ', $bits)).'</div>'
            .'<div class="mt-0.5 text-[11px] text-gray-400 dark:text-gray-500">'
            .'① Bắt đầu chuyến → giao xong điểm cuối (giờ) · ② Xe thuê thường + ANHK, không tính xe đặc biệt · '
            .'③ Cước HHHK ÷ chuyến HHHK ÷ 1.000.000 · ⑤ Tổng km xe nhà (có hàng + không hàng, gồm cả chạy rỗng) ÷ chuyến hàng xe nhà ÷ 10 · Không tính chuyến huỷ, chưa chạy</div>'
        );
    }

    protected function getData(): array
    {
        $buckets = $this->buildPeriodBuckets((string) ($this->filters['period'] ?? 'month'));
        $count = count($buckets);
        $windowStart = $buckets[0]['start'];
        $windowEnd = $buckets[$count - 1]['end'];

        $sums = array_fill_keys(['hhhk_minutes', 'hhhk_trips', 'hhhk_revenue', 'rent_trips', 'external_orders', 'company_km', 'company_trips'], array_fill(0, $count, 0.0));
        $trips = $this->queryTrips($windowStart, $windowEnd);
        $hhhkTripIds = $trips->where('has_hhhk', true)->pluck('id')->all();
        $operatingTimes = $this->queryOperatingTimes($hhhkTripIds);
        $revenueByTrip = $this->queryHhhkRevenue($hhhkTripIds);

        foreach ($trips as $trip) {
            $idx = $this->bucketIndex($buckets, $trip->started_at ?? $trip->completed_at ?? $trip->created_at);
            if ($idx === null) {
                continue;
            }

            $ownerType = $trip->getAttribute('owner_type');

            // Chuyến chạy rỗng chỉ góp km vào chỉ số ⑤ (km xe nhà), không tính là một chuyến hàng.
            if ($trip->is_empty_run) {
                if ($ownerType === VehicleOwnerType::Company->value) {
                    $sums['company_km'][$idx] += max(0.0, (float) $trip->total_km);
                }

                continue;
            }

            if ($trip->has_hhhk) {
                $sums['hhhk_trips'][$idx]++;
                $sums['hhhk_minutes'][$idx] += $operatingTimes[$trip->id] ?? 0.0;
                $sums['hhhk_revenue'][$idx] += $revenueByTrip[$trip->id] ?? 0.0;
            }

            if ($ownerType === VehicleOwnerType::Rent->value
                && in_array($trip->getAttribute('rented_vehicle_type'), [VehicleType::Normal->value, VehicleType::AviationSecurity->value], true)) {
                $sums['rent_trips'][$idx]++;
            } elseif ($ownerType === VehicleOwnerType::Company->value && $trip->total_km !== null) {
                $sums['company_trips'][$idx]++;
                $sums['company_km'][$idx] += max(0.0, (float) $trip->total_km);
            }
        }

        foreach ($this->queryExternalOrders($windowStart, $windowEnd) as $order) {
            $idx = $this->bucketIndex($buckets, $order->planned_loading_at ?? $order->created_at);
            if ($idx !== null) {
                $sums['external_orders'][$idx]++;
            }
        }

        $ratio = static fn (float $a, float $b, float $divisor = 1.0): float => $b > 0 ? round($a / $b / $divisor, 2) : 0.0;
        $series = array_fill(0, 5, []);
        foreach ($buckets as $i => $bucket) {
            $days = $this->elapsedDays($bucket['start'], $bucket['end']);
            // TG khai thác: hệ số 1/60 để đổi phút sang giờ.
            $series[0][] = $ratio($sums['hhhk_minutes'][$i], $sums['hhhk_trips'][$i], 60.0);
            $series[1][] = $ratio($sums['rent_trips'][$i], $days);
            $series[2][] = $ratio($sums['hhhk_revenue'][$i], $sums['hhhk_trips'][$i], self::REVENUE_DIVISOR);
            $series[3][] = $ratio($sums['external_orders'][$i], $days);
            $series[4][] = $ratio($sums['company_km'][$i], $sums['company_trips'][$i], self::KM_DIVISOR);
        }

        $this->latestValues = array_map(static fn (array $s): float => (float) end($s), $series);

        return [
            'datasets' => [
                $this->buildTrendLineDataset('① TG bình quân/chuyến HHHK (giờ)', $series[0], '#6366f1', 'rgba(99, 102, 241, 0.06)', false),
                $this->buildTrendLineDataset('② Chuyến xe thuê/ngày', $series[1], '#f97316', 'rgba(249, 115, 22, 0.06)', false),
                $this->buildTrendLineDataset('③ Sản lượng HHHK/chuyến (triệu đ)', $series[2], '#0284c7', 'rgba(2, 132, 199, 0.06)', false),
                $this->buildTrendLineDataset('④ Đơn hàng ngoài/ngày', $series[3], '#10b981', 'rgba(16, 185, 129, 0.06)', false),
                $this->buildTrendLineDataset('⑤ Km xe nhà/chuyến ÷10', $series[4], '#e11d48', 'rgba(225, 29, 72, 0.06)', false),
            ],
            'labels' => array_column($buckets, 'label'),
        ];
    }

    /**
     * @return list<array{label: string, start: Carbon, end: Carbon}>
     */
    private function buildPeriodBuckets(string $period): array
    {
        $config = self::PERIODS[$period] ?? self::PERIODS['month'];
        $unit = $config['unit'];
        $current = Carbon::parse(ShiftScheduleService::getShiftWindow()[0])->startOf($unit)->setTime(8, 0);

        $buckets = [];
        for ($i = $config['count'] - 1; $i >= 0; $i--) {
            $start = $current->copy()->subUnit($unit, $i);
            $buckets[] = [
                'label' => match ($unit) {
                    'week' => sprintf('T%02d (%s)', $start->isoWeek(), $start->format('d/m')),
                    'month' => 'T'.$start->format('m/Y'),
                    'quarter' => 'Q'.$start->quarter.'/'.$start->year,
                    default => (string) $start->year,
                },
                'start' => $start,
                'end' => $start->copy()->addUnit($unit),
            ];
        }

        return $buckets;
    }

    /**
     * @param  list<array{label: string, start: Carbon, end: Carbon}>  $buckets
     */
    private function bucketIndex(array $buckets, mixed $at): ?int
    {
        if ($at === null) {
            return null;
        }

        $at = Carbon::parse($at);
        foreach ($buckets as $idx => $bucket) {
            if ($at->gte($bucket['start']) && $at->lt($bucket['end'])) {
                return $idx;
            }
        }

        return null;
    }

    /** Số ngày đã trôi qua của kỳ (kỳ hiện tại chỉ tính đến hôm nay) để lấy bình quân/ngày. */
    private function elapsedDays(Carbon $start, Carbon $end): float
    {
        $until = now()->lt($end) ? now() : $end;

        return max(1.0, ceil($start->diffInHours($until) / 24));
    }

    private function applyOrderFilters(Builder $query): Builder
    {
        $filters = $this->filters ?? [];

        return $query
            ->when($filters['customer_id'] ?? null, fn (Builder $q, $id) => $q->where('orders.customer_id', $id))
            ->when($filters['order_type'] ?? null, fn (Builder $q, $type) => $q->where('orders.type', $type instanceof OrderType ? $type->value : $type))
            ->when($filters['pickup_location_id'] ?? null, fn (Builder $q, $id) => $q->where('orders.pickup_location_id', $id))
            ->when($filters['delivery_location_id'] ?? null, fn (Builder $q, $id) => $q->whereHas('deliveryPoints', fn (Builder $dp) => $dp->where('location_id', $id)));
    }

    private function hasOrderFilters(): bool
    {
        return collect(['customer_id', 'order_type', 'pickup_location_id', 'delivery_location_id'])
            ->contains(fn (string $key): bool => filled($this->filters[$key] ?? null));
    }

    /**
     * @return Collection<int, Trip>
     */
    private function queryTrips(Carbon $windowStart, Carbon $windowEnd): Collection
    {
        return Trip::query()
            ->leftJoin('vehicles', 'vehicles.id', '=', 'trips.vehicle_id')
            ->whereNotIn('trips.status', [TripStatus::Pending->value, TripStatus::Cancelled->value])
            ->where(function (Builder $q) use ($windowStart, $windowEnd): void {
                $q->where(fn (Builder $sq) => $sq->where('trips.started_at', '>=', $windowStart)->where('trips.started_at', '<', $windowEnd))
                    ->orWhere(fn (Builder $sq) => $sq->whereNull('trips.started_at')->where('trips.completed_at', '>=', $windowStart)->where('trips.completed_at', '<', $windowEnd))
                    ->orWhere(fn (Builder $sq) => $sq->whereNull('trips.started_at')->whereNull('trips.completed_at')->where('trips.created_at', '>=', $windowStart)->where('trips.created_at', '<', $windowEnd));
            })
            ->when($this->hasOrderFilters(), fn (Builder $q) => $q->whereHas('orders', fn (Builder $oq) => $this->applyOrderFilters($oq)))
            ->select([
                'trips.id',
                'trips.started_at',
                'trips.completed_at',
                'trips.created_at',
                'trips.total_km',
                'trips.is_empty_run',
                'vehicles.type as owner_type',
                'vehicles.vehicle_type as rented_vehicle_type',
            ])
            ->withExists(['orders as has_hhhk' => fn (Builder $oq) => $this->applyOrderFilters($oq->where('orders.type', OrderType::Hhhk->value))])
            ->get();
    }

    /**
     * Phút từ lúc bắt đầu chuyến đến lúc giao xong điểm cuối (mốc Hoàn thành muộn nhất).
     *
     * @param  list<int>  $tripIds
     * @return array<int, float>
     */
    private function queryOperatingTimes(array $tripIds): array
    {
        $started = CheckpointType::Started->value;
        $completed = CheckpointType::Completed->value;
        $result = [];

        foreach (array_chunk($tripIds, 5000) as $chunk) {
            DB::table('trips')
                ->leftJoin('trip_checkpoints', 'trip_checkpoints.trip_id', '=', 'trips.id')
                ->whereIn('trips.id', $chunk)
                ->groupBy('trips.id', 'trips.started_at')
                ->selectRaw(
                    'trips.id, COALESCE(MIN(CASE WHEN trip_checkpoints.checkpoint_type = ? THEN COALESCE(trip_checkpoints.adjusted_at, trip_checkpoints.occurred_at) END), trips.started_at) as began_at, '
                    .'MAX(CASE WHEN trip_checkpoints.checkpoint_type = ? THEN COALESCE(trip_checkpoints.adjusted_at, trip_checkpoints.occurred_at) END) as finished_at',
                    [$started, $completed]
                )
                ->get()
                ->each(function (object $row) use (&$result): void {
                    if ($row->began_at === null || $row->finished_at === null) {
                        return;
                    }
                    $result[(int) $row->id] = max(0.0, (float) Carbon::parse($row->began_at)->diffInMinutes(Carbon::parse($row->finished_at)));
                });
        }

        return $result;
    }

    /**
     * @param  list<int>  $tripIds
     * @return array<int, float>
     */
    private function queryHhhkRevenue(array $tripIds): array
    {
        $result = [];

        foreach (array_chunk($tripIds, 5000) as $chunk) {
            $this->applyOrderFilters(Order::query())
                ->join('order_charges', 'order_charges.order_id', '=', 'orders.id')
                ->where('orders.type', OrderType::Hhhk->value)
                ->where('orders.status', '!=', OrderStatus::Cancelled->value)
                ->whereIn('orders.trip_id', $chunk)
                ->groupBy('orders.trip_id')
                ->selectRaw('orders.trip_id, SUM(order_charges.total) as revenue')
                ->toBase()
                ->get()
                ->each(function (object $row) use (&$result): void {
                    $result[(int) $row->trip_id] = (float) $row->revenue;
                });
        }

        return $result;
    }

    /**
     * @return Collection<int, Order>
     */
    private function queryExternalOrders(Carbon $windowStart, Carbon $windowEnd): Collection
    {
        return $this->applyOrderFilters(Order::query())
            ->where('orders.type', OrderType::External->value)
            ->whereNotIn('orders.status', [OrderStatus::Draft->value, OrderStatus::Cancelled->value])
            ->where(function (Builder $q) use ($windowStart, $windowEnd): void {
                $q->where(fn (Builder $sq) => $sq->where('orders.planned_loading_at', '>=', $windowStart)->where('orders.planned_loading_at', '<', $windowEnd))
                    ->orWhere(fn (Builder $sq) => $sq->whereNull('orders.planned_loading_at')->where('orders.created_at', '>=', $windowStart)->where('orders.created_at', '<', $windowEnd));
            })
            ->get(['orders.planned_loading_at', 'orders.created_at']);
    }

    protected function getOptions(): array
    {
        return $this->dashboardChartOptions([
            'plugins' => ['tooltip' => ['mode' => 'index', 'intersect' => false]],
            'interaction' => ['mode' => 'index', 'intersect' => false],
            'scales' => ['y' => ['ticks' => ['precision' => 1]]],
        ]);
    }

    protected function getType(): string
    {
        return 'line';
    }
}
