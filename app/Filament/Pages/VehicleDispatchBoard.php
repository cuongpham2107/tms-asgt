<?php

namespace App\Filament\Pages;

use App\Enums\CheckpointType;
use App\Enums\DriverSwapReason;
use App\Enums\EupCarStatus;
use App\Enums\GeoCheckStatus;
use App\Enums\OnDutyLocation;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\ShiftType;
use App\Enums\TripStatus;
use App\Enums\VehicleStatus;
use App\Filament\Forms\Components\DriverPicker;
use App\Filament\Resources\Orders\Actions\AssignTransportAction;
use App\Filament\Resources\Orders\Actions\Concerns\CreatesOrderTransportCards;
use App\Filament\Resources\Trips\Actions\CreateBdscTripAction;
use App\Filament\Resources\Trips\Actions\EditTripAction;
use App\Filament\Resources\Trips\Actions\ReassignDriverAction;
use App\Filament\Resources\Trips\Actions\ResolveKmReportAction;
use App\Filament\Traits\HasVehicleDispatchRows;
use App\Models\DriverShift;
use App\Models\Location;
use App\Models\Order;
use App\Models\Trip;
use App\Models\TripCheckpoint;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Maintenance\MaintenanceWorkflowService;
use App\Services\Notification\DriverNotificationService;
use App\Services\Shift\ShiftScheduleService;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Support\Enums\Width;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use UnitEnum;

class VehicleDispatchBoard extends Page implements HasTable
{
    use HasPageShield;
    use HasVehicleDispatchRows;
    use InteractsWithTable;

    /** Xe còn cách định mức KM over chừng này km thì tô vàng / tô cam. */
    private const KM_OVER_LIGHT_MARGIN = 400;

    private const KM_OVER_ORANGE_MARGIN = 200;

    /** Nền ô cảnh báo theo mức của getAlertLevel(). */
    public const ALERT_CELL_CLASSES = [
        'light' => 'alert-cell bg-yellow-100 text-yellow-900 font-bold select-none',
        'orange' => 'alert-cell bg-orange-400 text-white font-bold select-none',
        'red' => 'alert-cell bg-rose-500 text-white font-bold select-none',
    ];

    public const IDLE_ENGINE_ALERT_MINUTES = 20;

    /**
     * Chu kỳ tự làm mới bảng (giây) dự phòng khi không nhận được sự kiện Reverb.
     */
    public const REFRESH_SECONDS = 30;

    protected static string|UnitEnum|null $navigationGroup = 'Vận hành';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-table-cells';

    protected static ?string $navigationLabel = 'Kiểm soát';

    protected static ?string $title = 'Kiểm soát tình trạng xe';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.vehicle-dispatch-board';

    #[Url]
    public string $activeTab = 'vehicles'; // vehicles, rent, duty, plan, bdsc_plan

    #[Url]
    public string $dutyStationFilter = 'all';

    #[Url]
    public string $dutySearch = '';

    #[Url]
    public ?string $dutySortBy = null; // trip_count, km_loaded, km_empty, total_km, wait_minutes

    #[Url]
    public string $dutySortDirection = 'desc'; // asc, desc

    #[Url]
    public string $activeOwnerType = 'company'; // company only

    #[Url]
    public string $activeStation = 'all'; // all, BN, NBA, TN, OTHER

    #[Url]
    public string $activeMovementStatus = 'all'; // all, running, idling, stopped

    #[Url]
    public ?string $searchQuery = null;

    #[Url]
    public string $sortBy = 'status'; // status, plate_number

    #[Url]
    public string $sortDirection = 'desc'; // asc, desc

    public ?int $selectedVehicleIdForTrip = null;

    public ?int $selectedTripIdForTimeline = null;

    public ?int $selectedVehicleIdForGps = null;

    public ?int $selectedVehicleIdForSwap = null;

    public ?int $swapNewDriverId = null;

    public string $swapReason = 'cargo_not_unloaded';

    /** Tăng sau khi dữ liệu đổi (Echo/refresh) để widget React vẽ lại. */
    public int $dataVersion = 0;

    /**
     * Lắng nghe broadcast event realtime qua Laravel Reverb / Echo.
     * Khi chuyến xe thay đổi hoặc vừa đồng bộ GPS xong, tự động làm mới bảng kiểm soát xe.
     * Không có Reverb thì bảng vẫn tự tải lại theo poll().
     *
     * @param  array<string, mixed>|null  $event
     */
    #[On('echo:trips,TripUpdated')]
    #[On('echo:trips,.TripUpdated')]
    #[On('echo:vehicles,.VehiclesSynced')]
    public function onTripUpdated(?array $event = null): void
    {
        if (filled($this->mountedActions ?? [])) {
            return;
        }

        $this->flushCachedTableRecords();
        $this->dataVersion++;
    }

    public function openTripModal(int $vehicleId): void
    {
        $this->selectedVehicleIdForTrip = $vehicleId;
        $this->dispatch('open-modal', id: 'vehicle-trip-modal');
    }

    public function openGpsModal(int $vehicleId): void
    {
        $this->selectedVehicleIdForGps = $vehicleId;
        $this->dispatch('open-modal', id: 'vehicle-gps-modal');
    }

    public function openTimelineModal(int $tripId): void
    {
        $this->selectedTripIdForTimeline = $tripId;
        $this->dispatch('open-modal', id: 'vehicle-timeline-modal');
    }

    public function openEditTripModal(int $tripId): void
    {
        if (! (auth()->user()?->can('Update:Trip') ?? false)) {
            Notification::make()
                ->danger()
                ->title('Không có quyền thao tác')
                ->body('Bạn không có quyền chỉnh sửa chuyến xe.')
                ->send();

            return;
        }

        if (! Trip::whereKey($tripId)->exists()) {
            Notification::make()
                ->warning()
                ->title('Không tìm thấy chuyến')
                ->body('Chuyến xe không tồn tại.')
                ->send();

            return;
        }

        $this->mountAction('edit_trip', ['trip' => $tripId]);
    }

    public function openDriverSwapModal(int $vehicleId): void
    {
        if (! (auth()->user()?->can('Update:Trip') ?? false)) {
            Notification::make()
                ->danger()
                ->title('Không có quyền thao tác')
                ->body('Bạn không có quyền đảo lái chuyến xe.')
                ->send();

            return;
        }

        $this->selectedVehicleIdForSwap = $vehicleId;
        $this->swapNewDriverId = null;
        $this->swapReason = DriverSwapReason::CargoNotUnloaded->value;
        $this->resetErrorBag();
        $this->dispatch('open-modal', id: 'vehicle-swap-driver-modal');
    }

    public function openStatusAction(string $name, int $vehicleId): void
    {
        if ($name === 'reassign_driver') {
            $this->openDriverSwapModal($vehicleId);

            return;
        }

        if ($name === 'edit_trip') {
            if (! (auth()->user()?->can('Update:Trip') ?? false)) {
                Notification::make()
                    ->danger()
                    ->title('Không có quyền thao tác')
                    ->body('Bạn không có quyền chỉnh sửa chuyến xe.')
                    ->send();

                return;
            }

            $vehicle = Vehicle::find($vehicleId);
            $trip = $vehicle?->active_trip;
            if (! $trip) {
                Notification::make()
                    ->warning()
                    ->title('Không tìm thấy chuyến')
                    ->body('Xe hiện không có chuyến đang chạy.')
                    ->send();

                return;
            }

            $this->mountAction('edit_trip', ['trip' => $trip->id]);

            return;
        }

        if (in_array($name, ['resolve_km_report'], true) && ! (auth()->user()?->can('Update:Trip') ?? false)) {
            Notification::make()
                ->danger()
                ->title('Không có quyền thao tác')
                ->body('Bạn không có quyền xử lý báo sai Km.')
                ->send();

            return;
        }

        $this->mountTableAction($name, (string) $vehicleId);
        $this->dispatch('open-modal', id: "fi-{$this->getId()}-action-0");
    }

    public function edit_tripAction(): Action
    {
        return $this->editTripAction();
    }

    public function editTripAction(): Action
    {
        return EditTripAction::make('edit_trip')
            ->record(fn (array $arguments = []): ?Trip => isset($arguments['trip']) ? Trip::find($arguments['trip']) : null);
    }

    /**
     * Tab Kế hoạch (React) bấm "Gán lái, xe" trên một đơn nháp.
     */
    public function openAssignTransport(int $orderId): void
    {
        $this->mountAction('assign_transport', ['order' => $orderId]);
    }

    public function assign_transportAction(): Action
    {
        return AssignTransportAction::make()
            ->record(fn (array $arguments = []): ?Order => isset($arguments['order']) ? Order::find($arguments['order']) : null)
            ->after(fn () => $this->dataVersion++);
    }

    /**
     * Tab Kế hoạch BDSC: mở modal tạo chuyến BDSC mới.
     */
    public function openCreateBdscTrip(): void
    {
        $this->mountAction('create_bdsc_trip');
    }

    public function create_bdsc_tripAction(): Action
    {
        return CreateBdscTripAction::make('create_bdsc_trip')
            ->after(fn () => $this->dataVersion++);
    }

    /**
     * Tab Kế hoạch BDSC: bấm biển số để sửa chuyến BDSC chưa bắt đầu.
     */
    public function openEditBdscTrip(int $tripId): void
    {
        $this->mountAction('edit_bdsc_trip', ['trip' => $tripId]);
    }

