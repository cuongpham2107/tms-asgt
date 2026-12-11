<?php

namespace App\Filament\Resources\Orders\Actions\Concerns;

use App\Enums\CheckpointType;
use App\Enums\DriverWorkShift;
use App\Enums\LocationType;
use App\Enums\OrderStatus;
use App\Enums\Priority;
use App\Enums\TripStatus;
use App\Enums\VehicleOwnerType;
use App\Filament\Resources\Customers\Schemas\CustomerForm;
use App\Filament\Resources\Locations\Schemas\LocationForm;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use App\Models\Trip;
use App\Models\TripCheckpoint;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Notification\DriverNotificationService;
use App\Services\Order\OrderDispatchService;
use App\Services\Shift\ShiftScheduleService;
use App\Services\Vehicle\TransportCardsCache;
use Closure;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

abstract class CreatesOrderTransportCards
{
    public static function handleVehicleStateUpdated(Set $set, mixed $state): void
    {
        if ($state) {
            $vehicle = Vehicle::query()->with(['evenDriver', 'oddDriver', 'drivers'])->find($state);

            if ($vehicle?->isRent()) {
                $set('driver_id', null);

                return;
            }

            $selectedDriverId = $vehicle?->getDriverForToday()?->id;

            $set('driver_id', $selectedDriverId);
        } else {
            $set('driver_id', null);
        }
    }

    public static function handleDriverStateUpdated(Set $set, mixed $state): void
    {
        // Không tự động chọn lại xe khi chọn lái xe
    }

    public static function isRentVehicle(mixed $vehicle): bool
    {
        if (blank($vehicle)) {
            return false;
        }

        if ($vehicle instanceof Vehicle) {
            return $vehicle->isRent();
        }

        $vehicleModel = Vehicle::query()->select(['id', 'type'])->find($vehicle);

        return $vehicleModel?->isRent() ?? false;
    }

    public static function isDriverRequiredForVehicle(mixed $vehicleId): bool
    {
        if (blank($vehicleId)) {
            return false;
        }

        return ! static::isRentVehicle($vehicleId);
    }

    public static function clearTransportCardsCache(): void
    {
        TransportCardsCache::clear();
    }

