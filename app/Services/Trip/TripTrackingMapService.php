<?php

namespace App\Services\Trip;

use App\Enums\CheckpointType;
use App\Enums\OrderStatus;
use App\Enums\TripStatus;
use App\Models\Order;
use App\Models\OrderDeliveryPoint;
use App\Models\Trip;
use App\Models\TripCheckpoint;
use App\Services\Gps\OsrmService;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Dựng dữ liệu cho trang theo dõi chuyến công khai (khách hàng).
 *
 * Không phụ thuộc Filament/Livewire để có thể test và tái sử dụng.
 * Chỉ trả dữ liệu khách được phép thấy: không SĐT/CCCD tài xế, không giá cước.
 */
class TripTrackingMapService
{
    /** GPS cũ hơn ngưỡng này được coi là mất tín hiệu. */
    public const STALE_MINUTES = 15;

    private const FALLBACK_CENTER = [21.0285, 105.8542]; // Hà Nội

    /**
     * Toạ độ, marker và tuyến đường dự kiến của chuyến.
     *
     * @return array{
     *     points: array<int, array{0: float, 1: float}>,
     *     markers: array<int, array{id: string, type: string, lat: float, lng: float, label: string, title: string, description: string}>,
     *     route: array<int, array{0: float, 1: float}>,
     *     route_source: string,
     *     traveled: array<int, array{0: float, 1: float}>,
     *     traveled_route: array<int, array{0: float, 1: float}>,
     *     traveled_route_source: string,
     *     center: array{0: float, 1: float},
     *     has_points: bool,
     *     pickups: array<int, array{order_code: string|null, name: string, address: string|null, planned_at: string|null}>,
     *     deliveries: array<int, array{order_code: string|null, name: string, address: string|null, sequence: int|null, status: string|null}>
     * }
     */
    public function buildMapData(Trip $trip): array
    {
        $trip->loadMissing([
            'vehicle',
            'startLocation',
            'endLocation',
            'orders.pickupLocation',
            'orders.deliveryPoints.location',
            'checkpoints',
        ]);

        $points = [];
        $markers = [];
        $pickups = [];
        $deliveries = [];

        // Gộp các điểm trùng nhau liền kề (cùng một kho lấy/giao nhiều đơn).
        $addPoint = function (float $lat, float $lng) use (&$points): void {
            $last = end($points);

            if ($last === false || $last[0] !== $lat || $last[1] !== $lng) {
                $points[] = [$lat, $lng];
            }
        };

        $startLocation = $trip->startLocation;
        if ($startLocation?->lat !== null && $startLocation?->lng !== null) {
            $lat = (float) $startLocation->lat;
            $lng = (float) $startLocation->lng;
            $addPoint($lat, $lng);

            $markers[] = [
                'id' => 'start-'.$trip->getKey(),
                'type' => 'start',
                'lat' => $lat,
                'lng' => $lng,
                'label' => 'A',
                'title' => 'Điểm xuất phát',
                'description' => $this->locationDescription($startLocation->name, $startLocation->address),
            ];
        }

        $orders = $trip->orders
            ->sortBy(fn (Order $order): int => $order->planned_loading_at?->getTimestamp() ?? PHP_INT_MAX)
            ->values();

        $pickupIndex = 0;

        foreach ($orders as $order) {
            $location = $order->pickupLocation;

            $pickups[] = [
                'order_code' => $order->order_code,
                'name' => $location?->name ?? $order->pickup_address ?? 'Điểm lấy hàng',
                'address' => $order->pickup_address ?? $location?->address,
                'planned_at' => $order->planned_loading_at?->toIso8601String(),
            ];

            if ($location?->lat === null || $location?->lng === null) {
                continue;
            }

            $lat = (float) $location->lat;
            $lng = (float) $location->lng;
            $addPoint($lat, $lng);
            $pickupIndex++;

            $markers[] = [
                'id' => 'pickup-'.$order->getKey(),
                'type' => 'pickup',
                'lat' => $lat,
                'lng' => $lng,
                'label' => (string) $pickupIndex,
                'title' => 'Điểm lấy hàng'.($order->order_code ? ' — '.$order->order_code : ''),
                'description' => $this->locationDescription($location->name ?? $order->pickup_address, $order->pickup_address ?? $location->address),
            ];
        }

        $deliveryIndex = 0;

        foreach ($orders as $order) {
            foreach ($order->deliveryPoints->sortBy('sequence') as $deliveryPoint) {
                $location = $deliveryPoint->location;

                $deliveries[] = [
                    'order_code' => $order->order_code,
                    'name' => $location?->name ?? $deliveryPoint->address ?? 'Điểm giao hàng',
                    'address' => $deliveryPoint->address ?? $location?->address,
                    'sequence' => $deliveryPoint->sequence,
                    'status' => $deliveryPoint->status?->value,
                ];

                if ($location?->lat === null || $location?->lng === null) {
                    continue;
                }

                $lat = (float) $location->lat;
                $lng = (float) $location->lng;
                $addPoint($lat, $lng);
                $deliveryIndex++;

                $markers[] = [
                    'id' => 'delivery-'.$deliveryPoint->getKey(),
                    'type' => 'delivery',
                    'lat' => $lat,
                    'lng' => $lng,
                    'label' => (string) $deliveryIndex,
                    'title' => 'Điểm giao hàng'.($order->order_code ? ' — '.$order->order_code : ''),
                    'description' => $this->locationDescription($deliveryPoint->address, $location?->address),
                ];
            }
        }

        $endLocation = $trip->endLocation;
        if ($endLocation?->lat !== null && $endLocation?->lng !== null) {
            $lat = (float) $endLocation->lat;
            $lng = (float) $endLocation->lng;
            $addPoint($lat, $lng);

            $markers[] = [
                'id' => 'end-'.$trip->getKey(),
                'type' => 'end',
                'lat' => $lat,
                'lng' => $lng,
                'label' => 'B',
                'title' => 'Điểm kết thúc',
                'description' => $this->locationDescription($endLocation->name, $endLocation->address),
            ];
        }

        $route = [];
        if (count($points) >= 2) {
            $route = app(OsrmService::class)->getRouteFromPoints($points);
        }

        // Lộ trình EUP thật của xe trong chuyến; không có thì nối các mốc GPS của tài xế qua OSRM.
        $gpsTrack = $trip->gpsTrack();

        $traveled = count($gpsTrack) >= 2 ? $gpsTrack : $trip->checkpoints
            ->filter(fn ($checkpoint): bool => $checkpoint->gps_lat !== null && $checkpoint->gps_lng !== null)
            ->sortBy(fn ($checkpoint): int => $checkpoint->occurred_at?->getTimestamp() ?? 0)
            ->map(fn ($checkpoint): array => [(float) $checkpoint->gps_lat, (float) $checkpoint->gps_lng])
            ->values()
            ->all();

        $traveledRoute = [];
        if (count($gpsTrack) >= 2) {
            $traveledRoute = $gpsTrack;
        } elseif (count($traveled) >= 2) {
            $traveledRoute = app(OsrmService::class)->getRouteFromPoints($traveled);
        }

        $vehicle = $trip->vehicle;
        $hasVehicleGps = $vehicle?->gps_lat !== null && $vehicle?->gps_lng !== null;

        $center = $hasVehicleGps
            ? [(float) $vehicle->gps_lat, (float) $vehicle->gps_lng]
            : ($points[0] ?? $traveled[0] ?? self::FALLBACK_CENTER);

        return [
            'points' => $points,
            'markers' => $markers,
            'route' => $route,
            'route_source' => count($route) >= 2 ? 'osrm' : (count($points) >= 2 ? 'direct' : 'none'),
            'traveled' => $traveled,
            'traveled_route' => $traveledRoute,
            'traveled_route_source' => match (true) {
                count($gpsTrack) >= 2 => 'gps',
                count($traveledRoute) >= 2 => 'osrm',
                count($traveled) >= 2 => 'direct',
                default => 'none',
            },
            'center' => $center,
            'has_points' => $points !== [] || $traveled !== [],
            'pickups' => $pickups,
            'deliveries' => $deliveries,
        ];
    }

