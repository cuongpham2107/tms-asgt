<?php

namespace App\Services\Km;

use App\Filament\Widgets\VehicleKmOverChartWidget;
use App\Models\Vehicle;
use App\Models\VehicleKmCycle;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Ghi km của một xe trong một kỳ KM over (12:00 ngày 23 → 12:00 ngày 23 tháng sau) vào vehicle_km_cycles.
 * Mỗi xe một dòng cho mỗi kỳ: ghi lại cùng kỳ thì cập nhật dòng cũ (bản lưu tạm được job chốt ngày 23 thay bằng số cuối).
 */
class VehicleKmCycleRecorder
{
    public const CYCLE_DAY = 23;

    public const CYCLE_HOUR = 12;

    /**
     * Đầu kỳ KM over chứa thời điểm cho trước: 12:00 ngày 23 gần nhất không sau thời điểm đó.
     */
    public static function cycleStartFor(CarbonInterface $at): Carbon
    {
        $start = Carbon::instance($at)->setDay(self::CYCLE_DAY)->setTime(self::CYCLE_HOUR, 0);

        return $at->lt($start) ? $start->subMonthNoOverflow() : $start;
    }

    /**
     * Tên tháng của kỳ là tháng của mốc 12:00 ngày 23 kết thúc kỳ (kỳ 23/10 → 23/11 là 11/2026).
     */
    public static function monthOf(CarbonInterface $cycleStart, string $format = 'm/Y'): string
    {
        return $cycleStart->copy()->addMonthNoOverflow()->format($format);
    }

    /**
     * Ghi kỳ từ km đầu kỳ hiện có của xe (monthly_start_km) đến km cuối kỳ cho trước.
     * Bỏ qua xe chưa có km đầu kỳ, hoặc kỳ đã chốt xong (bản lưu đã tới mốc 12:00 ngày 23 cuối kỳ).
     * Không so km cuối với km đầu kỳ của xe: xe chưa chạy km nào lúc lưu tạm cũng bằng nhau, sẽ kẹt ở 0 km đến hết kỳ.
     */
    public function record(Vehicle $vehicle, float $endKm, Carbon $cycleStart, Carbon $cycleEnd): bool
    {
        if ($vehicle->monthly_start_km === null) {
            return false;
        }

        $existing = VehicleKmCycle::query()
            ->where('vehicle_id', $vehicle->id)
            ->where('cycle_start', $cycleStart)
            ->first();

        if ($existing !== null && $existing->cycle_end->gte($cycleStart->copy()->addMonthNoOverflow())) {
            return false;
        }

        ($existing ?? new VehicleKmCycle(['vehicle_id' => $vehicle->id]))->fill([
            'cycle_start' => $cycleStart,
            'cycle_end' => $cycleEnd,
            'tracks_km_over' => $vehicle->tracksKmOver(),
            'km_limit' => $vehicle->km_limit,
            'over_fee_per_km' => VehicleKmOverChartWidget::OVER_FEE_PER_KM,
            'vehicle_owner' => $vehicle->owner,
        ])->applyKm((float) $vehicle->monthly_start_km, $endKm)->save();

        return true;
    }
}
