<?php

namespace App\Models;

use App\Enums\CheckpointType;
use App\Enums\DriverWorkShift;
use App\Enums\OrderStatus;
use App\Enums\TripStatus;
use App\Enums\VehicleOwnerType;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Filament\Widgets\VehicleKmOverChartWidget;
use App\Models\Concerns\LogsChanges;
use App\Services\Shift\ShiftScheduleService;
use App\Services\Vehicle\TransportCardsCache;
use Carbon\CarbonInterface;
use Database\Factories\VehicleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** @use HasFactory<VehicleFactory> */
class Vehicle extends Model
{
    use HasFactory;
    use LogsChanges;

    private ?Trip $frozenActiveTrip = null;

    private bool $hasFrozenActiveTrip = false;

    protected $attributes = [
        'km_limit' => VehicleKmOverChartWidget::KM_LIMIT,
        'current_mileage' => 10000,
    ];

    protected static function booted(): void
    {
        static::creating(function (Vehicle $vehicle) {
            if ($vehicle->monthly_start_km === null && $vehicle->current_mileage !== null) {
                $vehicle->monthly_start_km = $vehicle->current_mileage;
            }
        });

        static::saved(function (Vehicle $vehicle) {
            if ($vehicle->wasChanged('even_driver_id')) {
                $oldDriverId = $vehicle->getOriginal('even_driver_id');
                if ($oldDriverId && $oldDriverId !== $vehicle->even_driver_id) {
                    User::where('id', $oldDriverId)->where('vehicle_id', $vehicle->id)->update(['vehicle_id' => null]);
                }
                if ($vehicle->even_driver_id) {
                    User::where('id', $vehicle->even_driver_id)->update([
                        'vehicle_id' => $vehicle->id,
                        'work_shift' => DriverWorkShift::Even->value,
                    ]);
                }
            }

            if ($vehicle->wasChanged('odd_driver_id')) {
                $oldDriverId = $vehicle->getOriginal('odd_driver_id');
                if ($oldDriverId && $oldDriverId !== $vehicle->odd_driver_id) {
                    User::where('id', $oldDriverId)->where('vehicle_id', $vehicle->id)->update(['vehicle_id' => null]);
                }
                if ($vehicle->odd_driver_id) {
                    User::where('id', $vehicle->odd_driver_id)->update([
                        'vehicle_id' => $vehicle->id,
                        'work_shift' => DriverWorkShift::Odd->value,
                    ]);
                }
            }

            if ($vehicle->wasRecentlyCreated || $vehicle->wasChanged([
                'status',
                'plate_number',
                'vehicle_type',
                'load_capacity',
                'type',
                'current_driver_id',
                'even_driver_id',
                'odd_driver_id',
                'dangerous_goods_permit_number',
                'dangerous_goods_permit_expiry_date',
            ])) {
                TransportCardsCache::clear();
            }
        });
    }

    /**
     * Trả xe về trạng thái Sẵn sàng nếu không còn đơn hàng hoặc chuyến không hàng nào đang hoạt động.
     */
    public static function syncIdleStatus(?int $vehicleId, ?int $excludeTripId = null): void
    {
        if (! $vehicleId) {
            return;
        }

        $hasActiveOrders = Order::query()
            ->whereHas('trip', function (Builder $q) use ($vehicleId, $excludeTripId): void {
                $q->where('vehicle_id', $vehicleId)
                    ->when($excludeTripId, fn (Builder $tq) => $tq->where('id', '!=', $excludeTripId))
                    ->whereNotIn('status', [
                        TripStatus::Completed->value,
                        TripStatus::Cancelled->value,
                        TripStatus::DriverSwap->value,
                    ]);
            })
            ->whereIn('status', [
                OrderStatus::Assigned->value,
                OrderStatus::Sent->value,
                OrderStatus::InTransit->value,
            ])
            ->exists();

        $hasActiveEmptyRun = Trip::query()
            ->where('vehicle_id', $vehicleId)
            ->when($excludeTripId, fn (Builder $q) => $q->where('id', '!=', $excludeTripId))
            ->where('is_empty_run', true)
            ->whereIn('status', [
                TripStatus::Started->value,
                TripStatus::ArrivedPickup->value,
                TripStatus::Delivering->value,
                TripStatus::ArrivedDelivery->value,
                TripStatus::ReturnTrip->value,
            ])
            ->exists();

        // Chuyến đã đảo lái còn đơn chưa giao xong: hàng vẫn trên xe, xe chưa rảnh.
        $hasPendingHandover = Trip::getPendingHandoverTripForVehicle($vehicleId, $excludeTripId) !== null;

        if (! $hasActiveOrders && ! $hasActiveEmptyRun && ! $hasPendingHandover) {
            $updated = self::where('id', $vehicleId)
                ->where('status', VehicleStatus::Running->value)
                ->update(['status' => VehicleStatus::On->value]);

            if ($updated > 0) {
                TransportCardsCache::clear();
            }
        }
    }