    public function edit_bdsc_tripAction(): Action
    {
        return Action::make('edit_bdsc_trip')
            ->authorize(fn (): bool => auth()->user()?->can('Update:Trip') ?? false)
            ->record(fn (array $arguments = []): ?Trip => isset($arguments['trip']) ? Trip::query()->bdscPlan()->find($arguments['trip']) : null)
            ->modalHeading(fn (?Trip $record): string => 'Sửa chuyến BDSC — '.($record?->trip_code ?? ''))
            ->modalWidth(Width::MaxContent)
            ->modalSubmitActionLabel('Lưu thay đổi')
            ->stickyModalFooter()
            ->fillForm(fn (?Trip $record): array => [
                'maintenance_types' => $record?->maintenance_types ?? [],
                'start_location_id' => $record?->start_location_id,
                'end_location_id' => $record?->end_location_id,
                'planned_at' => $record?->planned_at,
                'note' => $record?->note,
                'vehicle_id' => $record?->vehicle_id,
            ])
            ->schema([
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    ...CreateBdscTripAction::bdscInfoFields(),
                    CreateBdscTripAction::bdscVehicleField()->columnSpanFull(),
                ]),
            ])
            ->action(function (?Trip $record, array $data): void {
                if (! $record) {
                    return;
                }

                try {
                    app(MaintenanceWorkflowService::class)->updatePlannedTrip($record, $data);
                } catch (\Throwable $e) {
                    Notification::make()->danger()->title('Lỗi khi sửa chuyến BDSC')->body($e->getMessage())->send();

                    return;
                }

                CreatesOrderTransportCards::clearTransportCardsCache();
                $this->flushCachedTableRecords();
                $this->dataVersion++;

                Notification::make()->success()->title('Đã cập nhật chuyến BDSC')->body("Chuyến #{$record->trip_code}.")->send();
            });
    }

    /**
     * Tab Kế hoạch BDSC: bấm "Gán lái" / "Đổi lái" cho chuyến BDSC chưa bắt đầu.
     */
    public function openAssignBdscDriver(int $tripId): void
    {
        $this->mountAction('assign_bdsc_driver', ['trip' => $tripId]);
    }

    public function assign_bdsc_driverAction(): Action
    {
        return Action::make('assign_bdsc_driver')
            ->label('Gán lái')
            ->icon('heroicon-o-user-plus')
            ->color('primary')
            ->authorize(fn (): bool => auth()->user()?->can('Update:Trip') ?? false)
            ->record(fn (array $arguments = []): ?Trip => isset($arguments['trip']) ? Trip::query()->bdscPlan()->with(['vehicle', 'startLocation', 'endLocation'])->find($arguments['trip']) : null)
            ->fillForm(fn (?Trip $record): array => ['driver_id' => $record?->driver_id])
            ->modal()
            ->modalHeading(fn (?Trip $record): string => 'Gán lái xe đi BDSC — '.($record?->vehicle?->plate_number ?? $record?->trip_code ?? ''))
            ->modalDescription('Chọn lái xe để đưa xe ra xưởng / trạm đăng kiểm. Chuyến sẽ được gửi ngay xuống App tài xế.')
            ->modalSubmitActionLabel('Gán và Gửi lệnh')
            ->schema([
                Placeholder::make('bdsc_summary')
                    ->label('Thông tin chuyến BDSC')
                    ->content(function (?Trip $record): HtmlString {
                        if (! $record) {
                            return new HtmlString('—');
                        }

                        $plate = e($record->vehicle?->plate_number ?? '—');
                        $types = e($record->maintenanceTypesText() ?: 'BDSC');
                        $from = e($record->startLocation?->code ?? '—');
                        $to = e($record->endLocation?->name ?? $record->endLocation?->code ?? '—');
                        $note = filled($record->note) ? '<div class="mt-1 text-xs text-gray-600 dark:text-gray-300"><strong>Ghi chú:</strong> '.e($record->note).'</div>' : '';

                        return new HtmlString(<<<HTML
                            <div class="rounded-lg border border-amber-200 bg-amber-50/70 p-3 text-sm dark:border-amber-800/60 dark:bg-amber-950/30">
                                <div class="font-semibold text-gray-900 dark:text-white">{$plate} · {$types}</div>
                                <div class="mt-0.5 text-xs text-gray-600 dark:text-gray-300">Tuyến: {$from} → {$to}</div>
                                {$note}
                            </div>
                        HTML);
                    }),
                DriverPicker::make('driver_id')
                    ->label('Lái xe')
                    ->cards(fn (): array => CreatesOrderTransportCards::resolveDriverCards())
                    ->searchPlaceholder('Tìm tên, email, SĐT...')
                    ->required()
                    ->validationMessages([
                        'required' => 'Vui lòng chọn lái xe.',
                    ]),
            ])
            ->action(function (?Trip $record, array $data): void {
                if (! $record) {
                    return;
                }

                $driverId = (int) ($data['driver_id'] ?? 0);
                if ($driverId <= 0) {
                    return;
                }

                DB::transaction(function () use ($record, $driverId): void {
                    $activeShiftId = DriverShift::query()
                        ->where('driver_id', $driverId)
                        ->whereNull('end_time')
                        ->value('id');

                    $record->update([
                        'driver_id' => $driverId,
                        'shift_id' => $activeShiftId,
                        'start_km' => $record->start_km ?? $record->vehicle?->current_mileage,
                    ]);
                });

                CreatesOrderTransportCards::clearTransportCardsCache();
                $record->refresh();

                try {
                    app(DriverNotificationService::class)->sendBdscTripDispatched($record);
                } catch (\Throwable) {
                }

                $this->flushCachedTableRecords();
                $this->dataVersion++;

                Notification::make()
                    ->success()
                    ->title('Đã gán lái xe đi BDSC')
                    ->body("Chuyến #{$record->trip_code} đã được gửi tới {$record->driver?->name}.")
                    ->send();
            });
    }

    /**
     * Tab Kế hoạch BDSC: huỷ một chuyến kế hoạch chưa bắt đầu (kể cả đã gán lái).
     */
    public function cancelBdscPlan(int $tripId): void
    {
        if (! (auth()->user()?->can('Update:Trip') ?? false)) {
            Notification::make()
                ->danger()
                ->title('Không có quyền thao tác')
                ->body('Bạn không có quyền huỷ kế hoạch BDSC.')
                ->send();

            return;
        }

        $trip = Trip::query()->bdscPlan()->find($tripId);
        if (! $trip) {
            return;
        }

        $trip->update([
            'status' => TripStatus::Cancelled,
            'cancelled_at' => now(),
        ]);

        $this->flushCachedTableRecords();
        $this->dataVersion++;

        Notification::make()
            ->success()
            ->title('Đã huỷ kế hoạch BDSC')
            ->body("Đã huỷ kế hoạch BDSC #{$trip->trip_code}.")
            ->send();
    }

    /**
     * @return Collection<int, Trip>
     */
    public function getBdscPlanTrips(): Collection
    {
        return Trip::query()
            ->bdscPlan()
            ->with(['vehicle', 'startLocation', 'endLocation', 'createdBy', 'driver', 'maintenanceJob'])
            ->orderByRaw('COALESCE(planned_at, created_at) ASC')
            ->orderBy('id')
            ->get();
    }

    public function getBdscPlanCount(): int
    {
        return Trip::query()->bdscPlan()->count();
    }

    public function getSelectedVehicleForSwap(): ?Vehicle
    {
        return $this->selectedVehicleIdForSwap ? Vehicle::find($this->selectedVehicleIdForSwap) : null;
    }

    public function getSelectedTripForSwap(): ?Trip
    {
        if (! $this->selectedVehicleIdForSwap) {
            return null;
        }

        $vehicle = Vehicle::find($this->selectedVehicleIdForSwap);

        return $vehicle ? ReassignDriverAction::resolveTrip($vehicle) : null;
    }

    /**
     * @return array<int, string>
     */
    public function getAvailableDriversForSwap(): array
    {
        return ReassignDriverAction::getDriverOptions($this->getSelectedTripForSwap());
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getAvailableDriversListForSwap(): array
    {
        return ReassignDriverAction::getDriverListForPicker($this->getSelectedTripForSwap());
    }

    public function getSwapHandoverInfo(): string
    {
        return ReassignDriverAction::getHandoverInfo($this->getSelectedTripForSwap());
    }

    public function submitDriverSwap(): void
    {
        if (! (auth()->user()?->can('Update:Trip') ?? false)) {
            $this->dispatch('close-modal', id: 'vehicle-swap-driver-modal');
            Notification::make()
                ->danger()
                ->title('Không có quyền thao tác')
                ->body('Bạn không có quyền đảo lái chuyến xe.')
                ->send();

            return;
        }

        $trip = $this->getSelectedTripForSwap();
        if (! $trip) {
            $this->dispatch('close-modal', id: 'vehicle-swap-driver-modal');

            return;
        }

        if (! $this->swapNewDriverId) {
            $this->addError('swapNewDriverId', 'Vui lòng chọn tài xế mới.');

            return;
        }

        $success = ReassignDriverAction::executeSwap($trip, [
            'new_driver_id' => $this->swapNewDriverId,
            'reason' => $this->swapReason,
        ]);

        if ($success) {
            $this->dispatch('close-modal', id: 'vehicle-swap-driver-modal');
            $this->selectedVehicleIdForSwap = null;
            $this->swapNewDriverId = null;
            $this->flushCachedTableRecords();
            $this->dataVersion++;
        }
    }

    public function getSelectedTripForTimeline(): ?Trip
    {
        if (! $this->selectedTripIdForTimeline) {
            return null;
        }

        return Trip::find($this->selectedTripIdForTimeline);
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function getShiftWindow(): array
    {
        return ShiftScheduleService::getShiftWindow();
    }

    public static function getShiftDate(): Carbon
    {
        return ShiftScheduleService::getShiftDate();
    }

    /**
     * Danh sách trạng thái chuyến xe đang chạy thực tế (từ lúc bắt đầu đến trước khi hoàn thành).
     * Loại bỏ trạng thái Chờ chạy (Pending) và Đã huỷ (Cancelled).
     *
     * @return TripStatus[]
     */
    public static function runningTripStatuses(): array
    {
        return TripStatus::runningStatuses();
    }

    /**
     * Thứ tự ưu tiên trạng thái chuyến xe hiển thị:
     * 1. Đang thực hiện (Started -> ReturnTrip)
     * 2. Chờ chạy (Pending)
     * 3. Hoàn thành (Completed)
     * 4. Khác (Cancelled)
     */
    public static function getTripPriority(Trip|string $status): int
    {
        $statusVal = $status instanceof TripStatus
            ? $status->value
            : ($status instanceof Trip
                ? ($status->status instanceof TripStatus ? $status->status->value : (string) $status->status)
                : (string) $status);

        $runningValues = array_map(fn (TripStatus $s) => $s->value, self::runningTripStatuses());

        if (in_array($statusVal, $runningValues, true)) {
            return 1;
        }

        if ($statusVal === TripStatus::Pending->value) {
            return 2;
        }

        if ($statusVal === TripStatus::Completed->value) {
            return 3;
        }

        return 4;
    }

    public function getSelectedVehicleForTrip(): ?Vehicle
    {
        if (! $this->selectedVehicleIdForTrip) {
            return null;
        }

        [$shiftStart, $shiftEnd] = self::getShiftWindow();
        $runningValues = array_map(fn (TripStatus $s) => $s->value, self::runningTripStatuses());
        $runningSql = "'".implode("','", $runningValues)."'";

        $targetVehicle = Vehicle::select(['id', 'type'])->find($this->selectedVehicleIdForTrip);
        $isRentVehicle = $targetVehicle?->isRent() ?? false;

        return Vehicle::with([
            'driver',
            'evenDriver',
            'oddDriver',
            'trips' => function ($q) use ($shiftStart, $shiftEnd, $runningValues, $runningSql, $isRentVehicle) {
                $q->where(function (Builder $bdscQ) {
                    $bdscQ->where('is_bdsc', false)
                        ->orWhereNotNull('driver_id');
                })
                    ->where(function (Builder $sub) use ($shiftStart, $shiftEnd, $runningValues, $isRentVehicle) {
                        $sub->whereIn('status', $runningValues)
                            ->orWhere(function (Builder $pendingSub) use ($shiftStart, $shiftEnd, $isRentVehicle) {
                                $pendingSub->where('status', TripStatus::Pending->value)
                                    ->when(! $isRentVehicle, function (Builder $dateQ) use ($shiftStart, $shiftEnd) {
                                        $dateQ->where(function (Builder $dq) use ($shiftStart, $shiftEnd) {
                                            $dq->whereBetween('started_at', [$shiftStart, $shiftEnd])
                                                ->orWhereBetween('created_at', [$shiftStart, $shiftEnd]);
                                        });
                                    });
                            })
                            ->orWhere(function (Builder $completedSub) use ($shiftStart, $shiftEnd) {
                                $completedSub->where('status', TripStatus::Completed->value)
                                    ->where(function (Builder $dateQ) use ($shiftStart, $shiftEnd) {
                                        $dateQ->whereBetween('completed_at', [$shiftStart, $shiftEnd])
                                            ->orWhereBetween('started_at', [$shiftStart, $shiftEnd]);
                                    });
                            });
                    })
                    ->with([
                        'driver',
                        'startLocation',
                        'endLocation',
                        'checkpoints',
                        'latestPendingKmReport',
                        'orders.pickupLocation',
                        'orders.deliveryPoints.location',
                        'orders.tripCheckpoints',
                        'orders.customer',
                    ])
                    ->orderByRaw("CASE
                        WHEN status = '".TripStatus::Pending->value."' THEN 2
                        ELSE 1
                    END ASC")
                    ->orderByRaw('COALESCE(started_at, completed_at, created_at) ASC')
                    ->orderByRaw("CASE
                        WHEN status = '".TripStatus::Completed->value."' THEN 1
                        WHEN status IN ({$runningSql}) THEN 2
                        ELSE 3
                    END ASC")
                    ->orderBy('id', 'asc');
            },
        ])->find($this->selectedVehicleIdForTrip);
    }

    public function getTodayTripsForVehicle(Vehicle $vehicle): Collection
    {
        [$shiftStart, $shiftEnd] = self::getShiftWindow();
        $runningValues = array_map(fn (TripStatus $s) => $s->value, self::runningTripStatuses());
        $runningSql = "'".implode("','", $runningValues)."'";
        $isRentVehicle = $vehicle->isRent();

        return Trip::query()
            ->where('vehicle_id', $vehicle->id)
            ->where(function (Builder $bdscQ) {
                $bdscQ->where('is_bdsc', false)
                    ->orWhereNotNull('driver_id');
            })
            ->where(function (Builder $q) use ($shiftStart, $shiftEnd, $runningValues, $isRentVehicle) {
                $q->whereIn('status', $runningValues)
                    ->orWhere(function (Builder $pendingSub) use ($shiftStart, $shiftEnd, $isRentVehicle) {
                        $pendingSub->where('status', TripStatus::Pending->value)
                            ->when(! $isRentVehicle, function (Builder $dateQ) use ($shiftStart, $shiftEnd) {
                                $dateQ->where(function (Builder $dq) use ($shiftStart, $shiftEnd) {
                                    $dq->whereBetween('started_at', [$shiftStart, $shiftEnd])
                                        ->orWhereBetween('created_at', [$shiftStart, $shiftEnd]);
                                });
                            });
                    })
                    ->orWhere(function (Builder $sub) use ($shiftStart, $shiftEnd) {
                        $sub->where('status', TripStatus::Completed->value)
                            ->where(function (Builder $dateQ) use ($shiftStart, $shiftEnd) {
                                $dateQ->whereBetween('completed_at', [$shiftStart, $shiftEnd])
                                    ->orWhereBetween('started_at', [$shiftStart, $shiftEnd]);
                            });
                    });
            })
            ->with([
                'driver',
                'startLocation',
                'endLocation',
                'checkpoints',
                'latestPendingKmReport',
                'orders.pickupLocation',
                'orders.deliveryPoints.location',
                'orders.tripCheckpoints',
                'orders.customer',
            ])
            ->orderByRaw("CASE
                WHEN status = '".TripStatus::Pending->value."' THEN 2
                ELSE 1
            END ASC")
            ->orderByRaw('COALESCE(started_at, completed_at, created_at) ASC')
            ->orderByRaw("CASE
                WHEN status = '".TripStatus::Completed->value."' THEN 1
                WHEN status IN ({$runningSql}) THEN 2
                ELSE 3
            END ASC")
            ->orderBy('id', 'asc')
            ->get();
    }

    public function getTodayTripsForSelectedVehicle(): Collection
    {
        $vehicle = $this->getSelectedVehicleForTrip();
        if (! $vehicle) {
            return collect();
        }

        $trips = $vehicle->trips ?? $this->getTodayTripsForVehicle($vehicle);

        return self::sortTripsForShift($trips);
    }

    /**
     * Sắp xếp danh sách chuyến trong ca tăng dần theo thời gian thực tế (chuyến sáng -> chuyến chiều -> chuyến đang dở),
     * chuyến chờ chạy (chưa bắt đầu) xếp cuối cùng để đánh số Chuyến 1, Chuyến 2, Chuyến 3 thuận theo trình tự chạy.
     *
     * @param  Collection<int, Trip>  $trips
     * @return Collection<int, Trip>
     */
    public static function sortTripsForShift(Collection $trips): Collection
    {
        $runningStatuses = self::runningTripStatuses();

        return $trips
            ->reject(fn (Trip $trip): bool => $trip->status === TripStatus::Cancelled)
            ->sort(function (Trip $a, Trip $b) use ($runningStatuses): int {
                $pendingA = $a->status === TripStatus::Pending ? 1 : 0;
                $pendingB = $b->status === TripStatus::Pending ? 1 : 0;

                if ($pendingA !== $pendingB) {
                    return $pendingA <=> $pendingB;
                }

                $timeA = $a->started_at ?? $a->completed_at ?? $a->created_at;
                $timeB = $b->started_at ?? $b->completed_at ?? $b->created_at;

                if ($timeA && $timeB && ! $timeA->equalTo($timeB)) {
                    return $timeA->lessThan($timeB) ? -1 : 1;
                }

                $rank = static fn (Trip $trip): int => match (true) {
                    $trip->status === TripStatus::Completed => 1,
                    in_array($trip->status, $runningStatuses, true) => 2,
                    default => 3,
                };

                $rankDiff = $rank($a) <=> $rank($b);
                if ($rankDiff !== 0) {
                    return $rankDiff;
                }

                return $a->id <=> $b->id;
            })
            ->values();
    }

    public function getSelectedVehicleForGps(): ?Vehicle
    {
        if (! $this->selectedVehicleIdForGps) {
            return null;
        }

        return Vehicle::find($this->selectedVehicleIdForGps);
    }

    public function sortTable(string $column): void
    {
        if ($this->sortBy === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortBy = $column;
            $this->sortDirection = 'asc';
        }

        $this->resetPage();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(Vehicle::query())
            ->recordActions([
                ReassignDriverAction::make('reassign_driver'),
                ResolveKmReportAction::make('resolve_km_report'),
            ]);
    }

    // ─── Formatting Helpers ──────────────────────────────────────────

    /**
     * Nhãn cột Phân loại: xe công ty hiện chủ xe, xe thuê ngoài hiện "Thuê+chủ xe".
     */
    public static function getOwnerCategory(Vehicle $record): string
    {
        $owner = (string) $record->owner;

        return $record->isRent() ? 'Thuê+'.$owner : $owner;
    }

    public static function renderBsx(Vehicle $record): string
    {
        $plate = e($record->plate_number);
        $tonnage = '';

        if ($record->load_capacity) {
            $val = (float) $record->load_capacity;
            if ($val > 0) {
                $ton = match (true) {
                    $val >= 13.0 && $val <= 14.5 => '14',
                    $val >= 6.0 && $val <= 7.5 => '7',
                    $val >= 4.0 && $val <= 5.8 => '5',
                    $val >= 3.0 && $val < 4.0 => '3.5',
                    $val >= 2.0 && $val <= 2.6 => '2.5',
                    $val >= 1.0 && $val <= 1.5 => '1.25',
                    default => (string) round($val),
                };
                $tonnage = "{$ton}T";
            }
        }

        $extra = '';
        if ($record->vehicle_type?->value === 'cold' && ! str_contains($record->notes ?? '', 'cool')) {
            $extra .= ' <span class="text-blue-500 font-normal text-xs">cool</span>';
        }
        if ($record->vehicle_type?->value === 'flatbed' && ! str_contains($record->notes ?? '', 'mâm')) {
            $extra .= ' <span class="text-amber-500 font-normal text-xs">mâm</span>';
        }

        // Phần chỉ chuột vào thì mới show ra: Tải thực, Số khối
        $tooltipParts = [];
        if ($record->load_capacity !== null) {
            $tooltipParts[] = 'Tải thực: '.((float) $record->load_capacity).'T';
        }
        if ($record->cargo_volume !== null) {
            $tooltipParts[] = 'Số khối: '.((float) $record->cargo_volume).' cbm';
        }
        $tooltip = ! empty($tooltipParts) ? implode(' | ', $tooltipParts) : '';

        // Phần show ra luôn: Biển số xe, Tải quy đổi, Số cửa, Ghi chú
        $note = '';
        $noteText = $record->notes ?: ($record->status === VehicleStatus::Off ? $record->off_reason : null);
        if (! empty($noteText)) {
            $note = ' <span class="text-xs text-amber-600 dark:text-amber-400 font-normal italic">('.e(trim($noteText)).')</span>';
        }

        $titleAttr = $tooltip ? ' title="'.e($tooltip).'"' : '';

        return "<div{$titleAttr} class='cursor-pointer'><span class='text-[13px] font-bold text-primary-600 dark:text-primary-400'>{$plate}</span>".($tonnage ? " <span class='text-xs text-gray-500 dark:text-gray-400 font-medium'>{$tonnage}</span>" : '').$extra.$note.'</div>';
    }

    public static function getLatestCompletedTripInShift(Vehicle $record): ?Trip
    {
        [$shiftStart, $shiftEnd] = self::getShiftWindow();

        if ($record->relationLoaded('trips')) {
            if ($record->trips->isEmpty()) {
                return null;
            }

            return $record->trips
                ->where('status', TripStatus::Completed)
                ->filter(function (Trip $t) use ($shiftStart, $shiftEnd): bool {
                    $completedTime = $t->completed_at ?? $t->updated_at;

                    return ($completedTime && $completedTime->between($shiftStart, $shiftEnd))
                        || ($t->started_at && $t->started_at->between($shiftStart, $shiftEnd));
                })
                ->sortByDesc(fn (Trip $t) => $t->completed_at ?? $t->updated_at ?? $t->started_at)
                ->first();
        }

        return $record->trips()
            ->with(['driver.driverShifts' => fn ($q) => $q->whereNull('end_time')])
            ->where('status', TripStatus::Completed->value)
            ->where(function (Builder $q) use ($shiftStart, $shiftEnd) {
                $q->whereBetween('completed_at', [$shiftStart, $shiftEnd])
                    ->orWhereBetween('started_at', [$shiftStart, $shiftEnd]);
            })
            ->orderByRaw('COALESCE(completed_at, started_at, updated_at) DESC')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Xe đang rảnh (không có chuyến hoạt động) nhưng đã sẵn sàng nhận lệnh trong ca hiện tại:
     * xe đang có lái trong ca (lái đã chạy xe này trong ca hoặc chọn xe khi vào ca, và chưa chuyển sang xe khác).
     */
    public static function isReadyInShift(Vehicle $record): bool
    {
        return self::getShiftDriver($record) !== null;
    }

    public static function getTripStatusLabel(Vehicle $record): string
    {
        $activeTrip = $record->active_trip;

        if ($activeTrip === null) {
            if ($record->status === VehicleStatus::Off) {
                return 'Nghỉ';
            }
            if ($record->status === VehicleStatus::Bdsc) {
                return 'Bảo dưỡng';
            }

            if (self::isReadyInShift($record)) {
                return 'Sẵn sàng';
            }

            return 'Chờ chạy';
        }

        if ($activeTrip->isPaused()) {
            return 'Tạm dừng (Sửa Km)';
        }

        if ($activeTrip->is_bdsc) {
            if ($activeTrip->status === TripStatus::DriverSwap) {
                return 'Đảo lái BDSC';
            }

            if ($activeTrip->status === TripStatus::Completed) {
                return 'Sẵn sàng';
            }

            return 'BDSC';
        }

        // Đã giao xong nhưng tài xế chưa bấm Kết thúc: điều phối coi xe đã rảnh (chữ đỏ để nhắc kết thúc chuyến).
        if (self::isDeliveredAwaitingEnd($activeTrip)) {
            return 'Sẵn sàng';
        }

        if (self::isPlannedPendingTrip($record)) {
            return 'Kế hoạch';
        }

        if ($activeTrip->status instanceof TripStatus) {
            return $activeTrip->status->getLabel();
        }

        return TripStatus::tryFrom((string) $activeTrip->status)?->getLabel() ?? (string) $activeTrip->status;
    }

    /**
     * Thứ tự ưu tiên sắp xếp theo nhóm trạng thái trên bảng điều phối.
     * Cùng nhóm trạng thái sẽ được gom lại với nhau, giữ nguyên nhóm địa điểm.
     */
    public static function getTripStatusSortPriority(Vehicle $record): int
    {
        $label = self::getTripStatusLabel($record);

        if ($record->active_trip === null && $label === 'Chờ chạy') {
            return 2;
        }

        return match ($label) {
            'Tạm dừng (Sửa Km)' => 0,
            'Đảo lái' => 1,
            'Đảo lái BDSC' => 1,
            'Sẵn sàng' => 3,
            'Chờ chạy' => 4,
            'Kế hoạch' => 4,
            'Đã bắt đầu' => 5,
            'Đến lấy hàng' => 6,
            'Đi giao hàng' => 7,
            'Đến giao hàng' => 8,
            'Đã giao' => 9,
            'BDSC' => 10,
            'Chuyến không hàng' => 10,
            'Hoàn thành' => 11,
            'Bảo dưỡng' => 12,
            'Nghỉ' => 13,
            'Đã huỷ' => 14,
            default => 99,
        };
    }

    public static function getStatusBadgeColor(Vehicle $record): string
    {
        $activeTrip = $record->active_trip;

        if ($activeTrip === null) {
            if ($record->status === VehicleStatus::Off || $record->status === VehicleStatus::Bdsc) {
                return 'danger';
            }

            if (self::isReadyInShift($record)) {
                return 'success';
            }

            return 'gray';
        }

        if ($activeTrip->isPaused()) {
            return 'warning';
        }

        return $activeTrip->status?->getColor() ?? 'primary';
    }

    public static function getTripStatusBadgeClass(Vehicle $record): string
    {
        $activeTrip = $record->active_trip;

        if ($activeTrip === null) {
            if ($record->status === VehicleStatus::Off) {
                return 'bg-rose-100 text-rose-800 dark:bg-rose-950/70 dark:text-rose-200 font-semibold';
            }
            if ($record->status === VehicleStatus::Bdsc) {
                return 'bg-amber-100 text-amber-800 dark:bg-amber-950/70 dark:text-amber-200 font-semibold';
            }
            if (self::isReadyInShift($record)) {
                return 'text-emerald-600 dark:text-emerald-400 font-bold';
            }

            return 'bg-slate-100 text-slate-500 dark:bg-slate-800/60 dark:text-slate-400 font-normal';
        }

        if (! $activeTrip->isPaused() && self::isDeliveredAwaitingEnd($activeTrip)) {
            return 'bg-rose-100 text-rose-700 dark:bg-rose-500/20 dark:text-rose-300 font-bold';
        }

        if (! $activeTrip->isPaused() && self::isPlannedPendingTrip($record)) {
            return 'bg-red-600 text-white font-bold';
        }

        return self::resolveTripStatusBadgeClass($activeTrip);
    }

    /**
     * Chuyến đã giao hết hàng nhưng tài xế chưa bấm Kết thúc.
     */
    public static function isDeliveredAwaitingEnd(Trip $trip): bool
    {
        return ($trip->status instanceof TripStatus ? $trip->status : TripStatus::tryFrom((string) $trip->status)) === TripStatus::Delivered;
    }

    public static function resolveTripStatusBadgeClass(Trip $trip): string
    {
        if ($trip->isPaused()) {
            return 'bg-yellow-400 text-gray-900 font-bold animate-pulse';
        }

        $status = $trip->status instanceof TripStatus
            ? $trip->status
            : TripStatus::tryFrom((string) $trip->status);

        if ($trip->is_bdsc) {
            return match ($status) {
                TripStatus::DriverSwap => 'bg-rose-600 text-white font-bold',
                TripStatus::Completed => 'bg-green-700 text-white font-semibold',
                TripStatus::Cancelled => 'bg-gray-400 text-white font-semibold',
                default => 'bg-orange-500 text-white font-semibold',
            };
        }

        return match ($status) {
            TripStatus::Pending => 'bg-indigo-600 text-white font-semibold',
            TripStatus::Started => 'bg-sky-600 text-white font-semibold',
            TripStatus::ArrivedPickup => 'bg-amber-600 text-white font-semibold',
            TripStatus::Delivering => 'bg-blue-600 text-white font-semibold',
            TripStatus::ArrivedDelivery => 'bg-teal-600 text-white font-semibold',
            TripStatus::Delivered => 'bg-emerald-600 text-white font-semibold',
            TripStatus::Completed => 'bg-green-700 text-white font-semibold',
            TripStatus::DriverSwap => 'bg-rose-600 text-white font-bold',
            TripStatus::Cancelled => 'bg-gray-400 text-white font-semibold',
            TripStatus::ReturnTrip => 'bg-slate-600 text-white font-semibold',
            default => 'bg-blue-600 text-white font-semibold',
        };
    }

    public static function canClickTripStatus(Vehicle $record): bool
    {
        return $record->active_trip !== null;
    }

    public static function getOrderType(Vehicle $record): ?OrderType
    {
        return $record->active_trip?->orders->first()?->type;
    }

    /**
     * Thứ tự ưu tiên sắp xếp theo Loại đơn: HHHK (1) -> Hàng ngoài (2) -> Chưa có đơn (3).
     */
    public static function getOrderTypeSortPriority(Vehicle $record): int
    {
        return match (self::getOrderType($record)) {
            OrderType::Hhhk => 1,
            OrderType::External => 2,
            default => 3,
        };
    }

    public static function getCustomerLabel(Vehicle $record): string
    {
        $activeTrip = $record->active_trip;

        if ($activeTrip === null) {
            return '—';
        }

        if ($activeTrip->is_bdsc) {
            return $activeTrip->maintenanceTypesText() ?: 'BDSC';
        }

        $customers = $activeTrip->orders
            ->map(fn (Order $o): ?string => $o->customer?->code ?: $o->customer?->name)
            ->filter()
            ->unique()
            ->values();

        return $customers->isNotEmpty() ? $customers->join(', ') : '—';
    }

    public static function getCustomerFullName(Vehicle $record): ?string
    {
        $activeTrip = $record->active_trip;

        if ($activeTrip === null) {
            return null;
        }

        if ($activeTrip->is_bdsc) {
            $types = $activeTrip->maintenanceTypesText() ?: 'BDSC';

            return filled($activeTrip->note) ? "{$types} — {$activeTrip->note}" : $types;
        }

        $names = $activeTrip->orders
            ->map(fn (Order $o): ?string => $o->customer?->name ?: $o->customer?->code)
            ->filter()
            ->unique()
            ->values();

        return $names->isNotEmpty() ? $names->join(', ') : null;
    }

    public static function getPlannedLoadingAt(Vehicle $record): string
    {
        return self::earliestPlannedLoadingAt($record)?->format('H:i d/m/Y') ?? '—';
    }

    public static function getPlannedLoadingTimestamp(Vehicle $record): ?int
    {
        return self::earliestPlannedLoadingAt($record)?->getTimestamp();
    }

    /**
     * Chuyến đã gán lái, xe nhưng chưa bắt đầu và giờ đóng hàng dự kiến còn ở phía trước: vẫn là kế hoạch,
     * giữ nhãn "Kế hoạch" như ở tab Kế hoạch để điều hành biết.
     */
    public static function isPlannedPendingTrip(Vehicle $record): bool
    {
        $activeTrip = $record->active_trip;

        if ($activeTrip === null || $activeTrip->is_bdsc || $activeTrip->status !== TripStatus::Pending) {
            return false;
        }

        $plannedLoadingAt = self::earliestPlannedLoadingAt($record);

        return $plannedLoadingAt !== null && Carbon::parse($plannedLoadingAt)->isFuture();
    }

    private static function earliestPlannedLoadingAt(Vehicle $record): mixed
    {
        $activeTrip = $record->active_trip;

        if ($activeTrip === null) {
            return null;
        }

        return $activeTrip->orders
            ->pluck('planned_loading_at')
            ->filter()
            ->sort()
            ->first();
    }

    public static function getPlannedLoadingAtTitle(Vehicle $record): ?string
    {
        $activeTrip = $record->active_trip;

        if ($activeTrip === null) {
            return null;
        }

        $times = $activeTrip->orders
            ->pluck('planned_loading_at')
            ->filter()
            ->sort()
            ->map(fn ($dt): string => $dt->format('H:i d/m/Y'))
            ->unique()
            ->values();

        return $times->count() > 1 ? $times->join(', ') : null;
    }

    public static function getPickupPoint(Vehicle $record): string
    {
        $activeTrip = $record->active_trip;

        if ($activeTrip === null) {
            return '—';
        }

        $order = $activeTrip->orders->first();

        return $order?->pickupLocation?->code
            ?? $activeTrip->startLocation?->code
            ?? $order?->pickupLocation?->name
            ?? $activeTrip->startLocation?->name
            ?? $order?->pickup_address
            ?? '—';
    }

    public static function getPickupPointFullName(Vehicle $record): ?string
    {
        $activeTrip = $record->active_trip;

        if ($activeTrip === null) {
            return null;
        }

        $order = $activeTrip->orders->first();

        return $order?->pickupLocation?->name
            ?? $activeTrip->startLocation?->name
            ?? $order?->pickup_address;
    }

    public static function getDeliveryPoint(Vehicle $record): string
    {
        $activeTrip = $record->active_trip;

        if ($activeTrip === null) {
            return '—';
        }

        $destinations = $activeTrip->orders
            ->flatMap(fn (Order $o) => $o->orderedDeliveryPoints())
            ->map(fn ($dp) => $dp->location?->code ?? $dp->location?->name ?? $dp->address)
            ->filter()
            ->unique()
            ->values();

        if ($destinations->isNotEmpty()) {
            return $destinations->join(' → ');
        }

        if ($activeTrip->is_bdsc) {
            return $activeTrip->endLocation?->name
                ?? $activeTrip->endLocation?->code
                ?? '—';
        }

        return $activeTrip->endLocation?->code
            ?? $activeTrip->endLocation?->name
            ?? '—';
    }

    public static function getDeliveryPointFullName(Vehicle $record): ?string
    {
        $activeTrip = $record->active_trip;

        if ($activeTrip === null) {
            return null;
        }

        $destinations = $activeTrip->orders
            ->flatMap(fn (Order $o) => $o->orderedDeliveryPoints())
            ->map(fn ($dp) => $dp->location?->name ?? $dp->address)
            ->filter()
            ->unique()
            ->values();

        if ($destinations->isNotEmpty()) {
            return $destinations->join(' | ');
        }

        return $activeTrip->endLocation?->name;
    }

    public static function formatDurationMinutes(int $minutes): string
    {
        if ($minutes < 1) {
            return '< 1p';
        }

        if ($minutes < 60) {
            return "{$minutes}p";
        }

        $hours = intdiv($minutes, 60);
        $remMinutes = $minutes % 60;

        if ($hours >= 24) {
            $days = intdiv($hours, 24);
            $remHours = $hours % 24;

            return $remHours > 0 ? "{$days}d {$remHours}h" : "{$days}d";
        }

        if ($remMinutes === 0) {
            return "{$hours}h";
        }

        return "{$hours}h {$remMinutes}p";
    }

    /**
     * Dữ liệu chi tiết thời gian xe chờ từ lúc bấm mốc trạng thái gần nhất hoặc lúc hạ xong đến hiện tại.
     *
     * @return array{text: string, tooltip: string, minutes: int, isAlert: bool, isWarning: bool}
     */
    /**
     * Xe đã cấp chuyến nhưng chưa chạy: chờ tính từ mốc muộn nhất trong (hạ xong chuyến trước, giờ dự kiến đóng hàng, lúc cấp xe).
     * Chưa tới giờ dự kiến đóng hàng thì chưa tính là chờ.
     *
     * @return array{text: string, tooltip: string, minutes: int, isAlert: bool, isWarning: bool}
     */
    private static function pendingTripWaitData(Vehicle $record, Trip $trip): array
    {
        $plannedLoadingAt = self::earliestPlannedLoadingAt($record);
        $plannedLoadingAt = $plannedLoadingAt !== null ? Carbon::parse($plannedLoadingAt) : null;

        if ($plannedLoadingAt?->isFuture()) {
            return [
                'text' => 'Chờ đến '.$plannedLoadingAt->format('H:i'),
                'tooltip' => "Chuyến {$trip->trip_code} dự kiến đóng hàng lúc {$plannedLoadingAt->format('H:i d/m')}",
                'minutes' => 0,
                'isAlert' => false,
                'isWarning' => false,
            ];
        }

        $previousTrip = self::getLatestCompletedTripInShift($record);
        $anchors = collect([
            'Hạ xong chuyến trước' => $previousTrip?->completed_at,
            'Giờ dự kiến đóng hàng' => $plannedLoadingAt,
            'Cấp xe' => $trip->created_at,
        ])->filter();

        if ($anchors->isEmpty()) {
            return ['text' => '—', 'tooltip' => "Chuyến {$trip->trip_code}", 'minutes' => 0, 'isAlert' => false, 'isWarning' => false];
        }

        $since = $anchors->max();
        $reason = $anchors->search(fn ($time): bool => $time->equalTo($since));
        $diff = $since->isFuture() ? 0 : (int) $since->diffInMinutes(now());

        return [
            'text' => self::formatDurationMinutes($diff),
            'tooltip' => "Chờ chạy từ {$since->format('H:i d/m')} ({$reason}, chuyến {$trip->trip_code}) — Đã chờ {$diff} phút",
            'minutes' => $diff,
            'isAlert' => $diff >= 120,
            'isWarning' => $diff >= 60 && $diff < 120,
        ];
    }

    public static function getXeChoData(Vehicle $record): array
    {
        if ($record->status === VehicleStatus::Off) {
            return ['text' => '—', 'tooltip' => 'Xe nghỉ', 'minutes' => 0, 'isAlert' => false, 'isWarning' => false];
        }

        if ($record->status === VehicleStatus::Bdsc) {
            return ['text' => '—', 'tooltip' => 'Xe bảo dưỡng', 'minutes' => 0, 'isAlert' => false, 'isWarning' => false];
        }

        $activeTrip = $record->active_trip;

        // 1. Xe đang có chuyến hoạt động: tính từ lúc bấm mốc trạng thái gần nhất
        if ($activeTrip !== null) {
            $checkpoints = $activeTrip->relationLoaded('checkpoints')
                ? $activeTrip->checkpoints
                : $activeTrip->checkpoints;

            $latestCp = $checkpoints
                ->sortByDesc(fn ($c) => $c->occurred_at ?? $c->created_at)
                ->first();

            if ($latestCp) {
                $time = $latestCp->occurred_at ?? $latestCp->created_at;
                $diff = $time->isFuture() ? 0 : (int) $time->diffInMinutes(now());
                $cpLabel = $latestCp->checkpoint_type instanceof CheckpointType
                    ? $latestCp->checkpoint_type->getLabel()
                    : ($latestCp->checkpoint_type ? CheckpointType::tryFrom($latestCp->checkpoint_type)?->getLabel() ?? $latestCp->checkpoint_type : 'Mốc gần nhất');

                return [
                    'text' => self::formatDurationMinutes($diff),
                    'tooltip' => "Mốc: {$cpLabel} lúc {$time->format('H:i')} (Chuyến {$activeTrip->trip_code}) — Đã chờ {$diff} phút",
                    'minutes' => $diff,
                    'isAlert' => $diff >= 120, // Chờ trên 2 tiếng
                    'isWarning' => $diff >= 60 && $diff < 120, // Chờ 1 - 2 tiếng
                ];
            }

            if ($activeTrip->isPending()) {
                return self::pendingTripWaitData($record, $activeTrip);
            }

            // Chuyến đã bắt đầu nhưng chưa có checkpoint nào
            $startTime = $activeTrip->started_at ?? $activeTrip->created_at;
            if ($startTime) {
                $diff = $startTime->isFuture() ? 0 : (int) $startTime->diffInMinutes(now());
                $tripStatusLabel = $activeTrip->status instanceof TripStatus ? $activeTrip->status->getLabel() : (string) $activeTrip->status;

                return [
                    'text' => self::formatDurationMinutes($diff),
                    'tooltip' => "Trạng thái: {$tripStatusLabel} từ {$startTime->format('H:i')} (Chuyến {$activeTrip->trip_code}) — Đã chờ {$diff} phút",
                    'minutes' => $diff,
                    'isAlert' => $diff >= 120,
                    'isWarning' => $diff >= 60 && $diff < 120,
                ];
            }

            return [
                'text' => '—',
                'tooltip' => "Chuyến {$activeTrip->trip_code}",
                'minutes' => 0,
                'isAlert' => false,
                'isWarning' => false,
            ];
        }

        // 2. Xe KHÔNG có chuyến hoạt động: tính từ lúc xe hạ xong chuyến gần nhất trong ca 08:00 -> 08:00
        $lastCompletedTrip = self::getLatestCompletedTripInShift($record);

        if ($lastCompletedTrip && ($lastCompletedTrip->completed_at ?? $lastCompletedTrip->updated_at)) {
            $completedTime = $lastCompletedTrip->completed_at ?? $lastCompletedTrip->updated_at;
            $diff = $completedTime->isFuture() ? 0 : (int) $completedTime->diffInMinutes(now());

            return [
                'text' => self::formatDurationMinutes($diff),
                'tooltip' => "Hạ xong lúc {$completedTime->format('H:i d/m')} (Chuyến {$lastCompletedTrip->trip_code}) — Chưa gán chuyến mới ({$diff} phút)",
                'minutes' => $diff,
                'isAlert' => $diff >= 180, // Hạ xong quá 3 tiếng chưa gán chuyến mới
                'isWarning' => $diff >= 90 && $diff < 180, // Hạ xong từ 1.5 - 3 tiếng
            ];
        }

        // 3. Xe chưa có chuyến trong ca hôm nay: hiển thị số ngày không chạy tính từ chuyến hoàn thành gần nhất trong lịch sử
        $rawLastCompletedAt = array_key_exists('last_completed_trip_at', $record->getAttributes())
            ? $record->getAttribute('last_completed_trip_at')
            : $record->trips()
                ->where('status', TripStatus::Completed)
                ->selectRaw('MAX(COALESCE(completed_at, started_at, updated_at)) as last_at')
                ->value('last_at');

        if ($rawLastCompletedAt !== null) {
            $lastCompletedTime = Carbon::parse($rawLastCompletedAt);
            $lastShiftDate = ShiftScheduleService::getShiftDate($lastCompletedTime);
            $currentShiftDate = ShiftScheduleService::getShiftDate(now());
            $days = max(1, (int) $lastShiftDate->diffInDays($currentShiftDate));

            return [
                'text' => "{$days} ngày",
                'tooltip' => "Chuyến gần nhất hoàn thành lúc {$lastCompletedTime->format('H:i d/m/Y')} — Không chạy {$days} ngày",
                'minutes' => $lastCompletedTime->isFuture() ? 0 : (int) $lastCompletedTime->diffInMinutes(now()),
                'isAlert' => false,
                'isWarning' => false,
            ];
        }

        return [
            'text' => '—',
            'tooltip' => 'Xe sẵn sàng (chưa có lịch sử chuyến)',
            'minutes' => 0,
            'isAlert' => false,
            'isWarning' => false,
        ];
    }

    /**
     * Tổng thời gian kể từ lúc đến điểm nhận hàng (ArrivedPickup) đến hiện tại
     * cho các chuyến chưa giao xong (đếm qua Đến lấy hàng, Đi giao hàng, Đến giao hàng, Đảo lái).
     *
     * @return array{text: string, tooltip: string, minutes: ?int, isAlert: bool, isWarning: bool}
     */
    public static function getTotalElapsedData(Vehicle $record): array
    {
        $empty = [
            'text' => '—',
            'tooltip' => 'Chưa có chuyến đang giao hàng',
            'minutes' => null,
            'isAlert' => false,
            'isWarning' => false,
        ];

        if (in_array($record->status, [VehicleStatus::Off, VehicleStatus::Bdsc], true)) {
            return $empty;
        }

        $activeTrip = $record->active_trip;

        if ($activeTrip === null || $activeTrip->is_bdsc || $activeTrip->is_empty_run) {
            return $empty;
        }

        $status = $activeTrip->status instanceof TripStatus
            ? $activeTrip->status
            : TripStatus::tryFrom((string) $activeTrip->status);

        if (! in_array($status, [
            TripStatus::ArrivedPickup,
            TripStatus::Delivering,
            TripStatus::ArrivedDelivery,
            TripStatus::DriverSwap,
        ], true)) {
            return $empty;
        }

        $checkpoints = $activeTrip->relationLoaded('checkpoints')
            ? $activeTrip->checkpoints
            : $activeTrip->checkpoints;

        $arrivedPickupCp = $checkpoints
            ->filter(function ($cp): bool {
                $type = $cp->checkpoint_type instanceof CheckpointType
                    ? $cp->checkpoint_type
                    : CheckpointType::tryFrom((string) $cp->checkpoint_type);

                return $type === CheckpointType::ArrivedPickup;
            })
            ->sortBy(fn ($cp) => $cp->occurred_at ?? $cp->created_at)
            ->first();

        if ($arrivedPickupCp === null) {
            return [
                ...$empty,
                'tooltip' => "Chưa có mốc đến nhận hàng (Chuyến {$activeTrip->trip_code})",
            ];
        }

        $arrivedAt = $arrivedPickupCp->occurred_at ?? $arrivedPickupCp->created_at;

        if ($arrivedAt === null) {
            return $empty;
        }

        $diff = $arrivedAt->isFuture() ? 0 : (int) $arrivedAt->diffInMinutes(now());

        return [
            'text' => self::formatDurationMinutes($diff),
            'tooltip' => "Đến nhận hàng lúc {$arrivedAt->format('H:i d/m')} (Chuyến {$activeTrip->trip_code}) — Tổng thời gian {$diff} phút",
            'minutes' => $diff,
            'isAlert' => $diff >= 360,
            'isWarning' => $diff >= 240 && $diff < 360,
        ];
    }

    /**
     * Rút gọn địa chỉ GPS thành "xã/phường/quận/huyện, tỉnh/thành phố" (ví dụ: "Phổ Yên, Thái Nguyên").
     */
    public static function formatShortAddress(?string $address): string
    {
        if (empty($address)) {
            return '—';
        }

        $parts = array_map('trim', explode(',', $address));
        $parts = array_values(array_filter($parts, fn ($p) => $p !== ''));

        if (empty($parts)) {
            return '—';
        }

        $last = end($parts);
        if (in_array(mb_strtolower($last, 'UTF-8'), ['việt nam', 'viet nam', 'vietnam'], true)) {
            array_pop($parts);
        }

        if (empty($parts)) {
            return $address;
        }

        if (count($parts) === 1) {
            return $parts[0];
        }

        // Lấy 2 phần cuối: xã/huyện/thị xã và tỉnh/thành phố
        $shortParts = array_slice($parts, -2);

        return implode(', ', $shortParts);
    }

    public static function getGpsLocation(Vehicle $record): string
    {
        if (! empty($record->gps_address)) {
            return self::formatShortAddress($record->gps_address);
        }

        if ($record->gps_lat && $record->gps_lng) {
            return number_format((float) $record->gps_lat, 4, ',', '.').', '.number_format((float) $record->gps_lng, 4, ',', '.');
        }

        return '—';
    }

    public static function getSpeed(Vehicle $record): string
    {
        if ($record->gps_speed !== null && (float) $record->gps_speed > 0) {
            return round((float) $record->gps_speed).' km/h';
        }

        return '0';
    }

    public static function getMovementStatus(Vehicle $record): string
    {
        $speed = (float) $record->gps_speed;

        if ($speed > 0) {
            return 'Đang chạy';
        }

        $isGpsLost = false;
        try {
            $isGpsLost = $record->car_status === EupCarStatus::SignalLost->value
                || ($record->last_gps_update instanceof \DateTimeInterface && $record->last_gps_update->diffInHours(now()) >= 24);
        } catch (\Throwable) {
            $isGpsLost = false;
        }

        if ($isGpsLost) {
            return 'Mất GPS';
        }

        return match ($record->car_status) {
            EupCarStatus::Active->value => 'Đang chạy',
            EupCarStatus::IdleEngine->value => 'Ko tắt máy',
            default => 'Xe dừng',
        };
    }

    /**
     * Màu badge Status: Mất GPS đỏ; Ko tắt máy đỏ khi kéo dài quá IDLE_ENGINE_ALERT_MINUTES phút.
     */
    public static function getMovementStatusColor(Vehicle $record): string
    {
        return match (self::getMovementStatus($record)) {
            'Đang chạy' => 'success',
            'Mất GPS' => 'danger',
            'Ko tắt máy' => self::isIdleEngineOverdue($record->idle_engine_since) ? 'danger' : 'warning',
            default => 'gray',
        };
    }

    /**
     * Chữ trong ô Status; trạng thái "Ko tắt máy" kèm thời gian đã dừng không tắt máy.
     */
    public static function getMovementStatusText(Vehicle $record): string
    {
        $status = self::getMovementStatus($record);
        $idleSince = $status === 'Ko tắt máy' ? $record->idle_engine_since : null;

        if ($idleSince === null) {
            return $status;
        }

        $minutes = (int) $idleSince->diffInMinutes(now());

        return $status.' · '.($minutes >= 60 ? intdiv($minutes, 60).'h'.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT) : $minutes)."'";
    }

    /**
     * Màu nền cả ô Status (cùng kiểu cột Trạng thái): Ko tắt máy cam, quá IDLE_ENGINE_ALERT_MINUTES phút thì đỏ.
     */
    public static function getMovementStatusCellClass(Vehicle $record): string
    {
        return match (self::getMovementStatus($record)) {
            'Đang chạy' => 'bg-emerald-600 text-white font-bold',
            'Mất GPS' => 'bg-rose-600 text-white font-bold',
            'Ko tắt máy' => self::isIdleEngineOverdue($record->idle_engine_since)
                ? 'bg-rose-600 text-white font-bold'
                : 'bg-orange-500 text-white font-bold',
            default => 'bg-slate-100 text-slate-500 dark:bg-slate-800/60 dark:text-slate-400 font-semibold',
        };
    }

    public static function getMovementStatusTooltip(Vehicle $record): ?string
    {
        if (self::getMovementStatus($record) !== 'Ko tắt máy') {
            return null;
        }

        $idleSince = $record->idle_engine_since;

        return $idleSince !== null ? 'Dừng không tắt máy từ '.$idleSince->format('H:i') : null;
    }

    public static function isIdleEngineOverdue(?\DateTimeInterface $idleSince): bool
    {
        return $idleSince !== null && Carbon::instance($idleSince)->lt(now()->subMinutes(self::IDLE_ENGINE_ALERT_MINUTES));
    }

    /**
     * Mức cảnh báo theo 3 ngưỡng tăng dần: vàng nhạt, cam, đỏ.
     *
     * @return 'light'|'orange'|'red'|null
     */
    public static function getAlertLevel(float $value, float $light, float $orange, float $red): ?string
    {
        return match (true) {
            $value >= $red => 'red',
            $value >= $orange => 'orange',
            $value >= $light => 'light',
            default => null,
        };
    }

    /**
     * Mức cảnh báo KM over so với km định mức của chính xe đó.
     */
    public static function getKmOverLevel(float $km, int $kmLimit): ?string
    {
        return self::getAlertLevel($km, $kmLimit - self::KM_OVER_LIGHT_MARGIN, $kmLimit - self::KM_OVER_ORANGE_MARGIN, $kmLimit);
    }

    /**
     * Làm tròn như getSpeed() để màu khớp số đang hiển thị.
     */
    public static function getSpeedAlertClass(Vehicle $record): string
    {
        $level = self::getAlertLevel(round((float) $record->gps_speed), 55, 60, 65);

        return $level ? self::ALERT_CELL_CLASSES[$level] : '';
    }

    public static function getTodayTripsCount(Vehicle $record): int
    {
        [$shiftStart, $shiftEnd] = self::getShiftWindow();
        $runningStatuses = self::runningTripStatuses();
        $runningValues = array_map(fn (TripStatus $s) => $s->value, $runningStatuses);

        if (! $record->relationLoaded('trips')) {
            return $record->trips()
                ->where(function (Builder $q) use ($shiftStart, $shiftEnd, $runningValues) {
                    $q->whereIn('status', $runningValues)
                        ->orWhere(function (Builder $sub) use ($shiftStart, $shiftEnd) {
                            $sub->where('status', TripStatus::Completed->value)
                                ->where(function (Builder $dateQ) use ($shiftStart, $shiftEnd) {
                                    $dateQ->whereBetween('completed_at', [$shiftStart, $shiftEnd])
                                        ->orWhereBetween('started_at', [$shiftStart, $shiftEnd]);
                                });
                        });
                })
                ->count();
        }

        return $record->trips
            ->filter(fn (Trip $t): bool => self::isTripInCurrentShift($t, $shiftStart, $shiftEnd, $runningStatuses))
            ->count();
    }

    /**
     * Chuyến đang chạy, hoặc đã hoàn thành trong ca hiện tại.
     *
     * @param  array<int, TripStatus>  $runningStatuses
     */
    private static function isTripInCurrentShift(Trip $t, CarbonInterface $shiftStart, CarbonInterface $shiftEnd, array $runningStatuses): bool
    {
        if ($t->status === TripStatus::Pending || $t->status === TripStatus::Cancelled) {
            return false;
        }

        if (in_array($t->status, $runningStatuses, true)) {
            return true;
        }

        if ($t->status === TripStatus::Completed) {
            return ($t->completed_at && $t->completed_at->between($shiftStart, $shiftEnd))
                || ($t->started_at && $t->started_at->between($shiftStart, $shiftEnd));
        }

        return false;
    }

    /**
     * Tổng hợp kiểm tra vị trí các mốc của chuyến trong ca hiện tại.
     *
     * @return array{wrong: int, checked: int, label: string, tooltip: string}
     */
    public static function getGeoCheckData(Vehicle $record): array
    {
        [$shiftStart, $shiftEnd] = self::getShiftWindow();
        $runningStatuses = self::runningTripStatuses();
        $checked = [GeoCheckStatus::Valid, GeoCheckStatus::OutOfRange];

        $checkpoints = $record->trips
            ->filter(fn (Trip $t): bool => self::isTripInCurrentShift($t, $shiftStart, $shiftEnd, $runningStatuses))
            ->flatMap(fn (Trip $t) => $t->checkpoints)
            ->filter(fn ($cp): bool => in_array($cp->vehicle_geo_status, $checked, true) || in_array($cp->location_geo_status, $checked, true))
            ->sortBy('occurred_at');

        $wrong = $checkpoints->filter(fn ($cp): bool => $cp->vehicle_geo_status === GeoCheckStatus::OutOfRange
            || $cp->location_geo_status === GeoCheckStatus::OutOfRange);

        $tooltip = $wrong->map(function ($cp): string {
            $reasons = array_filter([
                $cp->location_geo_status === GeoCheckStatus::OutOfRange ? 'Xe cách điểm '.number_format((int) $cp->location_distance_m, 0, ',', '.').' m' : null,
                $cp->vehicle_geo_status === GeoCheckStatus::OutOfRange ? 'Gửi khi cách xe '.number_format((int) $cp->vehicle_distance_m, 0, ',', '.').' m' : null,
            ]);

            return ($cp->occurred_at?->format('H:i') ?? '—').' '.$cp->checkpoint_type->getLabel().': '.implode(', ', $reasons);
        })->implode("\n");

        return [
            'wrong' => $wrong->count(),
            'checked' => $checkpoints->count(),
            'label' => match (true) {
                $wrong->isNotEmpty() => $wrong->count().' sai',
                $checkpoints->isNotEmpty() => 'Đúng',
                default => '—',
            },
            'tooltip' => $tooltip !== '' ? $tooltip : ($checkpoints->isNotEmpty() ? $checkpoints->count().' mốc đúng vị trí' : 'Chưa có dữ liệu vị trí'),
        ];
    }

    /**
     * Đếm số lượng đơn hàng đang chờ chưa chạy của xe (thuộc các chuyến Chờ chạy - Pending trong ca 08:00 -> 08:00).
     */
    public static function getWaitingOrdersCount(Vehicle $record): int
    {
        [$shiftStart, $shiftEnd] = self::getShiftWindow();
        $isRent = $record->isRent();

        if ($record->relationLoaded('trips')) {
            return $record->trips
                ->filter(function (Trip $trip) use ($shiftStart, $shiftEnd, $isRent): bool {
                    $status = $trip->status instanceof TripStatus ? $trip->status->value : (string) $trip->status;
                    if ($status !== TripStatus::Pending->value) {
                        return false;
                    }

                    if ($isRent) {
                        return true;
                    }

                    return ($trip->started_at && $trip->started_at->between($shiftStart, $shiftEnd))
                        || ($trip->created_at && $trip->created_at->between($shiftStart, $shiftEnd));
                })
                ->flatMap(function (Trip $trip) {
                    if ($trip->relationLoaded('orders')) {
                        return $trip->orders->filter(function (Order $order): bool {
                            $orderStatus = $order->status instanceof OrderStatus ? $order->status->value : (string) $order->status;

                            return ! in_array($orderStatus, [OrderStatus::Cancelled->value, OrderStatus::Completed->value], true);
                        });
                    }

                    return $trip->orders()
                        ->whereNotIn('status', [OrderStatus::Cancelled->value, OrderStatus::Completed->value])
                        ->get();
                })
                ->count();
        }

        return Order::query()
            ->whereHas('trip', function (Builder $q) use ($record, $shiftStart, $shiftEnd, $isRent) {
                $q->where('vehicle_id', $record->id)
                    ->where('status', TripStatus::Pending->value)
                    ->when(! $isRent, function (Builder $dateQ) use ($shiftStart, $shiftEnd) {
                        $dateQ->where(function (Builder $dq) use ($shiftStart, $shiftEnd) {
                            $dq->whereBetween('started_at', [$shiftStart, $shiftEnd])
                                ->orWhereBetween('created_at', [$shiftStart, $shiftEnd]);
                        });
                    });
            })
            ->whereNotIn('status', [OrderStatus::Cancelled->value, OrderStatus::Completed->value])
            ->count();
    }

    /**
     * @return array{
     *     text: string,
     *     delta: ?float,
     *     status: 'danger'|'warning'|'notice'|'normal'|'none',
     *     cellClass: string,
     *     tooltip: string,
     *     fillPercent: int,
     * }
     */
    public static function getKmOverData(Vehicle $record): array
    {
        // Chỉ kiểm soát KM của xe công ty không phải ASGT; xe thuê ngoài không theo dõi.
        if (! $record->tracksKmOver()) {
            return [
                'text' => '—',
                'delta' => null,
                'status' => 'none',
                'cellClass' => 'text-gray-400',
                'tooltip' => 'Xe ASGT và xe thuê ngoài không theo dõi KM over',
                'fillPercent' => 0,
            ];
        }

        $currentKm = $record->current_mileage !== null ? (float) $record->current_mileage : null;
        $startKm = $record->monthly_start_km !== null ? (float) $record->monthly_start_km : null;

        if ($currentKm === null || $startKm === null) {
            return [
                'text' => '—',
                'delta' => null,
                'status' => 'none',
                'cellClass' => 'text-gray-400',
                'tooltip' => 'Chưa có dữ liệu Km bắt đầu chu kỳ ngày 23',
                'fillPercent' => 0,
            ];
        }

        $delta = max(0.0, $currentKm - $startKm);
        $kmLimit = $record->km_limit;
        // Tỉ lệ đã chạy so với định mức của xe, dùng tô nền ô (chạy nửa định mức = nửa ô).
        $fillPercent = (int) round(min($delta / $kmLimit, 1) * 100);
        $formattedDelta = number_format($delta, 0, ',', '.');
        $tooltipDetails = 'Đã chạy: '.$formattedDelta.' km | Đầu chu kỳ (ngày 23): '.number_format($startKm, 0, ',', '.').' km | Hiện tại: '.number_format($currentKm, 0, ',', '.').' km';

        $level = self::getKmOverLevel($delta, $kmLimit);

        return [
            'text' => $formattedDelta,
            'delta' => $delta,
            'status' => match ($level) {
                'red' => 'danger',
                'orange' => 'warning',
                'light' => 'notice',
                default => 'normal',
            },
            'cellClass' => $level ? 'km-over-cell '.self::ALERT_CELL_CLASSES[$level] : 'text-gray-700 dark:text-gray-300 font-semibold',
            'tooltip' => match ($level) {
                'red' => '⚠️ VƯỢT ĐỊNH MỨC (≥ '.number_format($kmLimit, 0, ',', '.').' km) — ',
                'orange' => '⚡ SẮP ĐẾN HẠN MỨC (≥ '.number_format($kmLimit - self::KM_OVER_ORANGE_MARGIN, 0, ',', '.').' km) — ',
                'light' => 'Gần hạn mức (≥ '.number_format($kmLimit - self::KM_OVER_LIGHT_MARGIN, 0, ',', '.').' km) — ',
                default => '',
            }.$tooltipDetails,
            'fillPercent' => $fillPercent,
        ];
    }

    /**
     * Lấy tài xế đang chạy xe trong khung ca 08:00 -> 08:00:
     * ưu tiên chuyến đang chạy/chờ chạy (active_trip), sau đó đến chuyến đã hoàn thành trong ca (lái còn mở ca),
     * rồi đến tài xế đang mở ca đã chọn xe này lúc vào ca.
     */
    public static function getShiftDriver(Vehicle $record): ?User
    {
        // Lái xe đã chuyển sang xe khác (xem markSupersededShiftDrivers): xe này coi như không có lái.
        if ($record->getAttributes()['shift_driver_superseded'] ?? false) {
            return null;
        }

        $activeTrip = $record->active_trip;

        if ($activeTrip?->is_bdsc && $activeTrip->driver !== null) {
            return $activeTrip->driver;
        }

        if ($record->status === VehicleStatus::Off || $record->status === VehicleStatus::Bdsc) {
            return null;
        }

        if ($activeTrip?->driver) {
            return $activeTrip->driver;
        }

        $completedTrip = self::getLatestCompletedTripInShift($record);

        // Lái đã hết ca thì trả xe về Chờ chạy; xe thuê không vào ca trên App nên không xét.
        if ($completedTrip?->driver && ($record->isRent() || self::getOpenShift($completedTrip->driver) !== null)) {
            return $completedTrip->driver;
        }

        return self::getSelectedShiftDriver($record);
    }

    /**
     * Một lái xe chỉ hiện ở 1 xe: xe có hoạt động gần nhất của lái đó (chuyến đang chạy ưu tiên hơn,
     * sau đó so mốc bắt đầu chuyến / hoàn thành chuyến / vào ca). Các xe còn lại bị đánh dấu không có lái.
     *
     * @param  iterable<Vehicle>  $vehicles
     */
    public static function markSupersededShiftDrivers(iterable $vehicles): void
    {
        $winners = [];

        foreach ($vehicles as $vehicle) {
            $driver = self::getShiftDriver($vehicle);

            if ($driver === null) {
                continue;
            }

            $rank = self::shiftDriverActivityRank($vehicle, $driver);
            $current = $winners[$driver->id] ?? null;

            if ($current !== null && $current['rank'] >= $rank) {
                $vehicle->setAttribute('shift_driver_superseded', true);

                continue;
            }

            if ($current !== null) {
                $current['vehicle']->setAttribute('shift_driver_superseded', true);
            }
            $winners[$driver->id] = ['rank' => $rank, 'vehicle' => $vehicle];
        }
    }

    /**
     * @return array{0: int, 1: int} [đang chạy chuyến (1/0), timestamp hoạt động gần nhất của lái trên xe]
     */
    private static function shiftDriverActivityRank(Vehicle $vehicle, User $driver): array
    {
        $activeTrip = $vehicle->active_trip;
        $isRunning = 0;
        $times = [];

        if ($activeTrip !== null && $activeTrip->driver_id === $driver->id) {
            $status = $activeTrip->status instanceof TripStatus ? $activeTrip->status : TripStatus::tryFrom((string) $activeTrip->status);
            $isRunning = in_array($status, [TripStatus::Pending, TripStatus::Completed, TripStatus::Cancelled, TripStatus::Delivered], true) ? 0 : 1;
            $times[] = ($activeTrip->started_at ?? $activeTrip->created_at)?->getTimestamp();
        }

        $completedTrip = self::getLatestCompletedTripInShift($vehicle);
        if ($completedTrip !== null && $completedTrip->driver_id === $driver->id) {
            $times[] = ($completedTrip->completed_at ?? $completedTrip->updated_at)?->getTimestamp();
        }

        if (self::getSelectedShiftDriver($vehicle)?->id === $driver->id) {
            $times[] = $vehicle->selectedShifts
                ->where('driver_id', $driver->id)
                ->max(fn (DriverShift $shift): int => $shift->start_time?->getTimestamp() ?? 0);
        }

        return [$isRunning, (int) max([0, ...array_filter($times)])];
    }

    private static function getSelectedShiftDriver(Vehicle $record): ?User
    {
        [$shiftStart, $shiftEnd] = self::getShiftWindow();

        $shifts = $record->relationLoaded('selectedShifts')
            ? $record->selectedShifts
            : $record->selectedShifts()
                ->whereNull('end_time')
                ->where('start_time', '<=', now())
                ->with(['driver.driverShifts' => fn ($q) => $q->whereNull('end_time')])
                ->latest('start_time')
                ->get();

        $selectedShift = $shifts
            ->filter(fn (DriverShift $shift): bool => $shift->end_time === null
                && $shift->start_time !== null
                && $shift->start_time->lte(now())
                && ShiftScheduleService::isStartTimeInWindow($shift->start_time, $shiftStart, $shiftEnd)
                && $shift->driver !== null
                && (bool) $shift->driver->is_active)
            ->sortByDesc('start_time')
            ->first();

        return $selectedShift?->driver;
    }

    public static function getDriverName(Vehicle $record): string
    {
        if ($record->isRent() && filled($record->external_driver_name)) {
            return trim((string) $record->external_driver_name);
        }

        return self::getShiftDriver($record)?->name ?? '—';
    }

    public static function getDriverStation(Vehicle $record): string
    {
        // Chỉ lấy Điểm trực (station) khi xe có tài xế thực tế đang chạy trong ca hiện tại.
        // Nếu xe không có tài xế chạy trong ca thì trả về '—'.
        $driver = self::getShiftDriver($record);

        if ($driver === null) {
            return '—';
        }

        $station = $driver->station instanceof OnDutyLocation
            ? $driver->station->value
            : ($driver->station ? (string) $driver->station : null);

        // Nếu tài xế đang chạy chưa được cấu hình station trong bảng users,
        // fallback sang tài xế gán trên xe.
        if (! $station) {
            $fallbackDriver = $record->getDriverForToday()
                ?? $record->driver
                ?? $record->evenDriver
                ?? $record->oddDriver;

            $station = $fallbackDriver?->station instanceof OnDutyLocation
                ? $fallbackDriver->station->value
                : ($fallbackDriver?->station ? (string) $fallbackDriver->station : null);
        }

        if (! $station && ! empty($record->driver_station) && $record->driver_station !== 'OTHER') {
            $station = (string) $record->driver_station;
        }

        if ($station) {
            return match (strtoupper($station)) {
                'NBA' => 'NB',
                'BN' => 'BN',
                'TN' => 'TN',
                default => $station,
            };
        }

        return '—';
    }

    public static function getAssignedDriverStation(Vehicle $record): string
    {
        $driver = self::getShiftDriver($record)
            ?? $record->getDriverForToday()
            ?? $record->driver
            ?? $record->evenDriver
            ?? $record->oddDriver;

        $station = $driver?->station instanceof OnDutyLocation
            ? $driver->station->value
            : ($driver?->station ? (string) $driver->station : null);

        if (! $station && ! empty($record->driver_station) && $record->driver_station !== 'OTHER') {
            $station = (string) $record->driver_station;
        }

        if ($station) {
            return match (strtoupper($station)) {
                'NBA' => 'NB',
                'BN' => 'BN',
                'TN' => 'TN',
                default => $station,
            };
        }

        return 'OTHER';
    }

    public static function resolveVehicleLocationGroup(Vehicle $vehicle): string
    {
        // Dùng đúng chuyến đang hiển thị trên dòng (active_trip) để nhóm và dòng luôn nhất quán.
        $activeTrip = $vehicle->active_trip;

        // Xe thuê ngoài: mỗi dòng đại diện cho 1 chuyến (không có GPS/tài xế nội bộ),
        // nên luôn gom theo điểm đến của chính chuyến đó kể cả khi đã Hoàn thành;
        // nếu chuyến chưa có điểm đến thì fallback theo điểm đi / khu vực đơn trước khi xét biển số.
        if ($vehicle->isRent()) {
            if ($activeTrip !== null && $activeTrip->status !== TripStatus::Cancelled) {
                $destStation = self::resolveStationFromTripDestination($activeTrip);
                if ($destStation !== null) {
                    return $destStation;
                }

                $originStation = self::resolveStationFromTripOriginOrArea($activeTrip);
                if ($originStation !== null) {
                    return $originStation;
                }
            }
        } elseif (
            // Xe công ty — Ưu tiên 1: điểm đến của các đơn trong chuyến đang chạy
            // (chuyến đã kết thúc/đã huỷ thì không dùng điểm đến nữa để rơi sang GPS/điểm trực).
            // Đã giao xong điểm cuối (Delivered) mà chưa bấm Kết thúc: xe có thể chạy rỗng đi nơi khác -> theo GPS.
            $activeTrip !== null
            && $activeTrip->status !== TripStatus::Cancelled
            && $activeTrip->status !== TripStatus::Completed
            && ! self::isDeliveredAwaitingEnd($activeTrip)
            && ! $activeTrip->hasEnded()
        ) {
            $destStation = self::resolveStationFromTripDestination($activeTrip);
            if ($destStation !== null) {
                return $destStation;
            }
        }

        // Ưu tiên 2: chuyến/đơn không có điểm đến -> dùng vị trí GPS hiện tại.
        $gpsStation = self::resolveStationFromGps($vehicle);
        if ($gpsStation !== null) {
            return $gpsStation;
        }

        // Fallback 1: Điểm trực của tài xế (users.station)
        $driverStation = self::getAssignedDriverStation($vehicle);
        if ($driverStation !== 'OTHER' && $driverStation !== '—' && ! empty($driverStation)) {
            return $driverStation;
        }

        // Fallback 2: Tiền tố biển số xe (20 -> TN, 99 -> BN, 29/30 -> NB)
        $prefix = substr($vehicle->plate_number ?? '', 0, 2);
        $prefixStation = match ($prefix) {
            '20' => 'TN',
            '99' => 'BN',
            '29', '30' => 'NB',
            default => null,
        };
        if ($prefixStation !== null) {
            return $prefixStation;
        }

        return 'OTHER';
    }

    public static function resolveStationFromTripDestination(Trip $trip): ?string
    {
        // 1. Điểm giao của các đơn, xét theo thứ tự chuyến: đơn cuối cùng trước,
        // trong mỗi đơn lấy điểm giao cuối (sequence lớn nhất).
        $orders = $trip->orders
            ->sortBy(fn (Order $order): int => $order->planned_loading_at?->getTimestamp() ?? PHP_INT_MAX)
            ->values();

        foreach ($orders->reverse() as $order) {
            foreach ($order->deliveryPoints->sortByDesc('sequence') as $dp) {
                $station = self::mapLocationOrAddressToStation($dp->location, $dp->address);
                if ($station !== null) {
                    return $station;
                }
            }
        }

        // 2. Không có điểm giao nào map được -> dùng điểm kết thúc của chuyến.
        if ($trip->endLocation) {
            $station = self::mapLocationOrAddressToStation($trip->endLocation, $trip->endLocation->address);
            if ($station !== null) {
                return $station;
            }
        }

        // 3. Không có điểm đến -> trả null để nơi gọi fallback sang GPS.
        return null;
    }

    /**
     * Fallback khu vực từ điểm lấy hàng (pickupLocation / startLocation) hoặc khu vực đơn hàng (orders.area)
     * khi chuyến xe thuê chưa nhập điểm đến.
     */
    public static function resolveStationFromTripOriginOrArea(Trip $trip): ?string
    {
        $orders = $trip->orders
            ->sortBy(fn (Order $order): int => $order->planned_loading_at?->getTimestamp() ?? PHP_INT_MAX)
            ->values();

        foreach ($orders as $order) {
            $station = self::mapLocationOrAddressToStation($order->pickupLocation, $order->pickup_address);
            if ($station !== null) {
                return $station;
            }
        }

        if ($trip->startLocation) {
            $station = self::mapLocationOrAddressToStation($trip->startLocation, $trip->startLocation->address);
            if ($station !== null) {
                return $station;
            }
        }

        foreach ($orders as $order) {
            $areaCode = strtoupper((string) ($order->area?->code ?? ''));
            $station = match ($areaCode) {
                'NBA', 'NB' => 'NB',
                'BN' => 'BN',
                'TN', 'NBO' => 'TN',
                'PROVINCE' => 'Province',
                default => null,
            };
            if ($station !== null) {
                return $station;
            }
        }

        return null;
    }

    public static function mapLocationOrAddressToStation(?Location $location, ?string $address): ?string
    {
        if ($location) {
            $areaCode = $location->area?->code;
            if ($areaCode === 'NBA') {
                return 'NB';
            }
            if ($areaCode === 'BN') {
                return 'BN';
            }
            if (in_array($areaCode, ['TN', 'NBO'], true)) {
                return 'TN';
            }
            if ($areaCode === 'PROVINCE') {
                return 'Province';
            }

            $locCode = strtoupper($location->code ?? '');
            if (in_array($locCode, ['ACSV', 'NCTS', 'ALSC', 'DHL', 'ALSW', 'ASG', 'NBA'], true)) {
                return 'NB';
            }
            if (in_array($locCode, ['SEV', 'ALSB', 'SDV', 'ASGS', 'BN'], true)) {
                return 'BN';
            }
            if (in_array($locCode, ['SEVT', 'ALST', 'TN'], true)) {
                return 'TN';
            }

            $address = $address ?: $location->address;
        }

        if (! empty($address)) {
            if (str_contains($address, 'Thái Nguyên') || str_contains($address, 'Phổ Yên') || str_contains($address, 'Sông Công')) {
                return 'TN';
            }
            if (str_contains($address, 'Bắc Ninh') || str_contains($address, 'Yên Phong') || str_contains($address, 'Quế Võ') || str_contains($address, 'Từ Sơn') || str_contains($address, 'Tiên Du') || str_contains($address, 'Thuận Thành')) {
                return 'BN';
            }
            if (str_contains($address, 'Hà Nội') || str_contains($address, 'Nội Bài') || str_contains($address, 'Sóc Sơn') || str_contains($address, 'Mê Linh') || str_contains($address, 'Đông Anh')) {
                return 'NB';
            }

            return 'Province';
        }

        return null;
    }

    public static function resolveStationFromGps(Vehicle $record): ?string
    {
        $addr = $record->gps_address;
        if (! empty($addr)) {
            if (str_contains($addr, 'Thái Nguyên') || str_contains($addr, 'Phổ Yên') || str_contains($addr, 'Sông Công')) {
                return 'TN';
            }
            if (str_contains($addr, 'Bắc Ninh') || str_contains($addr, 'Yên Phong') || str_contains($addr, 'Quế Võ') || str_contains($addr, 'Từ Sơn') || str_contains($addr, 'Tiên Du') || str_contains($addr, 'Thuận Thành')) {
                return 'BN';
            }
            if (str_contains($addr, 'Hà Nội') || str_contains($addr, 'Nội Bài') || str_contains($addr, 'Sóc Sơn') || str_contains($addr, 'Mê Linh') || str_contains($addr, 'Đông Anh')) {
                return 'NB';
            }
        }

        $lat = (float) $record->gps_lat;
        $lng = (float) $record->gps_lng;
        if ($lat !== 0.0 && $lng !== 0.0) {
            if ($lat > 21.35 && $lat < 21.85 && $lng > 105.5 && $lng < 106.1) {
                return 'TN';
            }
            if ($lat > 21.05 && $lat < 21.35 && $lng > 105.95 && $lng < 106.3) {
                return 'BN';
            }
            if ($lat > 20.95 && $lat < 21.4 && $lng > 105.6 && $lng < 105.95) {
                return 'NB';
            }

            return 'Province';
        }

        if (! empty($addr)) {
            return 'Province';
        }

        return null;
    }

    private static function getOpenShift(User $driver): ?DriverShift
    {
        return $driver->relationLoaded('driverShifts')
            ? $driver->driverShifts
                ->filter(fn (DriverShift $s) => $s->start_time && $s->start_time->lte(now()) && $s->end_time === null)
                ->sortByDesc('start_time')
                ->first()
            : $driver->driverShifts()
                ->where('start_time', '<=', now())
                ->whereNull('end_time')
                ->latest('start_time')
                ->first();
    }

    public static function getShiftLabel(Vehicle $record): string
    {
        $driver = self::getShiftDriver($record);

        if ($driver === null) {
            return '—';
        }

        // Chỉ hiển thị ca làm hiện tại của tài xế đang chạy xe này
        $activeShift = self::getOpenShift($driver);

        if ($activeShift?->shift_type) {
            return match ($activeShift->shift_type) {
                ShiftType::MorningHalf => 'X/2',
                ShiftType::NightHalf => 'Y/2',
                ShiftType::Full => 'X',
                default => 'X',
            };
        }

        return '—';
    }

    public function getTitle(): string
    {
        return match ($this->activeTab) {
            'duty' => 'Tổng hợp ca trực lái xe',
            'rent' => 'Kiểm soát xe thuê',
            'plan' => 'Kế hoạch đơn chưa gán lái, xe',
            'bdsc_plan' => 'Kế hoạch BDSC',
            default => 'Kiểm soát tình trạng xe',
        };
    }

    public function switchTab(string $tab): void
    {
        $this->activeTab = in_array($tab, ['vehicles', 'rent', 'duty', 'plan', 'bdsc_plan'], true) ? $tab : 'vehicles';

        if ($this->activeTab === 'rent') {
            $this->activeOwnerType = 'rent';
        } elseif ($this->activeTab === 'vehicles') {
            $this->activeOwnerType = 'company';
        }
    }

    public function filterDutyStation(string $value): void
    {
        $this->dutyStationFilter = $value;
    }

    private const DUTY_SORT_COLUMNS = ['trip_count', 'km_loaded', 'km_empty', 'total_km', 'wait_minutes'];

    public function sortDutyTable(string $column): void
    {
        if (! in_array($column, self::DUTY_SORT_COLUMNS, true)) {
            return;
        }

        if ($this->dutySortBy === $column) {
            $this->dutySortDirection = $this->dutySortDirection === 'desc' ? 'asc' : 'desc';
        } else {
            $this->dutySortBy = $column;
            $this->dutySortDirection = 'desc';
        }
    }

    /**
     * @return array{stations: list<array<string, mixed>>, grand: array<string, int>}
     */
    public function getDutySummaryData(): array
    {
        $drivers = User::role('driver')->where('is_active', true)->get();
        $openShifts = DriverShift::query()
            ->whereNull('end_time')
            ->whereIn('driver_id', $drivers->modelKeys())
            ->get()
            ->unique('driver_id')
            ->keyBy('driver_id');

        $stations = [];
        $grandTotal = 0;
        $grandWorkingTtl = 0;
        $grandFull = 0;
        $grandMorningHalf = 0;
        $grandNightHalf = 0;
        $grandOff = 0;

        foreach (OnDutyLocation::cases() as $station) {
            $stationDrivers = $drivers->filter(fn ($d) => $d->station === $station);
            $total = $stationDrivers->count();
            if ($total === 0) {
                continue;
            }

            $full = 0;
            $morningHalf = 0;
            $nightHalf = 0;
            $workingDriverIds = [];

            foreach ($stationDrivers as $driver) {
                $shift = $openShifts->get($driver->id);

                if ($shift) {
                    $workingDriverIds[] = $driver->id;

                    match ($shift->shift_type) {
                        ShiftType::Full => $full++,
                        ShiftType::MorningHalf => $morningHalf++,
                        ShiftType::NightHalf => $nightHalf++,
                    };
                }
            }

            $workingTtl = $full + $morningHalf + $nightHalf;
            $workingDrivers = count(array_unique($workingDriverIds));
            $off = $total - $workingDrivers;

            $grandTotal += $total;
            $grandWorkingTtl += $workingTtl;
            $grandFull += $full;
            $grandMorningHalf += $morningHalf;
            $grandNightHalf += $nightHalf;
            $grandOff += $off;

            $stations[] = [
                'label' => $station->getLabel(),
                'color' => $station->getColor(),
                'total' => $total,
                'working_ttl' => $workingTtl,
                'full' => $full,
                'morning_half' => $morningHalf,
                'night_half' => $nightHalf,
                'off' => $off,
            ];
        }

        return [
            'stations' => $stations,
            'grand' => [
                'total' => $grandTotal,
                'working_ttl' => $grandWorkingTtl,
                'full' => $grandFull,
                'morning_half' => $grandMorningHalf,
                'night_half' => $grandNightHalf,
                'off' => $grandOff,
            ],
        ];
    }

    /**
     * @return Collection<int, User>
     */
    public function getDutyDriverRows(): Collection
    {
        [$shiftStart, $shiftEnd] = self::getShiftWindow();
        $runningValues = array_map(fn (TripStatus $s) => $s->value, self::runningTripStatuses());

        $drivers = User::query()
            ->role('driver')
            ->whereHas('driverShifts', fn ($q) => $q->whereNull('end_time'))
            ->where('is_active', true)
            ->when($this->dutyStationFilter !== 'all', fn ($q) => $q->where('station', $this->dutyStationFilter))
            ->orderBy('station')
            ->orderBy('name')
            ->get();

        if ($drivers->isEmpty()) {
            return collect();
        }

        $driverIds = $drivers->modelKeys();

        // Batch load toàn bộ ca đang mở, chuyến trong ca và xe đang gán để tránh N+1 theo từng tài xế.
        $shiftsByDriver = DriverShift::query()
            ->whereIn('driver_id', $driverIds)
            ->whereNull('end_time')
            ->orderByDesc('start_time')
            ->get()
            ->unique('driver_id')
            ->keyBy('driver_id');

        $tripsByDriver = Trip::query()
            ->whereIn('driver_id', $driverIds)
            ->whereNotIn('status', [TripStatus::Pending->value, TripStatus::Cancelled->value])
            ->where(function (Builder $q) use ($shiftStart, $shiftEnd, $runningValues) {
                $q->whereIn('status', $runningValues)
                    ->orWhereBetween('started_at', [$shiftStart, $shiftEnd])
                    ->orWhereBetween('completed_at', [$shiftStart, $shiftEnd]);
            })
            ->with('vehicle')
            ->orderByDesc('started_at')
            ->get()
            ->groupBy('driver_id');

        // Lần bấm nút gần nhất của lái xe (mọi mốc trừ "Kết thúc xe") để tính thời gian ngồi chờ.
        $lastPressByDriver = TripCheckpoint::query()
            ->whereIn('driver_id', $driverIds)
            ->where('checkpoint_type', '!=', CheckpointType::End->value)
            ->groupBy('driver_id')
            ->selectRaw('driver_id, MAX(occurred_at) as last_pressed_at')
            ->pluck('last_pressed_at', 'driver_id');

        $shiftVehicleIds = $shiftsByDriver->pluck('vehicle_id')->filter()->unique()->values();

        $allRelevantVehicles = Vehicle::query()
            ->where(function (Builder $q) use ($driverIds, $shiftVehicleIds): void {
                $q->whereIn('current_driver_id', $driverIds)
                    ->when($shiftVehicleIds->isNotEmpty(), fn (Builder $vq) => $vq->orWhereIn('id', $shiftVehicleIds));
            })
            ->orderBy('id')
            ->get();

        $vehiclesByDriver = $allRelevantVehicles
            ->whereIn('current_driver_id', $driverIds)
            ->unique('current_driver_id')
            ->keyBy('current_driver_id');

        $vehiclesById = $allRelevantVehicles->keyBy('id');

        $rows = $drivers->map(function (User $driver) use ($shiftStart, $shiftEnd, $shiftsByDriver, $tripsByDriver, $vehiclesByDriver, $vehiclesById, $lastPressByDriver) {
            /** @var DriverShift|null $shift */
            $shift = $shiftsByDriver->get($driver->id);
            $windowTrips = $tripsByDriver->get($driver->id, collect());

            $isShiftInCurrentWindow = ShiftScheduleService::isStartTimeInWindow($shift?->start_time, $shiftStart, $shiftEnd);

            $tripCount = $windowTrips->count();
            $kmLoaded = $windowTrips->isNotEmpty()
                ? (float) $windowTrips->sum('total_km_loaded')
                : ($isShiftInCurrentWindow ? (float) ($shift?->total_km_loaded ?? 0) : 0.0);
            $kmEmpty = $windowTrips->isNotEmpty()
                ? (float) $windowTrips->sum('total_km_empty')
                : ($isShiftInCurrentWindow ? (float) ($shift?->total_km_empty ?? 0) : 0.0);
            $totalKm = $windowTrips->isNotEmpty()
                ? (float) $windowTrips->sum('total_km')
                : ($isShiftInCurrentWindow ? (float) ($shift?->total_km ?? 0) : 0.0);

            $vehicle = $vehiclesByDriver->get($driver->id)
                ?? $windowTrips->first()?->vehicle;

            $hasSwap = $windowTrips->contains(fn (Trip $t): bool => $t->end_km !== null
                && ($t->status === TripStatus::DriverSwap || $t->status === TripStatus::DriverSwap->value));

            $plate = $vehicle?->plate_number ?: '—';
            if ($hasSwap && $plate !== '—') {
                $plate .= ' (đảo lái)';
            }

            $shiftVehicle = $shift?->vehicle_id ? $vehiclesById->get($shift->vehicle_id) : null;

            $driver->station_display = $driver->station?->getLabel() ?? '—';
            $driver->plate = $plate;
            $driver->shift_vehicle_plate = $shiftVehicle?->plate_number ?: '—';
            $driver->shift_label = match ($shift?->shift_type) {
                ShiftType::Full => 'X',
                ShiftType::MorningHalf => 'X/2',
                ShiftType::NightHalf => 'Y/2',
                default => '—',
            };
            $driver->has_active_shift = $shift !== null;
            $driver->is_stale_shift = $shift !== null && ! $isShiftInCurrentWindow;
            $driver->trip_count = $tripCount;
            $driver->km_loaded = $kmLoaded;
            $driver->km_empty = $kmEmpty;
            $driver->total_km = $totalKm;
            $driver->start_time = $shift?->start_time;
            $driver->end_time = $shift?->end_time;

            // Vào ca cũng là một lần bấm nút: lấy mốc muộn hơn giữa lúc vào ca và checkpoint gần nhất.
            $lastPressedAt = collect([
                $shift?->start_time,
                isset($lastPressByDriver[$driver->id]) ? Carbon::parse($lastPressByDriver[$driver->id]) : null,
            ])->filter()->max();
            $driver->last_pressed_at = $lastPressedAt;
            $driver->wait_minutes = $lastPressedAt ? (int) max(0, $lastPressedAt->diffInMinutes(now())) : null;

            return $driver;
        });

        $needle = trim($this->dutySearch);
        if ($needle !== '') {
            $needleLower = mb_strtolower($needle);
            $needleAscii = mb_strtolower(Str::ascii($needle));

            $rows = $rows->filter(function (User $driver) use ($needleLower, $needleAscii): bool {
                $haystack = implode(' ', array_filter([
                    (string) $driver->name,
                    (string) ($driver->employee_code ?? ''),
                    (string) ($driver->phone ?? ''),
                    (string) ($driver->plate ?? ''),
                    (string) ($driver->shift_vehicle_plate ?? ''),
                    (string) ($driver->station_display ?? ''),
                    (string) ($driver->shift_label ?? ''),
                ]));

                return str_contains(mb_strtolower($haystack), $needleLower)
                    || str_contains(mb_strtolower(Str::ascii($haystack)), $needleAscii);
            })->values();
        }

        if (in_array($this->dutySortBy, self::DUTY_SORT_COLUMNS, true)) {
            $col = $this->dutySortBy;
            $desc = $this->dutySortDirection === 'desc';

            return $rows->sort(function (User $a, User $b) use ($col, $desc): int {
                $valA = (float) ($a->{$col} ?? 0);
                $valB = (float) ($b->{$col} ?? 0);

                if ($valA !== $valB) {
                    return $desc ? ($valB <=> $valA) : ($valA <=> $valB);
                }

                return strcmp((string) $a->name, (string) $b->name);
            })->values();
        }

        return $rows;
    }
}