    /**
     * Payload JSON cho endpoint cập nhật vị trí xe và mốc hành trình.
     *
     * @return array{
     *     status: string|null,
     *     status_label: string,
     *     status_color: string,
     *     is_finished: bool,
     *     has_position: bool,
     *     position: array{latitude: float, longitude: float, speed_kmh: float|null, address: string|null, updated_at: string|null, updated_at_human: string|null, is_stale: bool}|null,
     *     timeline: array<int, array<string, mixed>>,
     *     polled_at: string
     * }
     */
    public function positionPayload(Trip $trip): array
    {
        $trip->loadMissing([
            'vehicle',
            'orders.pickupLocation',
            'orders.deliveryPoints.location',
            'checkpoints',
        ]);

        $vehicle = $trip->vehicle;
        $hasPosition = $vehicle?->gps_lat !== null && $vehicle?->gps_lng !== null;
        $lastUpdate = $vehicle?->last_gps_update;

        return [
            'status' => $trip->status?->value,
            'status_label' => $trip->getStatusLabel(),
            'status_color' => $trip->getStatusColor(),
            'is_finished' => $this->isFinished($trip),
            'has_position' => $hasPosition,
            'position' => $hasPosition ? [
                'latitude' => (float) $vehicle->gps_lat,
                'longitude' => (float) $vehicle->gps_lng,
                'speed_kmh' => $vehicle->gps_speed !== null ? (float) $vehicle->gps_speed : null,
                'address' => $vehicle->gps_address,
                'updated_at' => $lastUpdate?->toIso8601String(),
                'updated_at_human' => $lastUpdate?->diffForHumans(),
                'is_stale' => $this->isStale($lastUpdate),
            ] : null,
            'timeline' => $this->buildTimeline($trip),
            'polled_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Dựng hành trình trạng thái thực của từng đơn trong chuyến cho khách theo dõi.
     *
     * Chỉ giữ các mốc dành cho khách (đến lấy hàng, đi giao, đến giao, giao xong, huỷ);
     * lọc bỏ các mốc vận hành nội bộ (đảo lái, kết thúc xe) và mọi thông tin nhạy cảm (km, SĐT, cước).
     *
     * @return array<int, array{
     *     order_id: int,
     *     order_code: string|null,
     *     planned_loading_at: string|null,
     *     planned_loading_display: string|null,
     *     stage_label: string,
     *     stage_tone: string,
     *     active_wait: array{label: string, location: string, started_at: string, started_at_display: string, minutes: int, duration_text: string}|null,
     *     steps: array<int, array{
     *         key: string,
     *         label: string,
     *         state: string,
     *         location: string|null,
     *         address: string|null,
     *         occurred_at: string|null,
     *         occurred_at_display: string|null,
     *         detail: string|null,
     *         waiting_started_at: string|null,
     *         waiting_label: string|null,
     *         duration_minutes: int|null,
     *         duration_text: string|null,
     *         duration_label: string|null
     *     }>
     * }>
     */
    public function buildTimeline(Trip $trip): array
    {
        $trip->loadMissing([
            'orders.pickupLocation',
            'orders.deliveryPoints.location',
            'checkpoints',
        ]);

        $orders = $trip->orders
            ->sortBy(fn (Order $order): int => $order->planned_loading_at?->getTimestamp() ?? PHP_INT_MAX)
            ->values();

        if ($orders->isEmpty()) {
            return [];
        }

        $isSingleOrder = $orders->count() === 1;
        $isTripCancelled = $trip->status === TripStatus::Cancelled;
        $isTripStarted = $trip->started_at !== null
            || in_array($trip->status, [
                TripStatus::Started,
                TripStatus::ArrivedPickup,
                TripStatus::Delivering,
                TripStatus::ArrivedDelivery,
                TripStatus::Delivered,
                TripStatus::DriverSwap,
                TripStatus::Completed,
            ], true);

        $publicTypes = [
            CheckpointType::ArrivedPickup,
            CheckpointType::LeftPickup,
            CheckpointType::ArrivedDelivery,
            CheckpointType::Completed,
            CheckpointType::Cancelled,
        ];

        $tripCheckpoints = $trip->checkpoints
            ->filter(fn (TripCheckpoint $checkpoint): bool => in_array($checkpoint->checkpoint_type, $publicTypes, true))
            ->sortBy(fn (TripCheckpoint $checkpoint): array => [
                $checkpoint->effectiveOccurredAt()?->getTimestamp() ?? PHP_INT_MAX,
                $checkpoint->id,
            ])
            ->values();

        $tripCancelledAt = $tripCheckpoints
            ->first(fn (TripCheckpoint $checkpoint): bool => $checkpoint->checkpoint_type === CheckpointType::Cancelled)
            ?->effectiveOccurredAt()
            ?? $trip->cancelled_at;

        return $orders->map(fn (Order $order): array => $this->buildOrderTimeline(
            order: $order,
            tripCheckpoints: $tripCheckpoints,
            isSingleOrder: $isSingleOrder,
            isTripStarted: $isTripStarted,
            isTripCancelled: $isTripCancelled,
            tripCancelledAt: $tripCancelledAt,
        ))->all();
    }

    /**
     * @param  Collection<int, TripCheckpoint>  $tripCheckpoints
     * @return array{
     *     order_id: int,
     *     order_code: string|null,
     *     planned_loading_at: string|null,
     *     planned_loading_display: string|null,
     *     stage_label: string,
     *     stage_tone: string,
     *     active_wait: array{label: string, location: string, started_at: string, started_at_display: string, minutes: int, duration_text: string}|null,
     *     steps: array<int, array{
     *         key: string,
     *         label: string,
     *         state: string,
     *         location: string|null,
     *         address: string|null,
     *         occurred_at: string|null,
     *         occurred_at_display: string|null,
     *         detail: string|null,
     *         waiting_started_at: string|null,
     *         waiting_label: string|null,
     *         duration_minutes: int|null,
     *         duration_text: string|null,
     *         duration_label: string|null
     *     }>
     * }
     */
    private function buildOrderTimeline(
        Order $order,
        Collection $tripCheckpoints,
        bool $isSingleOrder,
        bool $isTripStarted,
        bool $isTripCancelled,
        ?CarbonInterface $tripCancelledAt,
    ): array {
        $orderCheckpoints = $tripCheckpoints
            ->filter(function (TripCheckpoint $checkpoint) use ($order, $isSingleOrder): bool {
                if ($checkpoint->order_id !== null) {
                    return (int) $checkpoint->order_id === (int) $order->getKey();
                }

                return $isSingleOrder;
            })
            ->values();

        $arrivedPickupAt = $orderCheckpoints
            ->first(fn (TripCheckpoint $checkpoint): bool => $checkpoint->checkpoint_type === CheckpointType::ArrivedPickup)
            ?->effectiveOccurredAt();

        $leftPickupAt = $orderCheckpoints
            ->first(fn (TripCheckpoint $checkpoint): bool => $checkpoint->checkpoint_type === CheckpointType::LeftPickup)
            ?->effectiveOccurredAt();

        $orderCancelledAt = $orderCheckpoints
            ->first(fn (TripCheckpoint $checkpoint): bool => $checkpoint->checkpoint_type === CheckpointType::Cancelled)
            ?->effectiveOccurredAt()
            ?? ($isTripCancelled ? $tripCancelledAt : null);

        $isCancelled = $isTripCancelled || $order->status === OrderStatus::Cancelled || $orderCancelledAt !== null;

        $pickupLocation = $order->pickupLocation;
        $pickupName = $pickupLocation?->name ?? $order->pickup_address ?? 'Điểm lấy hàng';
        $pickupAddress = $order->pickup_address ?? $pickupLocation?->address;
        if ($pickupAddress === $pickupName) {
            $pickupAddress = null;
        }

        $pickupDuration = $this->minutesBetween($arrivedPickupAt, $leftPickupAt);
        $isWaitingAtPickup = $arrivedPickupAt !== null && $leftPickupAt === null && ! $isCancelled;

        $steps = [
            [
                'key' => 'arrived_pickup',
                'label' => 'Đến điểm lấy hàng',
                'state' => 'pending',
                'location' => $pickupName,
                'address' => $pickupAddress,
                'occurred_at' => $arrivedPickupAt?->toIso8601String(),
                'occurred_at_display' => $arrivedPickupAt?->format('H:i d/m/Y'),
                'detail' => $arrivedPickupAt === null && $order->planned_loading_at !== null
                    ? 'Dự kiến '.$order->planned_loading_at->format('H:i d/m')
                    : null,
                'waiting_started_at' => $isWaitingAtPickup ? $arrivedPickupAt->toIso8601String() : null,
                'waiting_label' => $isWaitingAtPickup ? 'Đang chờ lấy hàng' : null,
                'duration_minutes' => $pickupDuration,
                'duration_text' => $pickupDuration !== null ? $this->formatDuration($pickupDuration) : null,
                'duration_label' => $pickupDuration !== null ? 'Thời gian tại điểm lấy' : null,
            ],
            [
                'key' => 'left_pickup',
                'label' => 'Đi giao hàng',
                'state' => 'pending',
                'location' => null,
                'address' => null,
                'occurred_at' => $leftPickupAt?->toIso8601String(),
                'occurred_at_display' => $leftPickupAt?->format('H:i d/m/Y'),
                'detail' => $leftPickupAt !== null ? 'Đã rời điểm lấy hàng, đang di chuyển đến điểm giao' : null,
                'waiting_started_at' => null,
                'waiting_label' => null,
                'duration_minutes' => null,
                'duration_text' => null,
                'duration_label' => null,
            ],
        ];

        $deliveryPoints = $order->deliveryPoints->sortBy('sequence')->values();
        $isMultiDelivery = $deliveryPoints->count() > 1;
        $activeWait = null;

        if ($isWaitingAtPickup) {
            $waitMinutes = $this->minutesBetween($arrivedPickupAt, now()) ?? 0;
            $activeWait = [
                'label' => 'Đang chờ lấy hàng',
                'location' => $pickupName,
                'started_at' => $arrivedPickupAt->toIso8601String(),
                'started_at_display' => $arrivedPickupAt->format('H:i d/m'),
                'minutes' => $waitMinutes,
                'duration_text' => $this->formatDuration($waitMinutes),
            ];
        }

        if ($deliveryPoints->isNotEmpty()) {
            foreach ($deliveryPoints as $index => $deliveryPoint) {
                $sequence = $deliveryPoint->sequence ?? ($index + 1);
                $suffix = $isMultiDelivery ? ' (Chặng '.$sequence.')' : '';

                $dpName = $deliveryPoint->location?->name ?? $deliveryPoint->address ?? 'Điểm giao hàng';
                $dpAddress = $deliveryPoint->address ?? $deliveryPoint->location?->address;
                if ($dpAddress === $dpName) {
                    $dpAddress = null;
                }

                $arrivedDeliveryAt = $this->findDeliveryCheckpointTime(
                    $orderCheckpoints,
                    CheckpointType::ArrivedDelivery,
                    $deliveryPoint,
                    ! $isMultiDelivery,
                ) ?? $deliveryPoint->arrived_at;

                $completedAt = $this->findDeliveryCheckpointTime(
                    $orderCheckpoints,
                    CheckpointType::Completed,
                    $deliveryPoint,
                    ! $isMultiDelivery,
                ) ?? $deliveryPoint->delivered_at;

                $unloadingDuration = $this->minutesBetween($arrivedDeliveryAt, $completedAt);
                $isWaitingAtDelivery = $arrivedDeliveryAt !== null && $completedAt === null && ! $isCancelled;

                if ($isWaitingAtDelivery) {
                    $waitMinutes = $this->minutesBetween($arrivedDeliveryAt, now()) ?? 0;
                    $activeWait = [
                        'label' => 'Đang chờ hạ hàng',
                        'location' => $dpName,
                        'started_at' => $arrivedDeliveryAt->toIso8601String(),
                        'started_at_display' => $arrivedDeliveryAt->format('H:i d/m'),
                        'minutes' => $waitMinutes,
                        'duration_text' => $this->formatDuration($waitMinutes),
                    ];
                }

                $steps[] = [
                    'key' => 'arrived_delivery_'.$deliveryPoint->getKey(),
                    'label' => 'Đến điểm giao hàng'.$suffix,
                    'state' => 'pending',
                    'location' => $dpName,
                    'address' => $dpAddress,
                    'occurred_at' => $arrivedDeliveryAt?->toIso8601String(),
                    'occurred_at_display' => $arrivedDeliveryAt?->format('H:i d/m/Y'),
                    'detail' => null,
                    'waiting_started_at' => $isWaitingAtDelivery ? $arrivedDeliveryAt->toIso8601String() : null,
                    'waiting_label' => $isWaitingAtDelivery ? 'Đang chờ hạ hàng' : null,
                    'duration_minutes' => $unloadingDuration,
                    'duration_text' => $unloadingDuration !== null ? $this->formatDuration($unloadingDuration) : null,
                    'duration_label' => $unloadingDuration !== null ? 'Thời gian tại điểm giao' : null,
                ];

                $steps[] = [
                    'key' => 'completed_'.$deliveryPoint->getKey(),
                    'label' => 'Giao hàng xong'.$suffix,
                    'state' => 'pending',
                    'location' => $dpName,
                    'address' => null,
                    'occurred_at' => $completedAt?->toIso8601String(),
                    'occurred_at_display' => $completedAt?->format('H:i d/m/Y'),
                    'detail' => $completedAt !== null ? 'Đã hoàn thành giao nhận tại điểm giao' : null,
                    'waiting_started_at' => null,
                    'waiting_label' => null,
                    'duration_minutes' => null,
                    'duration_text' => null,
                    'duration_label' => null,
                ];
            }
        } else {
            $arrivedDeliveryAt = $orderCheckpoints
                ->first(fn (TripCheckpoint $checkpoint): bool => $checkpoint->checkpoint_type === CheckpointType::ArrivedDelivery)
                ?->effectiveOccurredAt();

            $completedAt = $orderCheckpoints
                ->first(fn (TripCheckpoint $checkpoint): bool => $checkpoint->checkpoint_type === CheckpointType::Completed)
                ?->effectiveOccurredAt();

            $unloadingDuration = $this->minutesBetween($arrivedDeliveryAt, $completedAt);
            $isWaitingAtDelivery = $arrivedDeliveryAt !== null && $completedAt === null && ! $isCancelled;

            if ($isWaitingAtDelivery) {
                $waitMinutes = $this->minutesBetween($arrivedDeliveryAt, now()) ?? 0;
                $activeWait = [
                    'label' => 'Đang chờ hạ hàng',
                    'location' => 'Điểm giao hàng',
                    'started_at' => $arrivedDeliveryAt->toIso8601String(),
                    'started_at_display' => $arrivedDeliveryAt->format('H:i d/m'),
                    'minutes' => $waitMinutes,
                    'duration_text' => $this->formatDuration($waitMinutes),
                ];
            }

            $steps[] = [
                'key' => 'arrived_delivery',
                'label' => 'Đến điểm giao hàng',
                'state' => 'pending',
                'location' => 'Chưa có địa chỉ giao',
                'address' => null,
                'occurred_at' => $arrivedDeliveryAt?->toIso8601String(),
                'occurred_at_display' => $arrivedDeliveryAt?->format('H:i d/m/Y'),
                'detail' => null,
                'waiting_started_at' => $isWaitingAtDelivery ? $arrivedDeliveryAt->toIso8601String() : null,
                'waiting_label' => $isWaitingAtDelivery ? 'Đang chờ hạ hàng' : null,
                'duration_minutes' => $unloadingDuration,
                'duration_text' => $unloadingDuration !== null ? $this->formatDuration($unloadingDuration) : null,
                'duration_label' => $unloadingDuration !== null ? 'Thời gian tại điểm giao' : null,
            ];

            $steps[] = [
                'key' => 'completed',
                'label' => 'Giao hàng xong',
                'state' => 'pending',
                'location' => null,
                'address' => null,
                'occurred_at' => $completedAt?->toIso8601String(),
                'occurred_at_display' => $completedAt?->format('H:i d/m/Y'),
                'detail' => $completedAt !== null ? 'Đã hoàn thành giao nhận' : null,
                'waiting_started_at' => null,
                'waiting_label' => null,
                'duration_minutes' => null,
                'duration_text' => null,
                'duration_label' => null,
            ];
        }

        $currentStepIndex = null;
        $latestTimestamp = -1;
        $activeWaitingIndex = null;

        foreach ($steps as $index => $step) {
            if ($step['occurred_at'] === null) {
                continue;
            }

            $steps[$index]['state'] = 'done';

            if ($step['waiting_started_at'] !== null) {
                $activeWaitingIndex = $index;
            }

            $timestamp = strtotime($step['occurred_at']) ?: 0;
            if ($timestamp >= $latestTimestamp) {
                $latestTimestamp = $timestamp;
                $currentStepIndex = $index;
            }
        }

        if ($activeWaitingIndex !== null) {
            $currentStepIndex = $activeWaitingIndex;
        }

        $completionSteps = array_values(array_filter(
            $steps,
            fn (array $step): bool => str_starts_with($step['key'], 'completed'),
        ));
        $allDelivered = $completionSteps !== [] && array_all(
            $completionSteps,
            fn (array $step): bool => $step['occurred_at'] !== null,
        );

        if ($isCancelled) {
            $steps[] = [
                'key' => 'cancelled',
                'label' => 'Đơn hàng đã huỷ',
                'state' => 'cancelled',
                'location' => null,
                'address' => null,
                'occurred_at' => $orderCancelledAt?->toIso8601String(),
                'occurred_at_display' => $orderCancelledAt?->format('H:i d/m/Y'),
                'detail' => null,
                'waiting_started_at' => null,
                'waiting_label' => null,
                'duration_minutes' => null,
                'duration_text' => null,
                'duration_label' => null,
            ];
        } elseif ($currentStepIndex !== null && ! $allDelivered) {
            $steps[$currentStepIndex]['state'] = 'current';
        }

        [$stageLabel, $stageTone] = $this->resolveOrderStage(
            isCancelled: $isCancelled,
            allDelivered: $allDelivered,
            lastCompletedStep: $currentStepIndex !== null ? $steps[$currentStepIndex] : null,
            activeWait: $activeWait,
            isTripStarted: $isTripStarted,
        );

        return [
            'order_id' => (int) $order->getKey(),
            'order_code' => $order->order_code,
            'planned_loading_at' => $order->planned_loading_at?->toIso8601String(),
            'planned_loading_display' => $order->planned_loading_at?->format('H:i d/m'),
            'stage_label' => $stageLabel,
            'stage_tone' => $stageTone,
            'active_wait' => $activeWait,
            'steps' => $steps,
        ];
    }

    /**
     * @param  Collection<int, TripCheckpoint>  $orderCheckpoints
     */
    private function findDeliveryCheckpointTime(
        Collection $orderCheckpoints,
        CheckpointType $type,
        OrderDeliveryPoint $deliveryPoint,
        bool $allowNullDeliveryPointFallback,
    ): ?CarbonInterface {
        $matched = $orderCheckpoints->first(
            fn (TripCheckpoint $checkpoint): bool => $checkpoint->checkpoint_type === $type
                && (int) $checkpoint->delivery_point_id === (int) $deliveryPoint->getKey(),
        );

        if ($matched !== null) {
            return $matched->effectiveOccurredAt();
        }

        if ($allowNullDeliveryPointFallback) {
            return $orderCheckpoints->first(
                fn (TripCheckpoint $checkpoint): bool => $checkpoint->checkpoint_type === $type
                    && $checkpoint->delivery_point_id === null,
            )?->effectiveOccurredAt();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $lastCompletedStep
     * @param  array<string, mixed>|null  $activeWait
     * @return array{0: string, 1: string}
     */
    private function resolveOrderStage(
        bool $isCancelled,
        bool $allDelivered,
        ?array $lastCompletedStep,
        ?array $activeWait,
        bool $isTripStarted,
    ): array {
        if ($isCancelled) {
            return ['Đơn hàng đã huỷ', 'danger'];
        }

        if ($allDelivered) {
            return ['Đã giao hàng xong', 'success'];
        }

        if ($activeWait !== null) {
            $isUnloading = $activeWait['label'] === 'Đang chờ hạ hàng';

            return [
                $isUnloading ? 'Xe đã đến điểm giao — Đang chờ hạ hàng' : 'Xe đã đến điểm lấy hàng',
                $isUnloading ? 'warning' : 'info',
            ];
        }

        if ($lastCompletedStep !== null) {
            $key = (string) $lastCompletedStep['key'];

            if ($key === 'left_pickup' || str_starts_with($key, 'completed')) {
                return ['Xe đang trên đường đi giao hàng', 'info'];
            }
        }

        if ($isTripStarted) {
            return ['Xe đang di chuyển đến điểm lấy hàng', 'info'];
        }

        return ['Chờ xe bắt đầu hành trình', 'gray'];
    }

    private function minutesBetween(?CarbonInterface $from, ?CarbonInterface $to): ?int
    {
        if ($from === null || $to === null || $to->lt($from)) {
            return null;
        }

        return (int) floor($from->diffInSeconds($to) / 60);
    }

    public function formatDuration(int $minutes): string
    {
        if ($minutes < 1) {
            return 'dưới 1 phút';
        }

        $hours = intdiv($minutes, 60);
        $remainingMinutes = $minutes % 60;

        if ($hours === 0) {
            return $remainingMinutes.' phút';
        }

        return $remainingMinutes > 0
            ? $hours.' giờ '.$remainingMinutes.' phút'
            : $hours.' giờ';
    }

    public function isFinished(Trip $trip): bool
    {
        return in_array($trip->status, [TripStatus::Completed, TripStatus::Cancelled], true);
    }

    private function isStale(?CarbonInterface $lastUpdate): bool
    {
        return $lastUpdate === null || $lastUpdate->lt(now()->subMinutes(self::STALE_MINUTES));
    }

    private function locationDescription(?string $name, ?string $address): string
    {
        $name = trim((string) $name);
        $address = trim((string) $address);

        if ($name !== '' && $address !== '' && $name !== $address) {
            return $name.' — '.$address;
        }

        return $name !== '' ? $name : $address;
    }
}
