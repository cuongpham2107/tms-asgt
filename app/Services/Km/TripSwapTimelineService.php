<?php

namespace App\Services\Km;

use App\Enums\CheckpointType;
use App\Models\DriverShift;
use App\Models\DriverSwap;
use App\Models\Trip;
use App\Models\TripCheckpoint;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Xác định mốc bàn giao, khoảng trống giao ca không lái xe (unmanned gaps) và khoảng cầm xe của từng tài xế
 * trên các chuyến có đảo lái. Dùng chung cho Excel bảng kê và Báo cáo chuyến/km tài xế.
 */
class TripSwapTimelineService
{
    /**
     * Tính timeline đảo lái cho danh sách chuyến (truy vấn batch, không N+1).
     *
     * @param  Collection<int, Trip>  $trips
     * @param  array<int, TripKmData>|null  $kmDataByTrip
     * @return array<int, array{
     *     unmanned_gaps: list<array{start: Carbon, end: Carbon, minutes: int}>,
     *     total_gap_minutes: int,
     *     drivers: list<array{driver_id: int, start_at: ?Carbon, end_at: ?Carbon, swap_at: ?Carbon}>
     * }>
     */
    public function forTrips(Collection $trips, ?array $kmDataByTrip = null): array
    {
        $tripIds = $trips->pluck('id')->filter()->unique()->values()->all();
        if ($tripIds === []) {
            return [];
        }

        if ($kmDataByTrip === null) {
            $swapTripIds = DriverSwap::whereIn('trip_id', $tripIds)
                ->distinct()
                ->pluck('trip_id')
                ->merge(
                    TripCheckpoint::whereIn('trip_id', $tripIds)
                        ->where('checkpoint_type', CheckpointType::DriverSwap)
                        ->distinct()
                        ->pluck('trip_id')
                )
                ->unique()
                ->flip();

            if ($swapTripIds->isEmpty()) {
                return [];
            }

            $kmDataByTrip = TripKmData::forTrips(
                $trips->filter(fn (Trip $trip): bool => $trip->id !== null && $swapTripIds->has($trip->id))
            );
        }

        if ($kmDataByTrip === []) {
            return [];
        }

        $tripsById = $trips->whereNotNull('id')->keyBy('id');
        $handoversByTrip = [];
        $driverIdsByTrip = [];
        $shiftIds = [];
        $fallbackShiftDriverIds = [];

        foreach ($kmDataByTrip as $tripId => $tripKmData) {
            $trip = $tripsById->get($tripId);
            if (! $trip instanceof Trip) {
                continue;
            }

            $segments = TripKmSplitService::segments($trip, $tripKmData);
            if ($segments === []) {
                continue;
            }

            // Thứ tự lượt cầm lái; chỉ gộp đoạn liền nhau cùng tài xế để A → B → A vẫn là 3 lượt.
            $driverIds = [];
            foreach ($segments as [, , , $driverId]) {
                if ($driverId !== null && end($driverIds) !== (int) $driverId) {
                    $driverIds[] = (int) $driverId;
                }
            }

            if (count(array_unique($driverIds)) < 2) {
                continue;
            }

            $handovers = TripKmSplitService::handoverPoints($trip, $tripKmData);
            $handoversByTrip[$tripId] = $handovers;
            $driverIdsByTrip[$tripId] = $driverIds;

            foreach ($handovers as $point) {
                if (! empty($point['to_shift_id'])) {
                    $shiftIds[(int) $point['to_shift_id']] = true;
                } elseif (! empty($point['to_driver_id'])) {
                    $fallbackShiftDriverIds[(int) $point['to_driver_id']] = true;
                }
            }
        }

        if ($driverIdsByTrip === []) {
            return [];
        }

        /** @var Collection<int, DriverShift> $shiftsById */
        $shiftsById = $shiftIds !== []
            ? DriverShift::query()->whereIn('id', array_keys($shiftIds))->get()->keyBy('id')
            : collect();

        /** @var Collection<int, Collection<int, DriverShift>> $fallbackShiftsByDriver */
        $fallbackShiftsByDriver = $fallbackShiftDriverIds !== []
            ? DriverShift::query()
                ->whereIn('driver_id', array_keys($fallbackShiftDriverIds))
                ->orderBy('start_time')
                ->get()
                ->groupBy('driver_id')
            : collect();

        $result = [];

        foreach ($driverIdsByTrip as $tripId => $driverIds) {
            $tripKmData = $kmDataByTrip[$tripId];
            $handovers = $handoversByTrip[$tripId];
            $driverCount = count($driverIds);

            $rawGaps = [];
            $swapTimes = [];
            $takeoverTimes = [];
            $cursor = 0;

            for ($idx = 0; $idx < $driverCount - 1; $idx++) {
                $fromDriverId = $driverIds[$idx];
                $toDriverId = $driverIds[$idx + 1];
                $point = $this->findHandoverPoint($handovers, $fromDriverId, $toDriverId, $cursor);

                if ($point === null) {
                    $swapTimes[$idx] = null;
                    $takeoverTimes[$idx] = null;

                    continue;
                }

                $swapAt = $point['at']->copy()->second(0);
                $toShift = ! empty($point['to_shift_id'])
                    ? $shiftsById->get((int) $point['to_shift_id'])
                    : $this->resolveFallbackShift($fallbackShiftsByDriver->get($toDriverId, collect()), $swapAt);

                $toShiftStart = $toShift?->start_time?->copy()->second(0);
                $takeoverAt = ($toShiftStart !== null && $toShiftStart->gt($swapAt))
                    ? $toShiftStart
                    : $swapAt;

                // Phòng vệ dữ liệu cũ: không để mốc nhận ca vượt sau checkpoint thực tế đầu tiên của tài xế nhận.
                $firstToDriverCp = $this->firstNonSwapCheckpointForDriverAfter($tripKmData, $toDriverId, $swapAt);
                if ($firstToDriverCp !== null && $takeoverAt->gt($firstToDriverCp)) {
                    $takeoverAt = $firstToDriverCp->gt($swapAt) ? $firstToDriverCp : $swapAt;
                }

                $swapTimes[$idx] = $swapAt;
                $takeoverTimes[$idx] = $takeoverAt;

                if ($takeoverAt->gt($swapAt)) {
                    $rawGaps[] = [$swapAt, $takeoverAt];
                }
            }

            $mergedGaps = $this->mergeIntervals($rawGaps);
            $unmannedGaps = array_map(
                fn (array $interval): array => [
                    'start' => $interval[0],
                    'end' => $interval[1],
                    'minutes' => (int) $interval[0]->diffInMinutes($interval[1]),
                ],
                $mergedGaps,
            );

            $drivers = [];
            foreach ($driverIds as $idx => $driverId) {
                $drivers[] = [
                    'driver_id' => $driverId,
                    'start_at' => $idx === 0 ? null : ($takeoverTimes[$idx - 1] ?? null),
                    'end_at' => $idx < $driverCount - 1 ? ($swapTimes[$idx] ?? null) : null,
                    'swap_at' => $idx < $driverCount - 1 ? ($swapTimes[$idx] ?? null) : null,
                ];
            }

            $result[$tripId] = [
                'unmanned_gaps' => $unmannedGaps,
                'total_gap_minutes' => array_sum(array_column($unmannedGaps, 'minutes')),
                'drivers' => $drivers,
            ];
        }

        return $result;
    }

