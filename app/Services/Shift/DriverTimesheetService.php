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
     * Ca đã kết thúc mà không khung nào đủ số giờ này thì không tự tính công (ô hiện "!" để người làm công xem lại).
     */
    public const MIN_HALF_HOURS = 6;

    /**
     * Ca thuộc ngày công nào và được tính X, X/2 hay Y/2; type null là ca thiếu giờ (không khung nào đủ MIN_HALF_HOURS).
     * $isOngoing: ca chưa thoát vẫn tạm tính nửa công theo khung làm nhiều giờ hơn, để không báo thiếu giờ khi ca mới bắt đầu.
     *
     * @return array{date: string, day: bool, night: bool, type: ?ShiftType, day_hours: float, night_hours: float}
     */
    public static function classify(CarbonInterface $start, CarbonInterface $end, bool $isOngoing = false): array
    {
        $date = ShiftScheduleService::getShiftDateForStart($start);
        $dayStart = $date->copy()->setTime(8, 0);
        $nightStart = $date->copy()->setTime(20, 0);
        $nightEnd = $dayStart->copy()->addDay();

        $dayHours = self::overlapHours($start, $end, $dayStart, $nightStart);
        $nightHours = self::overlapHours($start, $end, $nightStart, $nightEnd);

        $day = $dayHours >= self::MIN_HALF_HOURS;
        $night = $nightHours >= self::MIN_HALF_HOURS;

        if ($isOngoing && ! $day && ! $night) {
            $day = $dayHours >= $nightHours;
            $night = ! $day;
        }

        return [
            'date' => $date->toDateString(),
            'day' => $day,
            'night' => $night,
            'type' => self::typeFor($day, $night),
            'day_hours' => round($dayHours, 2),
            'night_hours' => round($nightHours, 2),
        ];
    }

    /**
     * Bảng công của một tháng: mỗi lái xe một dòng (xếp theo số trong mã nhân viên), mỗi ngày một ô,
     * dòng tổng theo ngày, và danh sách ca chấm vào/ra gốc để đối chiếu.
     *
     * @return array{
     *     days: list<Carbon>,
     *     rows: list<array{driver: User, cells: array<string, ShiftType>, short: array<string, true>, mismatch: array<string, true>, total: float}>,
     *     totals: array<string, array{full: int, morning_half: int, night_half: int, day: int, night: int}>,
     *     logs: list<array{driver: User, date: string, picked: ?ShiftType, start: Carbon, end: ?Carbon, day_hours: float, night_hours: float, type: ?ShiftType, mismatch: bool, plate: ?string}>
     * }
     */
    public static function forMonth(CarbonInterface $month, ?string $station = null): array
    {
        $firstDay = Carbon::parse($month)->startOfMonth();
        $days = collect(range(0, $firstDay->daysInMonth - 1))->map(fn (int $i) => $firstDay->copy()->addDays($i));
        $dayKeys = array_flip($days->map->toDateString()->all());

        $shifts = DriverShift::query()
            ->with('vehicle:id,plate_number')
            ->whereBetween('start_time', [$firstDay->copy()->subDay(), $firstDay->copy()->addMonthNoOverflow()->addDay()])
            ->orderBy('start_time')
            ->get(['id', 'driver_id', 'vehicle_id', 'shift_type', 'start_time', 'end_time']);

        /** @var array<int, list<array{shift: DriverShift, result: array{date: string, day: bool, night: bool, type: ShiftType, day_hours: float, night_hours: float}}>> $byDriver */
        $byDriver = [];
        foreach ($shifts as $shift) {
            $result = self::classify($shift->start_time, self::effectiveEnd($shift), $shift->end_time === null);
            if (isset($dayKeys[$result['date']])) {
                $byDriver[$shift->driver_id][] = ['shift' => $shift, 'result' => $result];
            }
        }

        $drivers = User::query()
            ->role('driver')
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', array_keys($byDriver)))
            ->when($station, fn ($q) => $q->where('station', $station))
            ->get()
            ->sortBy(fn (User $driver) => self::employeeSortKey($driver->employee_code))
            ->values();

        $totals = array_fill_keys(array_keys($dayKeys), ['full' => 0, 'morning_half' => 0, 'night_half' => 0, 'day' => 0, 'night' => 0]);
        $rows = [];
        $logs = [];

        foreach ($drivers as $driver) {
            $halves = [];
            $mismatch = [];
            foreach ($byDriver[$driver->id] ?? [] as ['shift' => $shift, 'result' => $result]) {
                $current = $halves[$result['date']] ?? ['day' => false, 'night' => false];
                $halves[$result['date']] = [
                    'day' => $current['day'] || $result['day'],
                    'night' => $current['night'] || $result['night'],
                ];

                $logs[] = [
                    'driver' => $driver,
                    'date' => $result['date'],
                    'picked' => $shift->shift_type,
                    'start' => $shift->start_time,
                    'end' => $shift->end_time,
                    'day_hours' => $result['day_hours'],
                    'night_hours' => $result['night_hours'],
                    'type' => $result['type'],
                    'mismatch' => $shift->shift_type !== $result['type'],
                    'plate' => $shift->vehicle?->plate_number,
                ];

                if ($shift->shift_type !== $result['type']) {
                    $mismatch[$result['date']] = true;
                }
            }

            $cells = [];
            $short = [];
            foreach ($halves as $date => $half) {
                $type = self::typeFor($half['day'], $half['night']);
                if ($type === null) {
                    $short[$date] = true;

                    continue;
                }

                $cells[$date] = $type;
                $totals[$date][self::totalKey($type)]++;
                $totals[$date]['day'] += $half['day'] ? 1 : 0;
                $totals[$date]['night'] += $half['night'] ? 1 : 0;
            }

            $rows[] = [
                'driver' => $driver,
                'cells' => $cells,
                'short' => $short,
                'mismatch' => array_diff_key($mismatch, $short),
                'total' => (float) array_sum(array_map(fn (ShiftType $type) => $type === ShiftType::Full ? 1.0 : 0.5, $cells)),
            ];
        }

        return ['days' => $days->all(), 'rows' => $rows, 'totals' => $totals, 'logs' => $logs];
    }

    /**
     * Khoá sắp xếp theo phần số trong mã nhân viên (mã nhập lẫn kiểu "ASGT-60006", "ASGT 00916", "asgt0025");
     * lái xe chưa có mã xếp cuối.
     */
    public static function employeeSortKey(?string $code): string
    {
        $digits = preg_replace('/\D/', '', (string) $code);

        return $digits === ''
            ? '1|'.mb_strtolower((string) $code)
            : '0|'.str_pad(ltrim($digits, '0'), 20, '0', STR_PAD_LEFT).'|'.mb_strtolower((string) $code);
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

    private static function typeFor(bool $day, bool $night): ?ShiftType
    {
        return match (true) {
            $day && $night => ShiftType::Full,
            $night => ShiftType::NightHalf,
            $day => ShiftType::MorningHalf,
            default => null,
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
