<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Enums\OrderStatus;
use App\Filament\Forms\Components\OrderDateRangePicker;
use App\Filament\Forms\Components\PillFilter;
use App\Filament\Resources\Orders\Actions\CreateBulkOrdersAction;
use App\Filament\Resources\Orders\Actions\CreateOrderHHHKAction;
use App\Filament\Resources\Orders\Actions\CreateOrderHNAction;
use App\Filament\Resources\Orders\Actions\ExportOrdersExcelAction;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Trips\Actions\CreateBdscTripAction;
use App\Models\Area;
use App\Models\Order;
use App\Models\User;
use App\Services\Export\TripExcelBatchExportService;
use App\Services\Export\TripExcelExportService;
use App\Services\Shift\ShiftScheduleService;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    protected string $view = 'filament.resources.orders.pages.list-orders';

    #[Url]
    public ?string $activeOrderTypeFilter = 'HHHK';

    #[Url]
    public ?string $activeStatusFilter = 'all';

    #[Url]
    public ?string $activePlaceFilter = 'all';

    #[Url]
    public ?string $orderSearch = null;

    #[Url]
    public bool $showMineOnly = true;

    #[Url]
    public ?string $startDate = null;

    /**
     * Catch layer clicks from the map widget inside the column-action modal.
     * The action uses `<x-filament-leaflet::map widget>` which dispatches
     * Livewire calls that would otherwise throw MethodNotFoundException.
     */
    public function handleLayerClick(string $layerId): void {}

    public function handleMapClick(float $latitude, float $longitude): void {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handleLayerUpdated(string $layerId, array $data): void {}

    #[Url]
    public ?string $endDate = null;

    public ?array $dateRange = null;

    /**
     * @var array<string, string>
     */
    public array $orderPlaceFilters = [];

    /**
     * @var array<string, array{label: string, color: string}>
     */
    public array $orderTypeFilters = [
        'HHHK' => [
            'label' => 'Hàng hóa hàng không',
            'color' => 'bg-blue-600',
        ],
        'external' => [
            'label' => 'Hàng ngoài',
            'color' => 'bg-amber-500',
        ],
        'all' => [
            'label' => 'Tất cả',
            'color' => 'bg-blue-600',
        ],
    ];

    /**
     * @var array<string, array{label: string, color: string}>
     */
    public array $orderStatusFilters = [
        'all' => [
            'label' => 'Tất cả trạng thái',
            'color' => 'bg-blue-600',
        ],
        'draft' => [
            'label' => 'Nháp',
            'color' => 'bg-gray-400',
        ],
        'sent' => [
            'label' => 'Đã gửi',
            'color' => 'bg-sky-500',
        ],
        'in_transit' => [
            'label' => 'Đang vận chuyển',
            'color' => 'bg-amber-500',
        ],
        'driver_swap' => [
            'label' => 'Đảo lái',
            'color' => 'bg-red-600',
        ],
        'completed' => [
            'label' => 'Hoàn thành',
            'color' => 'bg-emerald-500',
        ],
        'cancelled' => [
            'label' => 'Hủy',
            'color' => 'bg-red-500',
        ],
    ];

    public function mount(): void
    {
        if (blank($this->startDate) && blank($this->endDate)) {
            $shiftNow = ShiftScheduleService::getShiftWindow()[0];
            $this->startDate = $shiftNow->copy()->startOfMonth()->toDateString();
            $this->endDate = $shiftNow->copy()->endOfMonth()->toDateString();
        }

        $this->dateRange = [
            'start' => $this->startDate,
            'end' => $this->endDate,
        ];

        parent::mount();

        $this->orderPlaceFilters = Area::query()
            ->where('is_active', true)
            ->orderBy('sort_order', 'asc')
            ->pluck('code', 'code')
            ->map(fn (string $code): string => $code === 'PROVINCE' ? 'Điểm khác' : $code)
            ->toArray();
    }

    protected function getHeaderActions(): array
    {
        return [
            ExportOrdersExcelAction::make(),
            //  HHHK hoặc Hàng ngoài
            CreateOrderHHHKAction::make(),
            CreateOrderHNAction::make(),
            CreateBulkOrdersAction::make(),
            CreateBdscTripAction::make(),
        ];
    }

    public function exportExcel(?TripExcelExportService $exportService = null, array $data = []): ?StreamedResponse
    {
        $exportService ??= app(TripExcelExportService::class);
        $query = empty($data) ? $this->getTableQuery() : $this->getExportOrdersQuery($data);

        /** @var TripExcelBatchExportService $batchExportService */
        $batchExportService = app(TripExcelBatchExportService::class);
        $user = Auth::user();

        if ($user instanceof User) {
            $orderIds = (clone $query)
                ->setEagerLoads([])
                ->pluck('orders.id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            if ($batchExportService->shouldQueue(count($orderIds))) {
                $filename = 'Tong-hop-don-hang-'.now()->format('Ymd-His').'.xlsx';
                $batchExportService->dispatchForOrders($user, $orderIds, $filename);
                $batchExportService->notifyQueued(count($orderIds), 'đơn hàng');

                return null;
            }
        }

        return $exportService->exportFromOrders($query);
    }

    public function getExportOrdersQuery(array $data): Builder
    {
        $status = $data['status'] ?? 'all';
        $orderType = $data['order_type'] ?? 'all';
        $place = $data['place'] ?? 'all';
        $showMineOnly = (bool) ($data['show_mine_only'] ?? false);
        $search = trim((string) ($data['search'] ?? ''));
        $dateFrom = $data['date_from'] ?? null;
        $dateTo = $data['date_to'] ?? null;
        $customerId = $data['customer_id'] ?? null;

        /** @var Builder $query */
        $query = OrderResource::getEloquentQuery()
            ->leftJoin('areas', 'orders.area_id', '=', 'areas.id')
            ->select('orders.*')
            ->with([
                'customer',
                'deliveryPoints.location',
                'area',
                'pickupLocation',
                'trip.vehicle',
                'trip.driver',
            ])
            ->when($showMineOnly, fn (Builder $query): Builder => $query->where('orders.created_by', Auth::id()))
            ->when(
                $orderType !== 'all',
                fn (Builder $query): Builder => $query->where('orders.type', $orderType),
            )
            ->when(
                $status === 'active',
                fn (Builder $query): Builder => $query->whereNotIn('orders.status', [OrderStatus::Completed->value, OrderStatus::Cancelled->value]),
            )
            ->when(
                $status !== 'all' && $status !== 'active',
                fn (Builder $query): Builder => $query->whereIn('orders.status', $this->resolveStatusValues($status)),
            )
            ->when(
                $place !== 'all',
                fn (Builder $query): Builder => $query->whereHas(
                    'area',
                    fn (Builder $categoryQuery): Builder => $categoryQuery->where('code', $place),
                ),
            )
            ->when(
                filled($customerId),
                fn (Builder $query): Builder => $query->where('orders.customer_id', $customerId),
            )
            ->when(filled($dateFrom) || filled($dateTo), fn (Builder $query): Builder => $this->applyDateRangeFilter($query, $dateFrom, $dateTo))
            ->when(filled($search), fn (Builder $query): Builder => $this->applyOrderSearchFilter($query, (string) $search, qualifyOrders: true))
            ->orderBy('orders.planned_loading_at', 'desc')
            ->orderBy('orders.created_at', 'desc');

        return $query;
    }

    public function getHeaderWidgetsColumns(): int|array
    {
        return 4;
    }

    public function filterOrderType(string $type): void
    {
        $this->activeOrderTypeFilter = $type;

        $this->resetPage();
    }

    public function filterStatus(string $status): void
    {
        $this->activeStatusFilter = $status;

        $this->resetPage();
    }

    public function filterPlace(string $place): void
    {
        $this->activePlaceFilter = $place;

        $this->resetPage();
    }

    protected function getForms(): array
    {
        return [
            'searchForm',
            'dateRangeForm',
            'filtersForm',
        ];
    }

    public function searchForm(Schema $form): Schema
    {
        return $form
            ->components([
                TextInput::make('orderSearch')
                    ->hiddenLabel()
                    ->placeholder('Tìm mã đơn, khách hàng, hàng hóa, biển số, lái xe...')
                    ->prefixIcon('heroicon-m-magnifying-glass')
                    ->extraInputAttributes(['type' => 'search'])
                    ->live(debounce: 400),
            ]);
    }

    public function dateRangeForm(Schema $form): Schema
    {
        return $form
            ->components([
                OrderDateRangePicker::make()
                    ->syncWithProperties('startDate', 'endDate'),
            ]);
    }

    public function filtersForm(Schema $form): Schema
    {
        return $form
            ->components([
                PillFilter::make('activeOrderTypeFilter')
                    // ->labelPrefix('Loại đơn')
                    ->options($this->orderTypeFilters)
                    ->countCallback(fn ($key) => $this->getOrderTypeCount($key))
                    ->activeValue(fn ($livewire) => $livewire->activeOrderTypeFilter)
                    ->clickAction('filterOrderType'),

                PillFilter::make('activeStatusFilter')
                    // ->labelPrefix('Trạng thái')
                    ->options($this->orderStatusFilters)
                    ->countCallback(fn ($key) => $this->getOrderStatusCount($key))
                    ->activeValue(fn ($livewire) => $livewire->activeStatusFilter)
                    ->clickAction('filterStatus'),

                PillFilter::make('activePlaceFilter')
                    // ->labelPrefix('Khu vực')
                    ->options(fn (): array => ['all' => 'Tất cả'] + $this->orderPlaceFilters)
                    ->countCallback(fn ($key) => $this->getOrderPlaceCount($key))
                    ->activeValue(fn ($livewire) => $livewire->activePlaceFilter)
                    ->clickAction('filterPlace'),
            ]);
    }

    public function updatedOrderSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStartDate(): void
    {
        $this->resetPage();
    }

    public function updatedEndDate(): void
    {
        $this->resetPage();
    }

    /**
     * @var array<string, mixed>
     */
    protected array $memoizedCounts = [];

    protected function getMemoized(string $group, callable $callback): mixed
    {
        $key = $group.':'.md5(json_encode([
            $this->activeOrderTypeFilter,
            $this->activeStatusFilter,
            $this->activePlaceFilter,
            $this->startDate,
            $this->endDate,
            $this->showMineOnly,
        ]));

        return $this->memoizedCounts[$key] ??= $callback();
    }

    /**
     * Base query with cross-filters for a specific pill type.
     * Includes all active filters EXCEPT the one being counted.
     *
     * @param  array<int, string>  $excludeFilters  e.g. ['type'], ['status'], ['place']
     */
    private function crossFilteredQuery(array $excludeFilters = []): Builder
    {
        return Order::query()
            ->when(
                ! in_array('status', $excludeFilters) && $this->activeStatusFilter === 'all',
                fn (Builder $q): Builder => $q
                    ->whereNotIn('orders.status', [OrderStatus::Completed->value, OrderStatus::Cancelled->value]),
            )
            ->when(
                ! in_array('type', $excludeFilters) && $this->activeOrderTypeFilter !== 'all',
                fn (Builder $q): Builder => $q->where('orders.type', $this->activeOrderTypeFilter),
            )
            ->when(
                ! in_array('status', $excludeFilters) && $this->activeStatusFilter !== 'all',
                fn (Builder $q): Builder => $q->whereIn('orders.status', $this->resolveStatusValues($this->activeStatusFilter)),
            )
            ->when(
                ! in_array('place', $excludeFilters) && $this->activePlaceFilter !== 'all',
                fn (Builder $q): Builder => $q->whereHas('area', fn (Builder $aq): Builder => $aq->where('code', $this->activePlaceFilter)),
            )
            ->when($this->showMineOnly, fn (Builder $q): Builder => $q->where('orders.created_by', Auth::id()))
            ->when(
                filled($this->startDate) || filled($this->endDate),
                fn (Builder $q): Builder => $this->applyDateRangeFilter($q, $this->startDate, $this->endDate),
                fn (Builder $q): Builder => $q->when(
                    ! in_array('status', $excludeFilters) && in_array($this->activeStatusFilter, ['completed', 'cancelled']),
                    function (Builder $sq): Builder {
                        $shiftNow = ShiftScheduleService::getShiftWindow()[0];

                        return $this->applyDateRangeFilter($sq, $shiftNow->copy()->startOfMonth()->toDateString(), $shiftNow->copy()->endOfMonth()->toDateString());
                    },
                ),
            );
    }

    /**
     * @return array<string, int>
     */
    protected function getOrderTypeCounts(): array
    {
        return $this->getMemoized('order_type_counts', function (): array {
            $counts = $this->crossFilteredQuery(['type'])
                ->selectRaw('orders.type, count(*) as count')
                ->groupBy('orders.type')
                ->pluck('count', 'type')
                ->toArray();

            return [
                'HHHK' => (int) ($counts['HHHK'] ?? 0),
                'external' => (int) ($counts['external'] ?? 0),
                'all' => (int) array_sum($counts),
            ];
        });
    }

    public function getOrderTypeCount(string $type): int
    {
        $counts = $this->getOrderTypeCounts();

        return $counts[$type] ?? 0;
    }

    /**
     * @return array<string, int>
     */
    protected function getOrderStatusCounts(): array
    {
        return $this->getMemoized('order_status_counts', function (): array {
            $baseQuery = $this->crossFilteredQuery(['status']);

            $counts = (clone $baseQuery)
                ->selectRaw('orders.status, count(*) as count')
                ->groupBy('orders.status')
                ->pluck('count', 'status')
                ->toArray();

            $activeCount = 0;
            foreach ($counts as $st => $cnt) {
                if ($st !== OrderStatus::Completed->value && $st !== OrderStatus::Cancelled->value) {
                    $activeCount += (int) $cnt;
                }
            }

            $completed = (int) ($counts[OrderStatus::Completed->value] ?? 0);
            $cancelled = (int) ($counts[OrderStatus::Cancelled->value] ?? 0);

            if (blank($this->startDate) && blank($this->endDate)) {
                $shiftNow = ShiftScheduleService::getShiftWindow()[0];
                $monthQuery = $this->applyDateRangeFilter(clone $baseQuery, $shiftNow->copy()->startOfMonth()->toDateString(), $shiftNow->copy()->endOfMonth()->toDateString());
                $completed = (int) (clone $monthQuery)->where('orders.status', OrderStatus::Completed->value)->count();
                $cancelled = (int) (clone $monthQuery)->where('orders.status', OrderStatus::Cancelled->value)->count();
            }

            return [
                'all' => $activeCount,
                'draft' => (int) ($counts[OrderStatus::Draft->value] ?? 0),
                'assigned' => (int) ($counts[OrderStatus::Assigned->value] ?? 0),
                'sent' => (int) ($counts[OrderStatus::Sent->value] ?? 0),
                'in_transit' => (int) ($counts[OrderStatus::InTransit->value] ?? 0),
                'driver_swap' => (int) ($counts[OrderStatus::DriverSwap->value] ?? 0),
                'completed' => $completed,
                'cancelled' => $cancelled,
            ];
        });
    }

    public function getOrderStatusCount(string $status): int
    {
        $counts = $this->getOrderStatusCounts();

        return $counts[$status] ?? 0;
    }

    /**
     * @return array<string, int>
     */
    protected function getOrderPlaceCounts(): array
    {
        return $this->getMemoized('order_place_counts', function (): array {
            $base = $this->crossFilteredQuery(['place']);

            $counts = (clone $base)
                ->join('areas', 'orders.area_id', '=', 'areas.id')
                ->selectRaw('areas.code, count(*) as count')
                ->groupBy('areas.code')
                ->pluck('count', 'code')
                ->map(fn ($c): int => (int) $c)
                ->toArray();

            $counts['all'] = (int) (clone $base)->count();

            return $counts;
        });
    }

    public function getOrderPlaceCount(string $place): int
    {
        $counts = $this->getOrderPlaceCounts();

        return $counts[$place] ?? 0;
    }

    protected function getTableQuery(): Builder
    {
        $statusOrder = [
            OrderStatus::Draft->value => 0,
            OrderStatus::Assigned->value => 1,
            OrderStatus::Sent->value => 2,
            OrderStatus::InTransit->value => 3,
            OrderStatus::DriverSwap->value => 4,
            OrderStatus::Completed->value => 5,
            OrderStatus::Cancelled->value => 6,
        ];

        $caseSql = 'CASE orders.status '
            .collect($statusOrder)->map(fn ($ord, $status) => "WHEN '{$status}' THEN {$ord}")->implode(' ')
            .' END';

        $hasSearch = filled(trim((string) $this->orderSearch));

        /** @var Builder $query */
        $query = OrderResource::getEloquentQuery()
            ->leftJoin('areas', 'orders.area_id', '=', 'areas.id')
            ->orderByRaw($caseSql)
            ->orderBy('orders.created_at', 'desc')
            ->select('orders.*')
            ->with([
                'customer',
                'deliveryPoints.location',
                'area',
                'pickupLocation',
                'trip.vehicle',
                'trip.driver',
            ]);

        if ($hasSearch) {
            return $this->applyOrderSearchFilter($query, (string) $this->orderSearch, qualifyOrders: true);
        }

        $query
            ->when($this->showMineOnly, fn (Builder $query): Builder => $query->where('orders.created_by', Auth::id()))
            ->when(
                $this->activeOrderTypeFilter !== 'all',
                fn (Builder $query): Builder => $query->where('orders.type', $this->activeOrderTypeFilter),
            )
            ->when(
                $this->activeStatusFilter !== 'all',
                fn (Builder $query): Builder => $query->whereIn('orders.status', $this->resolveStatusValues($this->activeStatusFilter)),
                fn (Builder $query): Builder => $query->whereNotIn('orders.status', [OrderStatus::Completed->value, OrderStatus::Cancelled->value]),
            )
            ->when(
                $this->activePlaceFilter !== 'all',
                fn (Builder $query): Builder => $query->whereHas(
                    'area',
                    fn (Builder $categoryQuery): Builder => $categoryQuery->where('code', $this->activePlaceFilter),
                ),
            )
            ->when(
                filled($this->startDate) || filled($this->endDate),
                fn (Builder $query): Builder => $this->applyDateRangeFilter($query, $this->startDate, $this->endDate),
                function (Builder $query): Builder {
                    if (in_array($this->activeStatusFilter, ['completed', 'cancelled'])) {
                        $shiftNow = ShiftScheduleService::getShiftWindow()[0];

                        return $this->applyDateRangeFilter($query, $shiftNow->copy()->startOfMonth()->toDateString(), $shiftNow->copy()->endOfMonth()->toDateString());
                    }

                    return $query;
                },
            );

        return $query;
    }

    /**
     * Tìm đơn hàng theo mã đơn, tên hàng, điểm đón, khách hàng, biển số xe, lái xe (không phân biệt hoa/thường).
     */
    private function applyOrderSearchFilter(Builder $query, string $rawSearch, bool $qualifyOrders = false): Builder
    {
        $search = trim($rawSearch);

        if ($search === '') {
            return $query;
        }

        $prefix = $qualifyOrders ? 'orders.' : '';

        return $query->where(function (Builder $query) use ($search, $prefix): void {
            $query
                ->whereLike($prefix.'order_code', "%{$search}%", caseSensitive: false)
                ->orWhereLike($prefix.'cargo_name', "%{$search}%", caseSensitive: false)
                ->orWhereLike($prefix.'pickup_address', "%{$search}%", caseSensitive: false)
                ->orWhereHas('customer', fn (Builder $qc): Builder => $qc
                    ->whereLike('code', "%{$search}%", caseSensitive: false)
                    ->orWhereLike('name', "%{$search}%", caseSensitive: false))
                ->orWhereHas('trip', fn (Builder $qt): Builder => $qt
                    ->whereLike('external_driver_name', "%{$search}%", caseSensitive: false)
                    ->orWhereHas('vehicle', fn (Builder $qv): Builder => $qv
                        ->whereLike('plate_number', "%{$search}%", caseSensitive: false)
                        ->orWhereLike('external_driver_name', "%{$search}%", caseSensitive: false))
                    ->orWhereHas('driver', fn (Builder $qd): Builder => $qd->whereLike('name', "%{$search}%", caseSensitive: false)));
        });
    }

    private function applyDateRangeFilter(Builder $query, ?string $startDate, ?string $endDate): Builder
    {
        $from = filled($startDate) ? Carbon::parse($startDate)->setTime(8, 0, 0) : null;
        $to = filled($endDate) ? Carbon::parse($endDate)->addDay()->setTime(8, 0, 0) : null;

        if (! $from && ! $to) {
            return $query;
        }

        return $query->where(function (Builder $dateQuery) use ($from, $to): void {
            $dateQuery
                ->where(function (Builder $planned) use ($from, $to): void {
                    $planned->whereNotNull('orders.planned_loading_at');
                    $this->applyDateBound($planned, 'orders.planned_loading_at', $from, $to);
                })
                ->orWhere(function (Builder $unplanned) use ($from, $to): void {
                    $unplanned->whereNull('orders.planned_loading_at');
                    $this->applyDateBound($unplanned, 'orders.created_at', $from, $to);
                });
        });
    }

    private function applyDateBound(Builder $query, string $column, ?Carbon $from, ?Carbon $to): void
    {
        if ($from && $to) {
            $query->whereBetween($column, [$from, $to]);
        } elseif ($from) {
            $query->where($column, '>=', $from);
        } else {
            $query->where($column, '<=', $to);
        }
    }

    /**
     * @return array<int, string>
     */
    private function resolveStatusValues(string $status): array
    {
        return match ($status) {
            'draft' => [OrderStatus::Draft->value],
            'assigned' => [OrderStatus::Assigned->value],
            'sent' => [OrderStatus::Sent->value],
            'in_transit' => [OrderStatus::InTransit->value],
            'driver_swap' => [OrderStatus::DriverSwap->value],
            'completed' => [OrderStatus::Completed->value],
            'cancelled' => [OrderStatus::Cancelled->value],
            default => [],
        };
    }

    private function baseCountQuery(): Builder
    {
        return Order::query()
            ->when($this->showMineOnly, fn (Builder $query): Builder => $query->where('created_by', Auth::id()))
            ->when(filled($this->startDate) || filled($this->endDate), function (Builder $query): Builder {
                if (filled($this->startDate) && filled($this->endDate)) {
                    $start = Carbon::parse($this->startDate)->hour(8);
                    $end = Carbon::parse($this->endDate)->hour(8);

                    return $query->where(function (Builder $query) use ($start, $end): void {
                        $query->whereBetween('planned_loading_at', [$start, $end])
                            ->orWhereNull('planned_loading_at');
                    });
                }

                if (filled($this->startDate)) {
                    $start = Carbon::parse($this->startDate)->hour(8);

                    return $query->where(function (Builder $query) use ($start): void {
                        $query->where('planned_loading_at', '>=', $start)
                            ->orWhereNull('planned_loading_at');
                    });
                }

                $end = Carbon::parse($this->endDate)->hour(8);

                return $query->where(function (Builder $query) use ($end): void {
                    $query->where('planned_loading_at', '<', $end)
                        ->orWhereNull('planned_loading_at');
                });
            });
    }
}
