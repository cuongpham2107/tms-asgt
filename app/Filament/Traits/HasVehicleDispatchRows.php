<?php

namespace App\Filament\Traits;

use App\Enums\TripStatus;
use App\Enums\VehicleOwnerType;
use App\Filament\Pages\VehicleDispatchBoard;
use App\Models\Trip;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Dữ liệu bảng "Kiểm soát tình trạng xe": dùng chung cho page (bảng Filament/action) và widget React.
 * Lớp dùng trait cần các thuộc tính: searchQuery, sortBy, sortDirection, activeOwnerType, activeStation, activeMovementStatus.
 */
trait HasVehicleDispatchRows
{
    public function getGroupedVehicles(): array
    {
        [$shiftStart, $shiftEnd] = VehicleDispatchBoard::getShiftWindow();
        $runningValues = array_map(fn (TripStatus $s) => $s->value, VehicleDispatchBoard::runningTripStatuses());
        $isRent = (($this->activeOwnerType ?? 'company') === 'rent')
            || (($this->activeTab ?? 'vehicles') === 'rent');

        $vehicles = Vehicle::query()
            ->where('vehicles.is_active', true)
            ->whereIn(
                'vehicles.type',
                $isRent
                    ? [VehicleOwnerType::Rent->value, 'rent']
                    : [VehicleOwnerType::Company->value, 'company']
            )
            ->with([
                'driver.driverShifts' => fn ($q) => $q->whereNull('end_time'),
                'evenDriver',
                'oddDriver',
                'drivers',
                'selectedShifts' => fn ($q) => $q
                    ->whereNull('end_time')
                    ->where('start_time', '<=', now())
                    ->latest('start_time')
                    ->with(['driver.driverShifts' => fn ($sq) => $sq->whereNull('end_time')]),
                'trips' => function ($q) use ($shiftStart, $shiftEnd, $runningValues, $isRent) {
                    $q->where(function ($bdscQ) {
                        $bdscQ->where('is_bdsc', false)
                            ->orWhereNotNull('driver_id');
                    })->when($isRent, fn ($rentQ) => $rentQ
                        // Xe thuê: mọi chuyến chưa xong; chuyến hoàn thành giữ đến mốc 9h sáng kế tiếp.
                        ->where('status', '!=', TripStatus::Cancelled->value)
                        ->where(fn ($doneQ) => $doneQ->where('status', '!=', TripStatus::Completed->value)
                            ->orWhere('completed_at', '>=', self::rentCompletedCutoff()))
                    )->when(! $isRent, fn ($companyQ) => $companyQ->where(function ($sub) use ($shiftStart, $shiftEnd, $runningValues, $isRent) {
                        $sub->whereBetween('started_at', [$shiftStart, $shiftEnd])
                            ->orWhereBetween('completed_at', [$shiftStart, $shiftEnd])
                            ->orWhere(function ($pendingQ) use ($shiftStart, $shiftEnd, $isRent) {
                                $pendingQ->where('status', TripStatus::Pending->value)
                                    ->when(! $isRent, function ($dateQ) use ($shiftStart, $shiftEnd) {
                                        $dateQ->where(function ($dq) use ($shiftStart, $shiftEnd) {
                                            $dq->whereBetween('started_at', [$shiftStart, $shiftEnd])
                                                ->orWhereBetween('created_at', [$shiftStart, $shiftEnd]);
                                        });
                                    });
                            })
                            ->orWhereIn('status', $runningValues)
                            ->orWhere('is_paused', true)
                            ->orWhereHas('kmReports', fn ($kr) => $kr->where('status', 'pending'));
                    }))->with([
                        'checkpoints',
                        'driver.driverShifts' => fn ($dq) => $dq->whereNull('end_time'),
                        'startLocation.area',
                        'endLocation.area',
                        'orders.area',
                        'orders.customer',
                        'orders.pickupLocation.area',
                        'orders.deliveryPoints.location.area',
                        'latestPendingKmReport',
                    ]);
                },
            ])
            ->get();

        // Batch 1 query lấy thời điểm hoàn thành chuyến gần nhất thay cho correlated selectSub per row.
        $lastCompletedByVehicle = $vehicles->isNotEmpty()
            ? DB::table('trips')
                ->select('vehicle_id')
                ->selectRaw('MAX(COALESCE(completed_at, started_at, updated_at)) as last_at')
                ->whereIn('vehicle_id', $vehicles->modelKeys())
                ->where('status', TripStatus::Completed->value)
                ->groupBy('vehicle_id')
                ->pluck('last_at', 'vehicle_id')
            : collect();

        foreach ($vehicles as $vehicle) {
            $vehicle->setAttribute('last_completed_trip_at', $lastCompletedByVehicle->get($vehicle->id));
            $vehicle->freezeActiveTrip();
        }

        if (! $isRent) {
            VehicleDispatchBoard::markSupersededShiftDrivers($vehicles);
        }

        // Sheet Xe thuê: mỗi chuyến 1 dòng (không gộp theo biển số).
        if ($isRent) {
            $vehicles = $vehicles
                ->flatMap(fn (Vehicle $vehicle) => $vehicle->trips->map(fn (Trip $trip): Vehicle => $vehicle->forTripRow($trip)))
                ->values();
        }

        if (filled($this->searchQuery)) {
            $term = mb_strtolower(trim($this->searchQuery));

            $vehicles = $vehicles->filter(fn (Vehicle $vehicle): bool => str_contains(mb_strtolower((string) $vehicle->plate_number), $term)
                || str_contains(mb_strtolower(VehicleDispatchBoard::getDriverName($vehicle)), $term)
                || str_contains(mb_strtolower(VehicleDispatchBoard::getCustomerLabel($vehicle)), $term)
                || str_contains(mb_strtolower(VehicleDispatchBoard::getPickupPoint($vehicle)), $term)
                || str_contains(mb_strtolower(VehicleDispatchBoard::getDeliveryPoint($vehicle)), $term));
        }

        $stationOrder = [
            'NB' => 'Nội Bài (NB)',
            'BN' => 'Bắc Ninh (BN)',
            'TN' => 'Thái Nguyên (TN)',
            'Province' => 'Ngoại tỉnh (Province)',
            'OTHER' => 'Khác',
        ];

        $grouped = [];
        foreach ($stationOrder as $code => $title) {
            $grouped[$code] = [
                'code' => $code,
                'title' => $title,
                'vehicles' => collect(),
            ];
        }

        foreach ($vehicles as $vehicle) {
            $code = VehicleDispatchBoard::resolveVehicleLocationGroup($vehicle);

            if (! isset($grouped[$code])) {
                $code = 'OTHER';
            }

            $grouped[$code]['vehicles']->push($vehicle);
        }

        $needOrderPriority = $this->sortBy === 'order_type';

        foreach ($grouped as $code => &$group) {
            if ($group['vehicles']->isEmpty()) {
                continue;
            }

            // Tính trước khoá sắp xếp O(N) thay vì gọi helper lặp lại O(N log N) trong hàm so sánh.
            $sortMeta = [];
            foreach ($group['vehicles'] as $v) {
                $plannedTs = $isRent ? VehicleDispatchBoard::getPlannedLoadingTimestamp($v) : null;
                $fallbackTs = $isRent
                    ? ($v->active_trip?->started_at?->getTimestamp() ?? $v->active_trip?->created_at?->getTimestamp() ?? PHP_INT_MAX)
                    : 0;

                $sortMeta[spl_object_id($v)] = [
                    'plannedTs' => $plannedTs ?? PHP_INT_MAX,
                    'fallbackTs' => $fallbackTs,
                    'order' => $needOrderPriority ? VehicleDispatchBoard::getOrderTypeSortPriority($v) : 0,
                    'status' => $this->sortBy !== 'plate_number' ? VehicleDispatchBoard::getTripStatusSortPriority($v) : 0,
                ];
            }

            $group['vehicles'] = $group['vehicles']
                ->sort(function (Vehicle $a, Vehicle $b) use ($isRent, $sortMeta) {
                    if ($this->sortBy === 'plate_number') {
                        $cmp = strnatcasecmp($a->plate_number, $b->plate_number);

                        return $this->sortDirection === 'desc' ? -$cmp : $cmp;
                    }

                    if ($this->sortBy === 'order_type') {
                        $orderPrioA = $sortMeta[spl_object_id($a)]['order'];
                        $orderPrioB = $sortMeta[spl_object_id($b)]['order'];

                        if ($orderPrioA !== $orderPrioB) {
                            return $this->sortDirection === 'desc'
                                ? ($orderPrioB <=> $orderPrioA)
                                : ($orderPrioA <=> $orderPrioB);
                        }
                    } elseif ($isRent) {
                        // Mặc định trên sheet Xe thuê: cố định thứ tự tăng dần theo "Thời gian dự kiến đóng"
                        // (sớm ở trên, muộn ở dưới) để dòng không bị nhảy vị trí mỗi khi đổi trạng thái.
                        $plannedA = $sortMeta[spl_object_id($a)]['plannedTs'];
                        $plannedB = $sortMeta[spl_object_id($b)]['plannedTs'];

                        if ($plannedA !== $plannedB) {
                            return $plannedA <=> $plannedB;
                        }

                        $fallbackA = $sortMeta[spl_object_id($a)]['fallbackTs'];
                        $fallbackB = $sortMeta[spl_object_id($b)]['fallbackTs'];

                        if ($fallbackA !== $fallbackB) {
                            return $fallbackA <=> $fallbackB;
                        }

                        return ($a->active_trip?->id <=> $b->active_trip?->id)
                            ?: strnatcasecmp($a->plate_number, $b->plate_number);
                    }

                    // Tiếp theo: gom theo nhóm trạng thái, cùng trạng thái thì theo BSX
                    $prioA = $sortMeta[spl_object_id($a)]['status'];
                    $prioB = $sortMeta[spl_object_id($b)]['status'];

                    if ($prioA !== $prioB) {
                        return $this->sortDirection === 'desc'
                            ? ($prioB <=> $prioA)
                            : ($prioA <=> $prioB);
                    }

                    return strnatcasecmp($a->plate_number, $b->plate_number)
                        ?: ($a->active_trip?->id <=> $b->active_trip?->id);
                })
                ->values();
        }

        return array_filter($grouped, fn ($g) => $g['vehicles']->isNotEmpty());
    }

    /**
     * Mốc ẩn chuyến hoàn thành trên sheet Xe thuê: 9h sáng gần nhất đã qua.
     */
    public static function rentCompletedCutoff(): Carbon
    {
        $cutoff = now()->setTime(9, 0);

        return now()->lt($cutoff) ? $cutoff->subDay() : $cutoff;
    }
}