    protected $fillable = [
        'plate_number',
        'registration_number',
        'vehicle_type',
        'owner',
        'make',
        'model_year',
        'load_capacity',
        'total_weight',
        'cargo_volume',
        'box_length',
        'box_width',
        'box_height',
        'door_count',
        'fuel_type',
        'current_mileage',
        'monthly_start_km',
        'km_limit',
        'gps_lat',
        'gps_lng',
        'gps_speed',
        'car_status',
        'idle_engine_since',
        'gps_direction',
        'gps_address',
        'last_gps_update',
        'current_driver_id',
        'even_driver_id',
        'odd_driver_id',
        'external_driver_name',
        'is_active',
        'status',
        'off_reason',
        'type',
        'notes',
        'dangerous_goods_permit_number',
        'dangerous_goods_permit_issue_date',
        'dangerous_goods_permit_expiry_date',
        'dangerous_goods_permit_image',
    ];

    protected function casts(): array
    {
        return [
            'model_year' => 'integer',
            'load_capacity' => 'decimal:2',
            'total_weight' => 'decimal:2',
            'cargo_volume' => 'decimal:2',
            'box_length' => 'integer',
            'box_width' => 'integer',
            'box_height' => 'integer',
            'current_mileage' => 'decimal:2',
            'monthly_start_km' => 'decimal:2',
            'km_limit' => 'integer',
            'gps_lat' => 'decimal:7',
            'gps_lng' => 'decimal:7',
            'gps_speed' => 'decimal:2',
            'gps_direction' => 'integer',
            'last_gps_update' => 'datetime',
            'idle_engine_since' => 'datetime',
            'is_active' => 'boolean',
            'vehicle_type' => VehicleType::class,
            'status' => VehicleStatus::class,
            'type' => VehicleOwnerType::class,
            'dangerous_goods_permit_issue_date' => 'date',
            'dangerous_goods_permit_expiry_date' => 'date',
        ];
    }

    /**
     * @return array{status: 'valid'|'expiring_soon'|'expired'|'missing', label: string, color: string, days_remaining: ?int, formatted_date: ?string}
     */
    public function getDangerousGoodsPermitStatus(): array
    {
        return User::calculateExpiryStatus($this->dangerous_goods_permit_expiry_date, 'GP Hàng nguy hiểm');
    }

    public function hasExpiredDangerousGoodsPermit(): bool
    {
        return $this->getDangerousGoodsPermitStatus()['status'] === 'expired';
    }

