<?php

namespace App\Services\Shift;

use App\Enums\ShiftType;
use App\Models\DriverShift;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Bảng công lái xe: tách công X / X/2 / Y/2 theo giờ vào - ra ca thực tế (không theo loại ca lái xe chọn).
 * Ngày công tính từ 08:00 hôm đó đến 08:00 hôm sau (có du di vào sớm), gồm khung ngày 08:00-20:00 và khung đêm 20:00-08:00.
 */
class DriverTimesheetService
{
    /**
     * Số giờ tối thiểu làm trong một khung (ngày / đêm) để được tính nửa công của khung đó.
     */
    public const MIN_HALF_HOURS = 4;

    /**
     * Ca thuộc ngày công nào và được tính X, X/2 hay Y/2.
     *
     * @return array{date: string, day: bool, night: bool, type: ShiftType}
     */
    public static function classify(CarbonInterface $start, CarbonInterface $end): array
    {
        $date = ShiftScheduleService::getShiftDateForStart($start);
        $dayStart = $date->copy()->setTime(8, 0);
        $nightStart = $date->copy()->setTime(20, 0);
        $nightEnd = $dayStart->copy()->addDay();

        $dayHours = self::overlapHours($start, $end, $dayStart, $nightStart);
        $nightHours = self::overlapHours($start, $end, $nightStart, $nightEnd);

        $day = $dayHours >= self::MIN_HALF_HOURS;
        $night = $nightHours >= self::MIN_HALF_HOURS;

        if (! $day && ! $night) {
            $day = $dayHours >= $nightHours;
            $night = ! $day;
        }

        return [
            'date' => $date->toDateString(),
            'day' => $day,
            'night' => $night,
            'type' => self::typeFor($day, $night),
        ];
    }

    /**
     * Bảng công của một tháng: mỗi lái xe một dòng, mỗi ngày một ô, kèm dòng tổng theo ngày.
     *
     * @return array{
     *     days: list<Carbon>,
     *     rows: list<array{driver: User, cells: array<string, ShiftType>, total: float}>,
     *     totals: array<string, array{full: int, morning_half: int, night_half: int}>
     * }
     */
    public static function forMonth(CarbonInterface $month, ?string $station = null): array
    {
        $firstDay = Carbon::parse($month)->startOfMonth();
        $days = collect(range(0, $firstDay->daysInMonth - 1))->map(fn (int $i) => $firstDay->copy()->addDays($i));
        $dayKeys = $days->map->toDateString()->all();

        $shifts = DriverShift::query()
            ->whereBetween('start_time', [$firstDay->copy()->subDay(), $firstDay->copy()->addMonthNoOverflow()->addDay()])
            ->get(['driver_id', 'start_time', 'end_time']);

        /** @var array<int, array<string, array{day: bool, night: bool}>> $halves */
        $halves = [];
        foreach ($shifts as $shift) {
            $result = self::classify($shift->start_time, self::effectiveEnd($shift));
            if (! in_array($result['date'], $dayKeys, true)) {
                continue;
            }

            $current = $halves[$shift->driver_id][$result['date']] ?? ['day' => false, 'night' => false];
            $halves[$shift->driver_id][$result['date']] = [
                'day' => $current['day'] || $result['day'],
                'night' => $current['night'] || $result['night'],
            ];
        }

        $drivers = User::query()
            ->role('driver')
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', array_keys($halves)))
            ->when($station, fn ($q) => $q->where('station', $station))
            ->orderBy('name')
            ->get();

        $totals = array_fill_keys($dayKeys, ['full' => 0, 'morning_half' => 0, 'night_half' => 0]);
        $rows = [];

        foreach ($drivers as $driver) {
            $cells = [];
            foreach ($halves[$driver->id] ?? [] as $date => $half) {
                $type = self::typeFor($half['day'], $half['night']);
                $cells[$date] = $type;
                $totals[$date][self::totalKey($type)]++;
            }

            $rows[] = [
                'driver' => $driver,
                'cells' => $cells,
                'total' => (float) array_sum(array_map(fn (ShiftType $type) => $type === ShiftType::Full ? 1.0 : 0.5, $cells)),
            ];
        }

        return ['days' => $days->all(), 'rows' => $rows, 'totals' => $totals];
    }

    public static function label(ShiftType $type): string
    {
        return match ($type) {
            ShiftType::Full => 'X',
            ShiftType::MorningHalf => 'X/2',
            ShiftType::NightHalf => 'Y/2',
        };
    }

    /**
     * Ca chưa thoát tính đến hiện tại, nhưng không vượt quá 08:00 sáng hôm sau của ngày công.
     */
    private static function effectiveEnd(DriverShift $shift): Carbon
    {
        if ($shift->end_time) {
            return $shift->end_time;
        }

        $dayEnd = ShiftScheduleService::getShiftDateForStart($shift->start_time)->addDay()->setTime(8, 0);

        return Carbon::now()->min($dayEnd);
    }

    private static function overlapHours(CarbonInterface $start, CarbonInterface $end, CarbonInterface $from, CarbonInterface $to): float
    {
        $overlapStart = $start->max($from);
        $overlapEnd = $end->min($to);

        return $overlapEnd->gt($overlapStart) ? $overlapStart->diffInMinutes($overlapEnd) / 60 : 0.0;
    }

    private static function typeFor(bool $day, bool $night): ShiftType
    {
        return match (true) {
            $day && $night => ShiftType::Full,
            $night => ShiftType::NightHalf,
            default => ShiftType::MorningHalf,
        };
    }

    public static function totalKey(ShiftType $type): string
    {
        return match ($type) {
            ShiftType::Full => 'full',
            ShiftType::MorningHalf => 'morning_half',
            ShiftType::NightHalf => 'night_half',
        };
    }
}