    /**
     * Truy vấn các đơn hàng đang còn hiệu lực gắn với chuyến chưa hoàn thành/huỷ/đảo lái.
     */
    private static function activeOrdersWithTripsQuery(): EloquentBuilder
    {
        return Order::query()
            ->join('trips', 'orders.trip_id', '=', 'trips.id')
            ->whereIn('orders.status', [
                OrderStatus::Assigned->value,
                OrderStatus::Sent->value,
                OrderStatus::InTransit->value,
            ])
            ->whereNotIn('trips.status', [
                TripStatus::Completed->value,
                TripStatus::Cancelled->value,
                TripStatus::DriverSwap->value,
            ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function resolveDriverCards(): array
    {
        return Cache::remember(TransportCardsCache::DRIVER_KEY, now()->addMinutes(15), function (): array {
            $todayShift = ShiftScheduleService::determineShift();

            $drivers = User::query()
                ->role('driver')
                ->where('is_active', true)
                ->select([
                    'id',
                    'name',
                    'phone',
                    'email',
                    'work_shift',
                    'license_class',
                    'license_number',
                    'license_expiry_date',
                    'aviation_security_cert_number',
                    'aviation_security_cert_expiry_date',
                    'dangerous_goods_cert_number',
                    'dangerous_goods_cert_expiry_date',
                ])
                ->with([
                    'driverShifts' => fn ($query) => $query->latest('start_time')->limit(1),
                    'vehiclesAsDriver' => fn ($query) => $query->select('id', 'current_driver_id', 'plate_number', 'gps_lat', 'gps_lng'),
                ])
                ->orderBy('name')
                ->get();

            $driverIds = $drivers->pluck('id')->all();

            $activeOrdersByDriver = self::activeOrdersWithTripsQuery()
                ->whereIn('trips.driver_id', $driverIds)
                ->groupBy('trips.driver_id')
                ->selectRaw('trips.driver_id, count(*) as count')
                ->pluck('count', 'trips.driver_id');

            $totalTripsByDriver = Trip::query()
                ->whereIn('driver_id', $driverIds)
                ->groupBy('driver_id')
                ->selectRaw('driver_id, count(*) as count')
                ->pluck('count', 'driver_id');

            return $drivers
                ->map(function (User $driver) use ($todayShift, $activeOrdersByDriver, $totalTripsByDriver): array {
                    $latestShift = $driver->driverShifts->first();
                    $hasActiveShift = $latestShift && $latestShift->end_time === null;
                    $assignedVehicle = $driver->vehiclesAsDriver->first();
                    $activeOrders = (int) ($activeOrdersByDriver[$driver->id] ?? 0);
                    $totalTrips = (int) ($totalTripsByDriver[$driver->id] ?? 0);
                    $isAvailable = $activeOrders === 0;

                    $driverWorkShift = $driver->work_shift;
                    $isTodayShift = $driverWorkShift !== null && $driverWorkShift === $todayShift;

                    $shiftScheduleLabel = match ($driverWorkShift) {
                        DriverWorkShift::Even => 'Ca chẵn',
                        DriverWorkShift::Odd => 'Ca lẻ',
                        default => null,
                    };

                    $shiftScheduleText = $isTodayShift
                        ? "{$shiftScheduleLabel} · Hôm nay"
                        : ($shiftScheduleLabel ? "{$shiftScheduleLabel} · Nghỉ ca" : 'Chưa xếp ca');

                    $licenseStatus = $driver->getLicenseExpiryStatus();
                    $hasExpired = $driver->hasExpiredCertificates();

                    $driverLocation = null;
                    if ($assignedVehicle?->gps_lat && $assignedVehicle?->gps_lng) {
                        $driverLocation = self::findNearestLocation(
                            (float) $assignedVehicle->gps_lat,
                            (float) $assignedVehicle->gps_lng,
                        );
                    }

                    $badgeText = $hasExpired
                        ? '⛔ Giấy tờ hết hạn'
                        : ($isAvailable ? 'Sẵn sàng' : 'Đang chạy ('.$activeOrders.')');

                    $badgeClasses = $hasExpired
                        ? 'border border-red-200 bg-red-50 text-red-700 dark:border-red-900/40 dark:bg-red-950/30 dark:text-red-200'
                        : ($isAvailable
                            ? 'border border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-900/40 dark:bg-emerald-950/30 dark:text-emerald-200'
                            : 'border border-amber-200 bg-amber-50 text-amber-700 dark:border-amber-900/40 dark:bg-amber-950/30 dark:text-amber-200');

                    $statusDot = $hasExpired ? 'danger' : ($isAvailable ? 'success' : 'warning');

                    $isSuggested = ! $hasExpired && $isAvailable && ($hasActiveShift || $isTodayShift);
                    $shiftBonus = $isTodayShift ? 250 : ($driverWorkShift !== null ? -100 : 0);
                    $suggestionScore = ! $hasExpired && $isAvailable ? (($hasActiveShift ? 1000 : 500) + $shiftBonus) : 0;

                    $subtitleParts = array_filter([
                        $driver->phone ?: ($driver->email ?? ''),
                        $shiftScheduleLabel ? ($isTodayShift ? "{$shiftScheduleLabel} (Hôm nay)" : "{$shiftScheduleLabel} (Nghỉ ca)") : null,
                    ]);
                    $subtitle = implode(' · ', $subtitleParts);

                    return [
                        'value' => $driver->id,
                        'leading' => '👤',
                        'title' => $driver->name,
                        'subtitle' => $subtitle,
                        'badge' => $badgeText,
                        'badgeClasses' => $badgeClasses,
                        'statusDot' => $statusDot,
                        'details' => array_values(array_filter([
                            ['icon' => 'heroicon-m-calendar-days', 'label' => 'Lịch ca', 'value' => $shiftScheduleText],
                            ['icon' => 'heroicon-m-identification', 'label' => 'GPLX', 'value' => $driver->license_class ? ($driver->license_class.($driver->license_number ? ' · '.$driver->license_number : '').' ('.$licenseStatus['label'].')') : 'Chưa cập nhật'],
                            ['icon' => 'heroicon-m-truck', 'label' => 'Xe gán', 'value' => $assignedVehicle?->plate_number ?? 'Chưa gán xe'],
                            ['icon' => 'heroicon-m-clock', 'label' => 'Ca trực', 'value' => $hasActiveShift ? ('Đang '.$latestShift->shift_type?->getLabel()) : ($latestShift?->shift_type?->getLabel() ?? 'Chưa có ca')],
                            ['icon' => 'heroicon-m-map-pin', 'label' => 'Vị trí', 'value' => $driverLocation['name'] ?? 'Chưa xác định'],
                            ['icon' => 'heroicon-m-document-text', 'label' => 'Tổng chuyến', 'value' => number_format($totalTrips, 0, ',', '.')],
                        ])),
                        'meta' => [
                            $driver->license_class ?? '',
                            $driver->license_number ?? '',
                            $driver->aviation_security_cert_number ?? '',
                            $driver->dangerous_goods_cert_number ?? '',
                            $assignedVehicle?->plate_number ?? '',
                            $shiftScheduleLabel ?? '',
                            $isTodayShift ? 'Hôm nay' : '',
                        ],
                        'isSuggested' => $isSuggested,
                        'suggestionScore' => $suggestionScore,
                        'suggestedBadge' => 'Gợi ý',
                        'suggestedBadgeClasses' => 'border border-primary-200 bg-primary-50 text-primary-700 dark:border-primary-800/40 dark:bg-primary-900/30 dark:text-primary-200',
                    ];
                })
                ->all();
        });
    }

    /**
     * Danh sách xe công ty dùng cho chuyến BDSC (bao gồm cả xe đang OFF / BDSC).
     *
     * @return array<int, array<string, mixed>>
     */
    protected static function resolveBdscVehicleCards(): array
    {
        $vehicles = Vehicle::query()
            ->select([
                'id',
                'plate_number',
                'vehicle_type',
                'make',
                'load_capacity',
                'current_driver_id',
                'even_driver_id',
                'odd_driver_id',
                'status',
                'current_mileage',
                'type',
                'gps_lat',
                'gps_lng',
                'dangerous_goods_permit_number',
                'dangerous_goods_permit_expiry_date',
            ])
            ->where('is_active', true)
            ->where('type', VehicleOwnerType::Company->value)
            ->with([
                'driver.driverShifts' => fn ($q) => $q->whereNull('end_time'),
                'evenDriver.driverShifts' => fn ($q) => $q->whereNull('end_time'),
                'oddDriver.driverShifts' => fn ($q) => $q->whereNull('end_time'),
                'drivers.driverShifts' => fn ($q) => $q->whereNull('end_time'),
            ])
            ->orderBy('plate_number')
            ->get();

        $vehicleIds = $vehicles->pluck('id')->all();

        $activeOrdersByVehicle = self::activeOrdersWithTripsQuery()
            ->whereIn('trips.vehicle_id', $vehicleIds)
            ->groupBy('trips.vehicle_id')
            ->selectRaw('trips.vehicle_id, count(*) as count')
            ->pluck('count', 'trips.vehicle_id');

        $vehicleLocations = self::resolveVehicleLocations($vehicles);

        return $vehicles
            ->map(function (Vehicle $vehicle) use ($vehicleLocations, $activeOrdersByVehicle): array {
                $base = self::formatVehicleCardBase(
                    $vehicle,
                    $vehicleLocations[$vehicle->id] ?? null,
                    (int) ($activeOrdersByVehicle[$vehicle->id] ?? 0),
                );

                return self::applyVehicleCardScoring($base, null, null);
            })
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected static function resolveVehicleCards(?float $requiredWeight, ?int $pickupLocationId, ?int $selectedVehicleId = null): array
    {
        $base = self::resolveVehicleCardsBase($selectedVehicleId);

        return array_map(function (array $card) use ($requiredWeight, $pickupLocationId): array {
            return self::applyVehicleCardScoring($card, $requiredWeight, $pickupLocationId);
        }, $base);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function resolveVehicleCardsBase(?int $selectedVehicleId = null): array
    {
        $cacheKey = TransportCardsCache::VEHICLE_KEY;

        $cards = Cache::remember($cacheKey, now()->addMinutes(15), function (): array {
            $vehicles = Vehicle::query()
                ->select([
                    'id',
                    'plate_number',
                    'vehicle_type',
                    'make',
                    'load_capacity',
                    'current_driver_id',
                    'even_driver_id',
                    'odd_driver_id',
                    'status',
                    'current_mileage',
                    'type',
                    'gps_lat',
                    'gps_lng',
                    'dangerous_goods_permit_number',
                    'dangerous_goods_permit_expiry_date',
                ])
                ->whereIn('status', ['on', 'running'])
                ->with([
                    'driver.driverShifts' => fn ($q) => $q->whereNull('end_time'),
                    'evenDriver.driverShifts' => fn ($q) => $q->whereNull('end_time'),
                    'oddDriver.driverShifts' => fn ($q) => $q->whereNull('end_time'),
                    'drivers.driverShifts' => fn ($q) => $q->whereNull('end_time'),
                ])
                ->orderBy('plate_number')
                ->get();

            $vehicleIds = $vehicles->pluck('id')->all();

            $activeOrdersByVehicle = self::activeOrdersWithTripsQuery()
                ->whereIn('trips.vehicle_id', $vehicleIds)
                ->groupBy('trips.vehicle_id')
                ->selectRaw('trips.vehicle_id, count(*) as count')
                ->pluck('count', 'trips.vehicle_id');

            $vehicleLocations = self::resolveVehicleLocations($vehicles);

            return $vehicles
                ->map(function (Vehicle $vehicle) use ($vehicleLocations, $activeOrdersByVehicle): array {
                    return self::formatVehicleCardBase(
                        $vehicle,
                        $vehicleLocations[$vehicle->id] ?? null,
                        (int) ($activeOrdersByVehicle[$vehicle->id] ?? 0)
                    );
                })
                ->all();
        });

        if ($selectedVehicleId) {
            $found = false;
            foreach ($cards as $c) {
                if ($c['id'] === $selectedVehicleId) {
                    $found = true;
                    break;
                }
            }

            if (! $found) {
                $vehicle = Vehicle::query()
                    ->select([
                        'id',
                        'plate_number',
                        'vehicle_type',
                        'make',
                        'load_capacity',
                        'current_driver_id',
                        'even_driver_id',
                        'odd_driver_id',
                        'status',
                        'current_mileage',
                        'type',
                        'gps_lat',
                        'gps_lng',
                        'dangerous_goods_permit_number',
                        'dangerous_goods_permit_expiry_date',
                    ])
                    ->with([
                        'driver.driverShifts' => fn ($q) => $q->whereNull('end_time'),
                        'evenDriver.driverShifts' => fn ($q) => $q->whereNull('end_time'),
                        'oddDriver.driverShifts' => fn ($q) => $q->whereNull('end_time'),
                        'drivers.driverShifts' => fn ($q) => $q->whereNull('end_time'),
                    ])
                    ->find($selectedVehicleId);

                if ($vehicle) {
                    $activeCount = self::activeOrdersWithTripsQuery()
                        ->where('trips.vehicle_id', $selectedVehicleId)
                        ->count();

                    $loc = self::resolveVehicleGpsLocation($vehicle);
                    $extraCard = self::formatVehicleCardBase($vehicle, $loc, $activeCount);
                    array_unshift($cards, $extraCard);
                }
            }
        }

        return $cards;
    }

    /**
     * @return array<string, mixed>
     */
    protected static function formatVehicleCardBase(Vehicle $vehicle, ?array $currentLocation, int $activeOrdersCount): array
    {
        $currentLocation = $currentLocation ?? ['id' => null, 'name' => null];

        $driversList = collect();
        $rawDriverNames = [];

        if ($vehicle->evenDriver) {
            $hasBoth = $vehicle->oddDriver && $vehicle->oddDriver->id !== $vehicle->evenDriver->id;
            $driversList->put($vehicle->evenDriver->id, $vehicle->evenDriver->name.($hasBoth ? ' (Chẵn)' : ''));
            $rawDriverNames[] = $vehicle->evenDriver->name;
        }

        if ($vehicle->oddDriver) {
            if ($driversList->has($vehicle->oddDriver->id)) {
                $driversList->put($vehicle->oddDriver->id, $vehicle->oddDriver->name);
            } else {
                $hasBoth = $vehicle->evenDriver && $vehicle->evenDriver->id !== $vehicle->oddDriver->id;
                $driversList->put($vehicle->oddDriver->id, $vehicle->oddDriver->name.($hasBoth ? ' (Lẻ)' : ''));
                $rawDriverNames[] = $vehicle->oddDriver->name;
            }
        }

        if ($driversList->isEmpty()) {
            if ($vehicle->driver) {
                $driversList->put($vehicle->driver->id, $vehicle->driver->name);
                $rawDriverNames[] = $vehicle->driver->name;
            }

            foreach ($vehicle->drivers as $d) {
                if (! $driversList->has($d->id)) {
                    $shiftLabel = match ($d->work_shift) {
                        DriverWorkShift::Even => ' (Chẵn)',
                        DriverWorkShift::Odd => ' (Lẻ)',
                        default => '',
                    };
                    $driversList->put($d->id, $d->name.$shiftLabel);
                    $rawDriverNames[] = $d->name;
                }
            }
        }

        $driverNameText = $driversList->isNotEmpty()
            ? $driversList->values()->implode(', ')
            : 'Chưa phân lái';

        $hasDriver = $driversList->isNotEmpty();
        $todayDriver = $vehicle->getDriverForToday() ?? $vehicle->driver ?? $vehicle->evenDriver ?? $vehicle->oddDriver;
        $hasActiveShift = $todayDriver?->driverShifts?->isNotEmpty() ?? false;
        $ordersInShift = (int) ($todayDriver?->driverShifts?->first()?->orders_in_shift ?? 0);

        return [
            'id' => $vehicle->id,
            'load_capacity' => (float) $vehicle->load_capacity,
            'active_orders_count' => $activeOrdersCount,
            'current_location_id' => $currentLocation['id'] ?? null,
            'current_location_name' => $currentLocation['name'] ?? null,
            'make' => $vehicle->make ?: 'Chưa rõ hãng',
            'plate_number' => $vehicle->plate_number,
            'vehicle_type_label' => $vehicle->getVehicleTypeLabel(),
            'status_label' => $vehicle->getStatusLabel(),
            'status_color' => $vehicle->getStatusColor(),
            'current_mileage' => $vehicle->current_mileage,
            'type' => $vehicle->type?->value,
            'driver_name' => $driverNameText,
            'driver_names_raw' => array_values(array_unique($rawDriverNames)),
            'has_driver' => $hasDriver,
            'has_active_shift' => $hasActiveShift,
            'orders_in_shift' => $ordersInShift,
            'dg_permit_status' => $vehicle->getDangerousGoodsPermitStatus(),
        ];
    }

    /**
     * @param  array<string, mixed>  $card
     * @return array<string, mixed>
     */
    private static function applyVehicleCardScoring(array $card, ?float $requiredWeight, ?int $pickupLocationId): array
    {
        $loadCapacity = number_format($card['load_capacity'], 1, ',', '.');
        $requiredWeight = $requiredWeight ?? 0;
        $isCapacityMatch = $requiredWeight <= 0 || $card['load_capacity'] >= $requiredWeight;
        $isLocationMatch = ! $pickupLocationId || $card['current_location_id'] === $pickupLocationId;
        $isAvailable = $card['active_orders_count'] === 0;

        $isSuggested = $isCapacityMatch && $isLocationMatch && $card['has_active_shift'] && $card['has_driver'] && $isAvailable;
        $capacityDelta = max(0, $card['load_capacity'] - $requiredWeight);
        $suggestionScore = $isSuggested
            ? (1000 - min(999, (int) round($capacityDelta * 10)))
            : 0;

        $mileage = $card['current_mileage']
            ? number_format((float) $card['current_mileage'], 0, ',', '.').' km'
            : 'N/A';

        $dgStatus = $card['dg_permit_status'] ?? ['status' => 'missing', 'label' => 'Chưa cập nhật'];

        return [
            'value' => $card['id'],
            'leading' => '🚚',
            'title' => $card['plate_number'],
            'subtitle' => $card['make'].' · '.$card['vehicle_type_label'],
            'badge' => $card['status_label'],
            'badgeClasses' => self::getStatusBadgeClasses($card['status_color']),
            'statusDot' => $card['status_color'],
            'details' => array_values(array_filter([
                ['icon' => 'heroicon-m-scale', 'label' => 'Tải trọng', 'value' => $loadCapacity.' tấn'.($requiredWeight > 0 ? ($isCapacityMatch ? ' ✓' : ' ✗') : '')],
                ['icon' => 'heroicon-m-map-pin', 'label' => 'Vị trí', 'value' => $card['current_location_name'] ?? 'Chưa xác định'],
                ['icon' => 'heroicon-m-user', 'label' => 'Lái xe', 'value' => $card['driver_name'], 'fullWidth' => true],
                ['icon' => 'heroicon-m-shield-exclamation', 'label' => 'GP Hàng nguy hiểm', 'value' => $dgStatus['label']],
                ['icon' => 'heroicon-m-cog-6-tooth', 'label' => 'ODO', 'value' => $mileage],
                $card['active_orders_count'] > 0 ? ['icon' => 'heroicon-m-document-text', 'label' => 'Đơn đang chạy', 'value' => (string) $card['active_orders_count']] : null,
                ['icon' => 'heroicon-m-document-text', 'label' => 'Đơn trong ca', 'value' => (string) $card['orders_in_shift']],
            ])),
            'meta' => array_values(array_filter([
                ...($card['driver_names_raw'] ?? []),
            ])),
            'isSuggested' => $isSuggested,
            'suggestionScore' => $suggestionScore,
            'capacityMatch' => $isCapacityMatch,
            'type' => $card['type'],
        ];
    }

    /**
     * @param  Collection<int, Vehicle>  $vehicles
     * @return array<int, array{id: ?int, name: ?string}>
     */
    protected static function resolveVehicleLocations(Collection $vehicles): array
    {
        $vehicleIds = $vehicles->pluck('id')->filter()->all();

        if ($vehicleIds === []) {
            return [];
        }

        $ordersByVehicle = self::activeOrdersWithTripsQuery()
            ->select('orders.id', 'orders.pickup_location_id', 'trips.vehicle_id', 'orders.created_at')
            ->whereIn('trips.vehicle_id', $vehicleIds)
            ->with(['pickupLocation' => fn ($q) => $q->select('id', 'name')])
            ->orderBy('orders.created_at', 'desc')
            ->get()
            ->groupBy('vehicle_id')
            ->map
            ->first();

        $orderIds = $ordersByVehicle->pluck('id')->filter()->all();

        $checkpoints = collect();
        if ($orderIds !== []) {
            $checkpoints = TripCheckpoint::query()
                ->select('id', 'order_id', 'delivery_point_id', 'occurred_at')
                ->whereIn('order_id', $orderIds)
                ->with([
                    'deliveryPoint' => fn ($q) => $q->select('id', 'location_id'),
                    'deliveryPoint.location' => fn ($q) => $q->select('id', 'name'),
                ])
                ->orderBy('occurred_at', 'desc')
                ->get()
                ->groupBy('order_id')
                ->map
                ->first();
        }

        $locations = [];
        $vehiclesById = $vehicles->keyBy('id');

        foreach ($vehicleIds as $vehicleId) {
            $order = $ordersByVehicle[$vehicleId] ?? null;

            if ($order) {
                $checkpoint = $checkpoints[$order->id] ?? null;
                $deliveryLocation = $checkpoint?->deliveryPoint?->location;

                if ($deliveryLocation) {
                    $locations[$vehicleId] = ['id' => (int) $deliveryLocation->id, 'name' => $deliveryLocation->name];
                } else {
                    $pickupLocation = $order->pickupLocation;
                    $locations[$vehicleId] = [
                        'id' => $pickupLocation?->id ? (int) $pickupLocation->id : null,
                        'name' => $pickupLocation?->name,
                    ];
                }
            } else {
                $vehicle = $vehiclesById->get($vehicleId);

                $locations[$vehicleId] = $vehicle !== null
                    ? self::resolveVehicleGpsLocation($vehicle)
                    : ['id' => null, 'name' => null];
            }
        }

        return $locations;
    }

    /**
     * @return array{id: ?int, name: ?string}
     */
    protected static function resolveCurrentVehicleLocation(Vehicle $vehicle): array
    {
        /** @var Order|null $activeOrder */
        $activeOrder = Order::query()
            ->select('id', 'pickup_location_id', 'created_at')
            ->whereHas('trip', fn ($q) => $q->where('vehicle_id', $vehicle->id))
            ->whereIn('status', [
                OrderStatus::Assigned->value,
                OrderStatus::Sent->value,
            ])
            ->with(['pickupLocation' => fn ($q) => $q->select('id', 'name')])
            ->latest('created_at')
            ->first();

        if ($activeOrder) {
            $latestCheckpoint = $activeOrder->tripCheckpoints()
                ->select('id', 'order_id', 'delivery_point_id', 'occurred_at')
                ->with([
                    'deliveryPoint' => fn ($q) => $q->select('id', 'location_id'),
                    'deliveryPoint.location' => fn ($q) => $q->select('id', 'name'),
                ])
                ->latest('occurred_at')
                ->first();

            $deliveryLocation = $latestCheckpoint?->deliveryPoint?->location;

            if ($deliveryLocation) {
                return ['id' => (int) $deliveryLocation->id, 'name' => $deliveryLocation->name];
            }

            $pickupLocation = $activeOrder->pickupLocation;

            return [
                'id' => $pickupLocation?->id ? (int) $pickupLocation->id : null,
                'name' => $pickupLocation?->name,
            ];
        }

        return self::resolveVehicleGpsLocation($vehicle);
    }

    /**
     * @return array{id: ?int, name: ?string}
     */
    protected static function resolveVehicleGpsLocation(Vehicle $vehicle): array
    {
        if (! $vehicle->gps_lat || ! $vehicle->gps_lng) {
            return ['id' => null, 'name' => null];
        }

        return self::findNearestLocation(
            (float) $vehicle->gps_lat,
            (float) $vehicle->gps_lng,
        );
    }

    /**
     * @return array{id: ?int, name: ?string}
     */
    public static function findNearestLocation(float $lat, float $lng): array
    {
        // Request-scoped via once() so Octane worker memory never retains stale locations across requests;
        // cross-request caching is handled by Laravel Cache and invalidated in Location::booted().
        /** @var array<int, array<string, mixed>> $locations */
        $locations = once(fn (): array => Cache::remember('active-locations-with-coords-v2', now()->addHour(), function (): array {
            return Location::query()
                ->whereNotNull('lat')
                ->whereNotNull('lng')
                ->where('is_active', true)
                ->get(['id', 'name', 'code', 'lat', 'lng'])
                ->toArray();
        }));

        $nearest = null;
        $minDistance = PHP_FLOAT_MAX;

        foreach ($locations as $loc) {
            $dist = self::haversineDistance($lat, $lng, (float) $loc['lat'], (float) $loc['lng']);
            if ($dist < $minDistance) {
                $minDistance = $dist;
                $nearest = $loc;
            }
        }

        if ($nearest !== null && $minDistance <= 50) {
            return [
                'id' => (int) $nearest['id'],
                'name' => $nearest['name'].' ('.$nearest['code'].')',
            ];
        }

        return ['id' => null, 'name' => null];
    }

    protected static function haversineDistance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) * sin($dLat / 2)
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2))
            * sin($dLng / 2) * sin($dLng / 2);

        return $earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    protected static function normalizeDecimal(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value)) {
            $value = str_replace(',', '.', $value);
        }

        return is_numeric($value) ? (float) $value : null;
    }