    public function hasExpiringSoonDangerousGoodsPermit(): bool
    {
        return $this->getDangerousGoodsPermitStatus()['status'] === 'expiring_soon';
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'current_driver_id');
    }

    public function evenDriver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'even_driver_id');
    }

    public function oddDriver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'odd_driver_id');
    }

    public function drivers(): HasMany
    {
        return $this->hasMany(User::class, 'vehicle_id');
    }

    public function getDriverForShift(DriverWorkShift $shift): ?User
    {
        $driver = $shift === DriverWorkShift::Even
            ? ($this->evenDriver ?? $this->drivers->firstWhere('work_shift', DriverWorkShift::Even))
            : ($this->oddDriver ?? $this->drivers->firstWhere('work_shift', DriverWorkShift::Odd));

        return ($driver && (bool) $driver->is_active) ? $driver : null;
    }

    public function getDriverForToday(): ?User
    {
        $shift = ShiftScheduleService::determineShift();
        $driver = $this->getDriverForShift($shift) ?? $this->driver;

        return ($driver && (bool) $driver->is_active) ? $driver : null;
    }

    public function trips(): HasMany
    {
        return $this->hasMany(Trip::class, 'vehicle_id');
    }

    public function driverShifts(): HasManyThrough
    {
        return $this->hasManyThrough(DriverShift::class, Trip::class, 'vehicle_id', 'id', 'id', 'shift_id');
    }

    public function selectedShifts(): HasMany
    {
        return $this->hasMany(DriverShift::class, 'vehicle_id');
    }

    public function orders(): HasManyThrough
    {
        return $this->hasManyThrough(Order::class, Trip::class, 'vehicle_id', 'trip_id', 'id', 'id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(VehicleDocument::class);
    }

    public function maintenanceJobs(): HasMany
    {
        return $this->hasMany(VehicleMaintenanceJob::class);
    }

    public function latestMaintenance(): HasOne
    {
        return $this->hasOne(VehicleMaintenanceJob::class)
            ->where('status', 'completed')
            ->latest('completed_at');
    }

    public function getVehicleTypeLabel(): string
    {
        $vehicleType = $this->vehicle_type;

        return $vehicleType instanceof VehicleType
            ? $vehicleType->getLabel()
            : 'Khác';
    }

    public function getStatusLabel(): string
    {
        $status = $this->status;

        return $status instanceof VehicleStatus
            ? $status->getLabel()
            : 'Không xác định';
    }

    public function getStatusColor(): string
    {
        $status = $this->status;

        if (! $status instanceof VehicleStatus) {
            return 'gray';
        }

        $color = $status->getColor();

        return is_string($color) ? $color : 'gray';
    }

    public function getTypeLabel(): string
    {
        $type = $this->type;

        return $type instanceof VehicleOwnerType
            ? $type->getLabel()
            : 'Khác';
    }

    public function isRent(): bool
    {
        return $this->type === VehicleOwnerType::Rent
            || $this->type === VehicleOwnerType::Rent->value
            || $this->type === 'rent';
    }

    public function isCompany(): bool
    {
        return $this->type === VehicleOwnerType::Company
            || $this->type === VehicleOwnerType::Company->value
            || $this->type === 'company';
    }

    /**
     * Xe có tính KM over (định mức km/kỳ): xe công ty không thuộc ASGT; xe ASGT và xe thuê ngoài không theo dõi.
     */
    public function tracksKmOver(): bool
    {
        return $this->isCompany() && mb_strtoupper(trim((string) $this->owner)) !== 'ASGT';
    }

    /**
     * Đóng băng kết quả active_trip trên instance hiện tại để tránh tính lại nhiều lần trong một chu kỳ render.
     */
    public function freezeActiveTrip(): void
    {
        $this->frozenActiveTrip = $this->getActiveTripAttribute();
        $this->hasFrozenActiveTrip = true;
    }

    /**
     * Bản sao của xe chỉ mang đúng 1 chuyến: bảng Xe thuê hiện mỗi chuyến 1 dòng mà vẫn dùng lại các helper theo xe.
     */
    public function forTripRow(Trip $trip): static
    {
        $row = clone $this;
        $row->setRelation('trips', new Collection([$trip]));
        $row->frozenActiveTrip = $trip;
        $row->hasFrozenActiveTrip = true;

        return $row;
    }

    public function setRelation($relation, $value): static
    {
        if ($relation === 'trips') {
            $this->hasFrozenActiveTrip = false;
            $this->frozenActiveTrip = null;
        }

        return parent::setRelation($relation, $value);
    }

    public function getActiveTripAttribute(): ?Trip
    {
        if ($this->hasFrozenActiveTrip) {
            return $this->frozenActiveTrip;
        }

        if ($this->relationLoaded('trips')) {
            $trips = $this->trips;

            if ($trips->isEmpty()) {
                return null;
            }

            [$shiftStart, $shiftEnd] = ShiftScheduleService::getShiftWindow();
            $isRent = null;
            $bestPaused = null;
            $bestInProgress = null;
            $bestPending = null;

            foreach ($trips as $t) {
                if ($t->status === TripStatus::Cancelled) {
                    continue;
                }

                if ($t->is_bdsc && $t->driver_id === null) {
                    continue;
                }

                // 0. ƯU TIÊN CAO NHẤT: Bất kỳ chuyến nào của xe đang bị Tạm dừng (Báo sai Km chưa xử lý)
                if ($t->isPaused()) {
                    if ($bestPaused === null || $t->id > $bestPaused->id) {
                        $bestPaused = $t;
                    }

                    continue;
                }

                // Khi đã có chuyến Tạm dừng, chỉ cần tìm thêm chuyến Tạm dừng id lớn hơn.
                if ($bestPaused !== null) {
                    continue;
                }

                // 2. Chuyến tiếp theo đang chờ chạy (Pending) trong ca 08:00 -> 08:00 (xe thuê ngoài lấy toàn bộ)
                if ($t->status === TripStatus::Pending) {
                    $isRent ??= $this->isRent();
                    $inShift = $isRent
                        || ($t->started_at && $t->started_at->between($shiftStart, $shiftEnd))
                        || ($t->created_at && $t->created_at->between($shiftStart, $shiftEnd));

                    if ($inShift && ($bestPending === null || $t->id < $bestPending->id)) {
                        $bestPending = $t;
                    }

                    continue;
                }

                if ($t->hasEnded()) {
                    continue;
                }

                // 1. Chuyến đang chạy thực tế (từ đã bắt đầu đến hoàn thành nhưng chưa kết thúc/end)
                $matchesInProgress = in_array($t->status, [
                    TripStatus::Started,
                    TripStatus::ArrivedPickup,
                    TripStatus::Delivering,
                    TripStatus::ArrivedDelivery,
                    TripStatus::Delivered,
                    TripStatus::DriverSwap,
                    TripStatus::ReturnTrip,
                ], true) || (
                    $t->status === TripStatus::Completed && (
                        ($t->completed_at && $t->completed_at->between($shiftStart, $shiftEnd))
                        || ($t->started_at && $t->started_at->between($shiftStart, $shiftEnd))
                        || ($t->created_at && $t->created_at->between($shiftStart, $shiftEnd))
                    )
                );

                if ($matchesInProgress && ($bestInProgress === null || $t->id > $bestInProgress->id)) {
                    $bestInProgress = $t;
                }
            }

            return $bestPaused ?? $bestInProgress ?? $bestPending;
        }

        [$shiftStart, $shiftEnd] = ShiftScheduleService::getShiftWindow();

        // Khi relation chưa được eager-load:
        // 0. Ưu tiên chuyến đang bị Tạm dừng (Báo sai Km)
        $pausedTrip = $this->trips()
            ->where('status', '!=', TripStatus::Cancelled->value)
            ->where(function (Builder $q) {
                $q->where('is_bdsc', false)->orWhereNotNull('driver_id');
            })
            ->where(function (Builder $q) {
                $q->where('is_paused', true)
                    ->orWhereHas('kmReports', fn ($kr) => $kr->where('status', 'pending'));
            })
            ->latest('id')
            ->first();

        if ($pausedTrip !== null) {
            return $pausedTrip;
        }

        // 1. Tìm chuyến đang chạy thực tế
        $inProgressTrip = $this->trips()
            ->whereNotIn('status', [TripStatus::Cancelled->value, TripStatus::Pending->value])
            ->where(function (Builder $q) {
                $q->where('is_bdsc', false)->orWhereNotNull('driver_id');
            })
            ->whereDoesntHave('checkpoints', fn (Builder $q) => $q->where('checkpoint_type', CheckpointType::End->value))
            ->where(function (Builder $q) use ($shiftStart, $shiftEnd) {
                $q->whereIn('status', [
                    TripStatus::Started->value,
                    TripStatus::ArrivedPickup->value,
                    TripStatus::Delivering->value,
                    TripStatus::ArrivedDelivery->value,
                    TripStatus::Delivered->value,
                    TripStatus::DriverSwap->value,
                    TripStatus::ReturnTrip->value,
                ])->orWhere(function (Builder $sub) use ($shiftStart, $shiftEnd) {
                    $sub->where('status', TripStatus::Completed->value)
                        ->whereNull('end_km')
                        ->where(function (Builder $dateQ) use ($shiftStart, $shiftEnd) {
                            $dateQ->whereBetween('completed_at', [$shiftStart, $shiftEnd])
                                ->orWhereBetween('started_at', [$shiftStart, $shiftEnd])
                                ->orWhereBetween('created_at', [$shiftStart, $shiftEnd]);
                        });
                });
            })
            ->latest('id')
            ->first();

        if ($inProgressTrip !== null) {
            return $inProgressTrip;
        }

        // 2. Chuyến chờ chạy kế tiếp trong ca 08:00 -> 08:00 (xe thuê ngoài lấy toàn bộ chuyến Pending)
        return $this->trips()
            ->where('status', TripStatus::Pending->value)
            ->where(function (Builder $q) {
                $q->where('is_bdsc', false)->orWhereNotNull('driver_id');
            })
            ->when(! $this->isRent(), function (Builder $q) use ($shiftStart, $shiftEnd) {
                $q->where(function (Builder $sub) use ($shiftStart, $shiftEnd) {
                    $sub->whereBetween('started_at', [$shiftStart, $shiftEnd])
                        ->orWhereBetween('created_at', [$shiftStart, $shiftEnd]);
                });
            })
            ->oldest('id')
            ->first();
    }

    public function gpsLogs(): HasMany
    {
        return $this->hasMany(VehicleGpsLog::class);
    }

    /**
     * Lộ trình EUP của xe trong khoảng thời gian, theo thứ tự thời gian.
     *
     * @return Collection<int, VehicleGpsLog>
     */
    public function trackBetween(CarbonInterface $from, CarbonInterface $to): Collection
    {
        return $this->gpsLogs()
            ->whereBetween('recorded_at', [$from, $to])
            ->orderBy('recorded_at')
            ->get();
    }

    /**
     * Bỏ các trường GPS cập nhật liên tục; chỉ ghi thông tin xe, km và phân công lái xe.
     *
     * @return list<string>
     */
    protected function activityLoggedAttributes(): array
    {
        return [
            'plate_number', 'registration_number', 'vehicle_type', 'owner', 'type', 'load_capacity',
            'current_mileage', 'monthly_start_km', 'km_limit', 'current_driver_id', 'even_driver_id', 'odd_driver_id',
            'external_driver_name', 'is_active', 'status', 'off_reason', 'notes',
        ];
    }
}