    /**
     * Tính số phút của khoảng [start, end] sau khi trừ phần giao với các khoảng trống giao ca.
     *
     * @param  list<array{start: Carbon, end: Carbon, minutes?: int}>  $unmannedGaps
     */
    public static function subtractGaps(?Carbon $start, ?Carbon $end, array $unmannedGaps): ?int
    {
        if ($start === null || $end === null) {
            return null;
        }

        $s = $start->copy()->second(0);
        $e = $end->copy()->second(0);

        if ($e->lte($s)) {
            return 0;
        }

        $total = (int) $s->diffInMinutes($e);
        if ($unmannedGaps === []) {
            return $total;
        }

        $gapOverlap = 0;
        foreach ($unmannedGaps as $gap) {
            $gapOverlap += self::overlapMinutes($s, $e, $gap['start'], $gap['end']);
        }

        return max(0, $total - $gapOverlap);
    }

    /**
     * Số phút giao nhau giữa hai khoảng thời gian [aStart, aEnd] và [bStart, bEnd] (làm tròn theo phút).
     */
    public static function overlapMinutes(Carbon $aStart, Carbon $aEnd, Carbon $bStart, Carbon $bEnd): int
    {
        $a1 = $aStart->copy()->second(0);
        $a2 = $aEnd->copy()->second(0);
        $b1 = $bStart->copy()->second(0);
        $b2 = $bEnd->copy()->second(0);

        $start = $a1->gt($b1) ? $a1 : $b1;
        $end = $a2->lt($b2) ? $a2 : $b2;

        return $end->gt($start) ? (int) $start->diffInMinutes($end) : 0;
    }