    protected static function normalizeInteger(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    public static function generateOrderCode(): string
    {
        $prefix = 'ASG-';

        $latestOrderCode = Order::query()
            ->where('order_code', 'like', $prefix.'%')
            ->orderByRaw('CAST(REPLACE(order_code, ?, \'\') AS INTEGER) DESC', [$prefix])
            ->value('order_code');

        $nextSequence = 1;

        if (is_string($latestOrderCode) && str_starts_with($latestOrderCode, $prefix)) {
            $suffix = substr($latestOrderCode, strlen($prefix));

            if (ctype_digit($suffix)) {
                $nextSequence = ((int) $suffix) + 1;
            }
        }

        return sprintf('%s%d', $prefix, $nextSequence);
    }

    protected static function isOrderCodeDuplicate(Throwable $throwable): bool
    {
        return str_contains($throwable->getMessage(), 'UNIQUE constraint failed: orders.order_code');
    }

    protected static function getStatusBadgeClasses(string $color): string
    {
        return match ($color) {
            'danger' => 'border border-red-200 bg-red-50 text-red-700 dark:border-red-900/40 dark:bg-red-950/30 dark:text-red-200',
            'warning' => 'border border-amber-200 bg-amber-50 text-amber-700 dark:border-amber-900/40 dark:bg-amber-950/30 dark:text-amber-200',
            'success' => 'border border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-900/40 dark:bg-emerald-950/30 dark:text-emerald-200',
            'info' => 'border border-sky-200 bg-sky-50 text-sky-700 dark:border-sky-900/40 dark:bg-sky-950/30 dark:text-sky-200',
            'primary' => 'border border-primary-200 bg-primary-50 text-primary-700 dark:border-primary-800/40 dark:bg-primary-900/30 dark:text-primary-200',
            default => 'border border-gray-200 bg-gray-50 text-gray-700 dark:border-gray-700 dark:bg-gray-900/30 dark:text-gray-200',
        };
    }

    /**
     * @return array<int|string, string>
     */
    public static function getProvinceOptions(): array
    {
        return Cache::remember('open-api-v1-provinces', now()->addDays(30), function (): array {
            try {
                $response = Http::acceptJson()
                    ->timeout(10)
                    ->get('https://provinces.open-api.vn/api/v1/p');

                if (! $response->successful()) {
                    return [];
                }

                return collect($response->json())
                    ->filter(fn ($item): bool => isset($item['code'], $item['name']))
                    ->mapWithKeys(fn ($item): array => [(string) $item['code'] => $item['name']])
                    ->all();
            } catch (Throwable) {
                return [];
            }
        });
    }

    /**
     * @return array<int|string, string>
     */
    public static function getWardOptions(int|string|null $provinceCode): array
    {
        if (blank($provinceCode)) {
            return [];
        }

        return Cache::remember("open-api-v2-wards-{$provinceCode}", now()->addDays(30), function () use ($provinceCode): array {
            try {
                $response = Http::acceptJson()
                    ->timeout(10)
                    ->get("https://provinces.open-api.vn/api/v2/w/?province={$provinceCode}");

                if (! $response->successful()) {
                    return [];
                }

                return collect($response->json())
                    ->filter(fn ($item): bool => isset($item['code'], $item['name']))
                    ->mapWithKeys(fn ($item): array => [(string) $item['code'] => $item['name']])
                    ->all();
            } catch (Throwable) {
                return [];
            }
        });
    }

    /**
     * @return array<int, string>
     */
    public static function getLocationOptions(int|string|Closure|null $areaId = null): array
    {
        $resolvedAreaId = $areaId instanceof Closure ? $areaId() : $areaId;
        if (is_string($resolvedAreaId) && ! is_numeric($resolvedAreaId) && filled($resolvedAreaId)) {
            $resolvedAreaId = Area::query()->where('code', $resolvedAreaId)->value('id');
        }

        $cacheKey = 'location-options-'.($resolvedAreaId ? (int) $resolvedAreaId : 'all');

        return Cache::remember($cacheKey, now()->addMinutes(15), function () use ($resolvedAreaId): array {
            return Location::query()
                ->select(['locations.id', 'locations.code'])
                ->where('locations.is_active', true)
                ->where('locations.loc_type', '!=', LocationType::Bdsc->value)
                ->when($resolvedAreaId, fn ($query, $id) => $query->where(function ($q) use ($id) {
                    $q->whereHas('areas', fn ($sq) => $sq->where('areas.id', $id))
                        ->orWhere('locations.area_id', $id);
                }))
                ->orderBy('locations.code', 'asc')
                ->pluck('locations.code', 'locations.id')
                ->toArray();
        });
    }

    /**
     * Điểm đi chuyến BDSC: mọi điểm đang dùng, 3 kho NBA, BN, TN lên đầu (điểm mới tạo bằng nút + cũng có ở đây).
     *
     * @return array<int, string>
     */
    public static function getBdscStartLocationOptions(): array
    {
        $order = ['NBA' => 1, 'BN' => 2, 'TN' => 3];

        return Location::query()
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name'])
            ->sortBy(fn (Location $loc): int => $order[$loc->code] ?? 99)
            ->mapWithKeys(fn (Location $loc): array => [$loc->id => "{$loc->code} - {$loc->name}"])
            ->all();
    }

    /**
     * Danh sách xưởng / trạm đăng kiểm phục vụ BDSC (loc_type = bdsc).
     *
     * @return array<int, string>
     */
    public static function getBdscLocationOptions(): array
    {
        return Location::query()
            ->where('is_active', true)
            ->where('loc_type', LocationType::Bdsc->value)
            ->orderBy('name')
            ->get(['id', 'code', 'name'])
            ->mapWithKeys(fn (Location $loc): array => [$loc->id => $loc->name])
            ->all();
    }

    public static function resolveLocationName(mixed $locationId): ?string
    {
        if (blank($locationId)) {
            return null;
        }

        // Batch per-request lookup via once() instead of persistent static arrays under Octane.
        /** @var array<int, string> $namesById */
        $namesById = once(fn (): array => Location::query()->pluck('name', 'id')->all());

        return $namesById[(int) $locationId] ?? null;
    }

    public static function resolveProvinceName(int|string|null $provinceCode): ?string
    {
        if (blank($provinceCode)) {
            return null;
        }

        return self::getProvinceOptions()[(string) $provinceCode] ?? null;
    }

    public static function resolveWardName(int|string|null $provinceCode, int|string|null $wardCode): ?string
    {
        if (blank($provinceCode) || blank($wardCode)) {
            return null;
        }

        return self::getWardOptions($provinceCode)[(string) $wardCode] ?? null;
    }

    public static function getCustomerIdFormField(bool $setAreaId = false): Select
    {
        return Select::make('customer_id')
            ->label('Khách hàng')
            ->options(fn (Get $get): array => Customer::query()
                ->select(['id', 'code', 'name'])
                ->where(function ($query) use ($get): void {
                    $query->where('is_active', true);

                    if (filled($selectedId = $get('customer_id'))) {
                        $query->orWhere('id', $selectedId);
                    }
                })
                ->orderBy('code', 'asc')
                ->get()
                ->mapWithKeys(fn (Customer $customer): array => [
                    $customer->id => "{$customer->code} - {$customer->name}",
                ])
                ->toArray()
            )
            ->native(false)
            ->required()
            ->searchable()
            ->preload()
            ->columnSpanFull()
            ->live()
            ->afterStateUpdated(function ($state, Set $set, Get $get, ?Model $record = null): void {
                // Chỉ gợi ý điểm nhận hàng khi tạo đơn mới; sửa đơn đã có thì đổi khách hàng không được ghi đè điểm đã nhập.
                if ($record instanceof Order && $record->exists) {
                    return;
                }

                if (blank($state)) {
                    $set('pickup_location_id', null);

                    return;
                }

                $customer = Customer::query()->with('location')->find($state);
                if (! $customer) {
                    $set('pickup_location_id', null);

                    return;
                }

                $currentAreaId = $get('area_id');
                $location = null;

                // 1. Ưu tiên địa điểm mặc định trực tiếp của khách hàng (ví dụ ALSB -> ALSB)
                if ($customer->location && $customer->location->is_active) {
                    $location = $customer->location;
                }

                // 2. Nếu khách hàng không có địa điểm trực tiếp, tìm trong bảng pivot customer_location
                if (! $location) {
                    $query = DB::table('customer_location')
                        ->join('locations', 'customer_location.location_id', '=', 'locations.id')
                        ->where('customer_location.customer_id', $state)
                        ->where('locations.is_active', true);

                    if (filled($currentAreaId)) {
                        $location = (clone $query)
                            ->where(function ($q) use ($currentAreaId) {
                                $q->whereExists(function ($sq) use ($currentAreaId) {
                                    $sq->select(DB::raw(1))
                                        ->from('area_location')
                                        ->whereColumn('area_location.location_id', 'locations.id')
                                        ->where('area_location.area_id', $currentAreaId);
                                })->orWhere('locations.area_id', $currentAreaId);
                            })
                            ->select(['locations.id', 'locations.area_id'])
                            ->first();
                    }

                    $location ??= $query->select(['locations.id', 'locations.area_id'])->first();
                }

                if ($location) {
                    $set('pickup_location_id', $location->id);
                    // if ($setAreaId && filled($location->area_id)) {
                    //     $set('area_id', $location->area_id);
                    // }
                } else {
                    $set('pickup_location_id', null);
                }
            })
            ->createOptionForm(fn (Schema $schema): array => CustomerForm::configure($schema)->getComponents())
            ->createOptionUsing(function (array $data): int {
                $customer = Customer::create($data);

                return $customer->getKey();
            });
    }

    public static function getDeliveryPointsRepeaterField(string|Closure $orderType = 'normal'): Repeater
    {
        return Repeater::make('deliveryPoints')
            ->label('Điểm giao hàng')
            ->helperText(function (Get $get): string {
                $area = Area::query()->find($get('area_id'));

                if ($area !== null) {
                    return 'Chưa có điểm đến phụ. Mặc định đến: '.$area->code;
                }

                return 'Thêm một hoặc nhiều điểm đến cho đơn hàng';
            })
            // ->minItems(function (Get $get) use ($orderType): int {
            //     $type = $orderType instanceof Closure ? $orderType($get) : $orderType;
            //     return $type === 'external' ? 1 : 0;
            // })
            ->defaultItems(0)
            ->collapsible()
            ->itemLabel(function (array $state): ?string {
                $parts = [];

                if (isset($state['location_id']) && $name = self::resolveLocationName($state['location_id'])) {
                    $parts[] = $name;
                }
                if (! empty($state['contact_person'])) {
                    $parts[] = $state['contact_person'];
                }

                if (! empty($state['contact_phone'])) {
                    $parts[] = $state['contact_phone'];
                }

                return count($parts) > 0 ? implode(' - ', $parts) : 'Điểm giao hàng mới';
            })
            ->reorderableWithDragAndDrop()
            ->schema([
                Grid::make(2)
                    ->schema([
                        Select::make('location_id')
                            ->label('Điểm giao hàng')
                            ->options(function (Get $get): array {
                                $areaId = $get('../../area_id') ?? $get('area_id');
                                $options = self::getLocationOptions($areaId);
                                $selectedId = $get('location_id');
                                if ($selectedId && ! isset($options[$selectedId])) {
                                    $code = Location::query()->where('id', $selectedId)->value('code');
                                    if ($code) {
                                        $options[$selectedId] = $code;
                                    }
                                }

                                return $options;
                            })
                            ->searchable()
                            ->native(false)
                            ->required()
                            ->columnSpan(function (Get $get) use ($orderType): string|int {
                                $type = $orderType instanceof Closure ? $orderType($get) : $orderType;

                                return $type === 'HHHK' ? 'full' : 2;
                            })
                            ->createOptionForm(fn (Schema $schema, Get $get): array => LocationForm::configure($schema, $get('../../area_id') ?? $get('area_id'))->getComponents())
                            ->createOptionUsing(fn (array $data, Schema $schema, Get $get): int => LocationForm::createFromOptionForm(
                                $data,
                                $schema,
                                $get('../../area_id') ?? $get('area_id'),
                                LocationType::Delivery->value,
                            )),
                        // TextInput::make('contact_person')
                        //     ->label('Người nhận')
                        //     ->placeholder('Họ tên')
                        //     ->live(onBlur: true)
                        //     ->visible(function (Get $get) use ($orderType): bool {
                        //         $type = $orderType instanceof Closure ? $orderType($get) : $orderType;

                        //         return $type !== 'HHHK';
                        //     }),
                        // TextInput::make('contact_phone')
                        //     ->label('SĐT nhận')
                        //     ->placeholder('Số điện thoại')
                        //     ->tel()
                        //     ->live(onBlur: true)
                        //     ->visible(function (Get $get) use ($orderType): bool {
                        //         $type = $orderType instanceof Closure ? $orderType($get) : $orderType;

                        //         return $type !== 'HHHK';
                        //     }),
                    ]),
            ])
            ->columnSpanFull();
    }

    public static function createSingleOrder(
        array $data,
        Schema $schema,
        string $orderTypeCode,
        bool $forceAssignedWhenTransportProvided = true,
        ?int $createdBy = null
    ): Order {
        if ($createdBy === null) {
            $createdBy = auth()->id();
        }

        $order = null;

        DB::transaction(function () use (
            $data,
            $schema,
            $orderTypeCode,
            $forceAssignedWhenTransportProvided,
            $createdBy,
            &$order
        ): void {
            $pickupAddress = null;
            if (filled($data['pickup_location_id'] ?? null)) {
                $pickupAddress = Location::query()->find($data['pickup_location_id'])?->address;
            }

            for ($attempt = 0; $attempt < 5; $attempt++) {
                $orderCode = self::generateOrderCode();

                try {
                    $order = Order::query()->create([
                        'order_code' => $orderCode,
                        'type' => $orderTypeCode,
                        'area_id' => $data['area_id'] ?? null,
                        'customer_id' => $data['customer_id'] ?? null,
                        'cargo_name' => $data['cargo_name'] ?? null,
                        'cargo_type' => $data['cargo_type'] ?? 'GCR',
                        'total_packages' => $data['total_packages'] ?? null,
                        'total_weight' => $data['total_weight'] ?? null,
                        'pickup_location_id' => $data['pickup_location_id'] ?? null,
                        'pickup_address' => $pickupAddress,
                        'chargeable_weight' => $data['chargeable_weight'] ?? null,
                        'rate_type' => $data['rate_type'] ?? null,
                        'pickup_contact' => $data['pickup_contact'] ?? null,
                        'pickup_phone' => $data['pickup_phone'] ?? null,
                        'planned_loading_at' => $data['planned_loading_at'] ?? null,
                        'status' => filled($data['vehicle_id'] ?? null)
                            ? OrderStatus::Sent->value
                            : OrderStatus::Draft->value,
                        'priority' => $data['priority'] ?? Priority::Medium->value,
                        'is_return_trip' => (bool) ($data['is_return_trip'] ?? false),
                        'created_by' => $createdBy,
                        'notes' => $data['notes'] ?? null,
                    ]);

                    break;
                } catch (Throwable $e) {
                    if (! self::isOrderCodeDuplicate($e) || $attempt === 4) {
                        throw $e;
                    }
                }
            }

            if ($order === null) {
                throw new \RuntimeException('Không thể tạo mã đơn hàng sau nhiều lần thử.');
            }

            $deliveryPoints = collect($schema->getRawState()['deliveryPoints'] ?? [])
                ->values()
                ->map(function (array $deliveryPoint, int $index): array {
                    $address = null;
                    if (filled($deliveryPoint['location_id'] ?? null)) {
                        $address = Location::query()->find($deliveryPoint['location_id'])?->address;
                    }

                    return [
                        'address' => $address,
                        'location_id' => $deliveryPoint['location_id'] ?? null,
                        'contact_person' => $deliveryPoint['contact_person'] ?? null,
                        'contact_phone' => $deliveryPoint['contact_phone'] ?? null,
                        'total_packages' => $deliveryPoint['total_packages'] ?? null,
                        'total_weight' => $deliveryPoint['total_weight'] ?? null,
                        'sequence' => $index + 1,
                    ];
                })
                ->all();

            if ($deliveryPoints !== []) {
                $order->deliveryPoints()->createMany($deliveryPoints);
            }

            if ($forceAssignedWhenTransportProvided && filled($data['vehicle_id'] ?? null)) {
                $vehicle = Vehicle::query()->find($data['vehicle_id']);

                if ($vehicle !== null && ! static::isRentVehicle($vehicle) && blank($data['driver_id'] ?? null)) {
                    throw new \InvalidArgumentException('Vui lòng chọn lái xe cho phương tiện công ty.');
                }

                $trip = app(OrderDispatchService::class)->assign(
                    $order,
                    (int) $data['vehicle_id'],
                    filled($data['driver_id'] ?? null) ? (int) $data['driver_id'] : null,
                );
                $order->refresh();

                // Tạm thời ẩn tự tạo checkpoint cho xe thuê ngoài để điều hành tự thêm khi chỉnh sửa chuyến.
                // static::createCheckpointsForExternalVehicle($trip, collect([$order]));

                try {
                    app(DriverNotificationService::class)->sendOrderAssigned($order, $trip);
                } catch (Throwable $e) {
                    Log::warning('Lỗi gửi push notification khi tạo đơn: '.$e->getMessage(), ['exception' => $e]);
                }

            }
        });

        self::clearTransportCardsCache();

        assert($order !== null);

        return $order;
    }

    public static function createCheckpointsForExternalVehicle(Trip $trip, \Illuminate\Support\Collection $orders): void
    {
        $vehicle = $trip->vehicle;

        if (! static::isRentVehicle($vehicle) || filled($trip->driver_id)) {
            return;
        }

        $driverId = $trip->driver_id;
        $shiftId = $trip->shift_id;
        $now = now();
        $offset = 0;

        foreach ($orders as $order) {
            $base = (clone $now)->addMinutes($offset);

            TripCheckpoint::create([
                'trip_id' => $trip->id,
                'order_id' => $order->id,
                'checkpoint_type' => CheckpointType::Started,
                'occurred_at' => $base,
                'km_reading' => null,
                'driver_id' => $driverId,
                'shift_id' => $shiftId,
            ]);

            $offset += 15;

            TripCheckpoint::create([
                'trip_id' => $trip->id,
                'order_id' => $order->id,
                'checkpoint_type' => CheckpointType::ArrivedPickup,
                'occurred_at' => (clone $now)->addMinutes($offset),
                'km_reading' => null,
                'driver_id' => $driverId,
                'shift_id' => $shiftId,
            ]);

            $offset += 15;

            TripCheckpoint::create([
                'trip_id' => $trip->id,
                'order_id' => $order->id,
                'checkpoint_type' => CheckpointType::LeftPickup,
                'occurred_at' => (clone $now)->addMinutes($offset),
                'km_reading' => null,
                'driver_id' => $driverId,
                'shift_id' => $shiftId,
            ]);

            $offset += 15;

            $deliveryPoints = $order->deliveryPoints;

            if ($deliveryPoints->isNotEmpty()) {
                foreach ($deliveryPoints as $dp) {
                    TripCheckpoint::create([
                        'trip_id' => $trip->id,
                        'order_id' => $order->id,
                        'delivery_point_id' => $dp->id,
                        'checkpoint_type' => CheckpointType::ArrivedDelivery,
                        'occurred_at' => (clone $now)->addMinutes($offset),
                        'km_reading' => null,
                        'driver_id' => $driverId,
                        'shift_id' => $shiftId,
                    ]);

                    $offset += 15;

                    TripCheckpoint::create([
                        'trip_id' => $trip->id,
                        'order_id' => $order->id,
                        'delivery_point_id' => $dp->id,
                        'checkpoint_type' => CheckpointType::Completed,
                        'occurred_at' => (clone $now)->addMinutes($offset),
                        'km_reading' => null,
                        'driver_id' => $driverId,
                        'shift_id' => $shiftId,
                    ]);

                    $offset += 15;
                }
            } else {
                TripCheckpoint::create([
                    'trip_id' => $trip->id,
                    'order_id' => $order->id,
                    'checkpoint_type' => CheckpointType::ArrivedDelivery,
                    'occurred_at' => (clone $now)->addMinutes($offset),
                    'km_reading' => null,
                    'driver_id' => $driverId,
                    'shift_id' => $shiftId,
                ]);

                $offset += 15;

                TripCheckpoint::create([
                    'trip_id' => $trip->id,
                    'order_id' => $order->id,
                    'checkpoint_type' => CheckpointType::Completed,
                    'occurred_at' => (clone $now)->addMinutes($offset),
                    'km_reading' => null,
                    'driver_id' => $driverId,
                    'shift_id' => $shiftId,
                ]);

                $offset += 15;
            }
        }
    }
}