    /**
     * Tính số phút chờ (gồm đóng hàng, di chuyển/chờ vào kho và hạ hàng) và chuỗi diễn giải chi tiết
     * các chặng thuộc về một tài xế trong khung ca của tài xế đó.
     *
     * @param  array{start_at: ?Carbon, end_at: ?Carbon}  $driverWindow
     * @param  list<array{0: Carbon, 1: Carbon}>  $loadingIntervals
     * @param  list<array{0: Carbon, 1: Carbon}>  $unloadingIntervals
     * @param  list<array{start: Carbon, end: Carbon, minutes?: int}>  $unmannedGaps
     * @param  list<array{0: Carbon, 1: Carbon}>  $travelIntervals
     * @return array{loading: int, travel: int, unloading: int, total: int, detail: string}
     */
    public static function driverWaitingMinutes(
        array $driverWindow,
        array $loadingIntervals,
        array $unloadingIntervals,
        array $unmannedGaps = [],
        array $travelIntervals = [],
    ): array {
        /** @var list<array{start: int, order: int, text: string}> $segments */
        $segments = [];
        $sequence = 0;

        $collect = function (array $intervals, string $label) use ($driverWindow, $unmannedGaps, &$segments, &$sequence): int {
            $total = 0;

            foreach ($intervals as [$ivStart, $ivEnd]) {
                $s = $ivStart->copy()->second(0);
                $e = $ivEnd->copy()->second(0);
                if ($e->lte($s)) {
                    continue;
                }

                $wStart = $driverWindow['start_at']?->copy()->second(0) ?? $s;
                $wEnd = $driverWindow['end_at']?->copy()->second(0) ?? $e;

                $clippedStart = $s->gt($wStart) ? $s : $wStart;
                $clippedEnd = $e->lt($wEnd) ? $e : $wEnd;

                if ($clippedEnd->lte($clippedStart)) {
                    continue;
                }

                foreach (self::sliceByGaps($clippedStart, $clippedEnd, $unmannedGaps) as [$segStart, $segEnd]) {
                    $mins = (int) $segStart->diffInMinutes($segEnd);
                    if ($mins <= 0) {
                        continue;
                    }

                    $total += $mins;
                    $range = $segStart->isSameDay($segEnd)
                        ? $segStart->format('H:i').'–'.$segEnd->format('H:i')
                        : $segStart->format('d/m H:i').'–'.$segEnd->format('d/m H:i');
                    $segments[] = [
                        'start' => $segStart->getTimestamp(),
                        'order' => $sequence++,
                        'text' => "{$label} {$range} ({$mins}')",
                    ];
                }
            }

            return $total;
        };

        $loading = $collect($loadingIntervals, 'Đóng');
        $travel = $collect($travelIntervals, 'Di chuyển');
        $unloading = $collect($unloadingIntervals, 'Hạ');

        usort($segments, static fn (array $a, array $b): int => ($a['start'] <=> $b['start']) ?: ($a['order'] <=> $b['order']));

        return [
            'loading' => $loading,
            'travel' => $travel,
            'unloading' => $unloading,
            'total' => $loading + $travel + $unloading,
            'detail' => implode(' + ', array_column($segments, 'text')),
        ];
    }

    /**
     * Cắt khoảng [start, end] thành các đoạn con nằm ngoài danh sách unmannedGaps.
     *
     * @param  list<array{start: Carbon, end: Carbon, minutes?: int}>  $unmannedGaps
     * @return list<array{0: Carbon, 1: Carbon}>
     */
    private static function sliceByGaps(Carbon $start, Carbon $end, array $unmannedGaps): array
    {
        if ($end->lte($start)) {
            return [];
        }

        if ($unmannedGaps === []) {
            return [[$start, $end]];
        }

        $segments = [[$start, $end]];

        foreach ($unmannedGaps as $gap) {
            $gStart = $gap['start']->copy()->second(0);
            $gEnd = $gap['end']->copy()->second(0);
            $next = [];

            foreach ($segments as [$segStart, $segEnd]) {
                if ($gEnd->lte($segStart) || $gStart->gte($segEnd)) {
                    $next[] = [$segStart, $segEnd];

                    continue;
                }

                if ($gStart->gt($segStart)) {
                    $next[] = [$segStart, $gStart];
                }

                if ($gEnd->lt($segEnd)) {
                    $next[] = [$gEnd, $segEnd];
                }
            }

            $segments = $next;
        }

        return $segments;
    }

    /**
     * @param  list<array{km: float, at: Carbon, from_driver_id: ?int, to_driver_id: ?int, from_shift_id: ?int, to_shift_id: ?int}>  $handovers
     * @return array{km: float, at: Carbon, from_driver_id: ?int, to_driver_id: ?int, from_shift_id: ?int, to_shift_id: ?int}|null
     */
    private function findHandoverPoint(array $handovers, int $fromDriverId, int $toDriverId, int &$cursor): ?array
    {
        $total = count($handovers);

        for ($i = $cursor; $i < $total; $i++) {
            $point = $handovers[$i];
            if ((int) ($point['from_driver_id'] ?? 0) === $fromDriverId && (int) ($point['to_driver_id'] ?? 0) === $toDriverId) {
                $cursor = $i + 1;

                return $point;
            }
        }

        for ($i = $cursor; $i < $total; $i++) {
            $point = $handovers[$i];
            if ((int) ($point['to_driver_id'] ?? 0) === $toDriverId && (int) ($point['from_driver_id'] ?? 0) !== $toDriverId) {
                $cursor = $i + 1;

                return $point;
            }
        }

        foreach ($handovers as $i => $point) {
            if ((int) ($point['to_driver_id'] ?? 0) === $toDriverId && (int) ($point['from_driver_id'] ?? 0) !== $toDriverId) {
                $cursor = max($cursor, $i + 1);

                return $point;
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, DriverShift>  $shifts
     */
    private function resolveFallbackShift(Collection $shifts, Carbon $swapAt): ?DriverShift
    {
        if ($shifts->isEmpty()) {
            return null;
        }

        // 1. Ca đang mở tại thời điểm bàn giao (đảo lái trực tiếp trong ca)
        $covering = $shifts->first(function (DriverShift $shift) use ($swapAt): bool {
            if ($shift->start_time === null || $shift->start_time->gt($swapAt)) {
                return false;
            }

            return $shift->end_time === null || $shift->end_time->gte($swapAt);
        });

        if ($covering instanceof DriverShift) {
            return $covering;
        }

        // 2. Ca gần nhất bắt đầu sau thời điểm bàn giao trong vòng 16 giờ (đảo lái giao ca)
        $windowEnd = $swapAt->copy()->addHours(16);

        return $shifts->first(fn (DriverShift $shift): bool => $shift->start_time !== null
            && $shift->start_time->gt($swapAt)
            && $shift->start_time->lte($windowEnd));
    }

    private function firstNonSwapCheckpointForDriverAfter(TripKmData $data, int $driverId, Carbon $swapAt): ?Carbon
    {
        $cp = $data->checkpoints
            ->filter(function (TripCheckpoint $cp) use ($driverId, $swapAt): bool {
                $type = $cp->getRawOriginal('checkpoint_type') ?? $cp->checkpoint_type?->value;
                $at = $cp->effectiveOccurredAt();

                return $type !== CheckpointType::DriverSwap->value
                    && (int) $cp->driver_id === $driverId
                    && $at !== null
                    && $at->gte($swapAt);
            })
            ->sortBy(fn (TripCheckpoint $cp): array => [$cp->effectiveOccurredAt()?->getTimestamp() ?? 0, $cp->id])
            ->first();

        return $cp?->effectiveOccurredAt()?->copy()->second(0);
    }

    /**
     * Gộp các khoảng thời gian chồng lấn để không trừ trùng.
     *
     * @param  list<array{0: Carbon, 1: Carbon}>  $intervals
     * @return list<array{0: Carbon, 1: Carbon}>
     */
    private function mergeIntervals(array $intervals): array
    {
        if (count($intervals) <= 1) {
            return $intervals;
        }

        usort($intervals, fn (array $a, array $b): int => $a[0]->getTimestamp() <=> $b[0]->getTimestamp());

        $merged = [$intervals[0]];
        foreach (array_slice($intervals, 1) as [$start, $end]) {
            $lastIndex = count($merged) - 1;
            if ($start->lte($merged[$lastIndex][1])) {
                if ($end->gt($merged[$lastIndex][1])) {
                    $merged[$lastIndex][1] = $end;
                }
            } else {
                $merged[] = [$start, $end];
            }
        }

        return $merged;
    }
}
