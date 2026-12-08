<?php

namespace App\Services\Billing;

use App\Models\RouteTravelTime;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * NƠI DUY NHẤT chứa công thức "thời gian di chuyển trung bình (định mức)" theo yêu cầu điều vận (chị Tốt, 12/2026).
 *
 * Định mức lấy từ bảng `route_travel_times` (menu Định mức tuyến), khoá theo cặp địa điểm "đi:đến".
 *
 * Công thức gốc (cột L, M, H trong file "MẪU BẢNG KÊ"):
 *   TG di chuyển thực tế = Đến nơi thực tế − Xe chạy (hoặc mốc rời điểm trước với đơn nhiều điểm).
 *   Có định mức:   TG di chuyển = min(định mức, thực tế).
 *   Chưa có:       TG di chuyển = thực tế.
 *   TG vào kho     = thực tế − TG di chuyển   (xe đã tới nhưng xếp hàng chờ vào kho).
 *   Mốc đến TB     = mốc xuất phát + TG di chuyển  (= min(xuất phát + định mức, đến thực tế)).
 *
 * Phí giờ chờ tính khách: TG vào kho được cộng vào thời gian hạ hàng của điểm đó
 * (tức là hạ hàng tính từ "Mốc đến TB" thay vì "Đến nơi thực tế").
 *
 * Nơi dùng: TripExcelExportService (cột H, L, M bảng tổng hợp), OrderChargeCalculator (phí giờ chờ),
 * BillingStatementExporter (bảng kê theo khách), TripStatisticsReport (modal sửa thời gian đơn).
 */
class TravelTimeFormula
{
    /**
     * Tách TG di chuyển thực tế thành [TG di chuyển tính theo định mức, TG vào kho].
     *
     * Ví dụ: thực tế 86', định mức 60' → [60, 26]. Thực tế 40', định mức 60' → [40, 0]. Chưa có định mức → [thực tế, 0].
     *
     * @return array{moving: int, warehouse_entry: int}
     */
    public static function splitTravel(int $actualTravelMinutes, ?int $standardMinutes): array
    {
        $moving = $standardMinutes !== null ? min($standardMinutes, $actualTravelMinutes) : $actualTravelMinutes;

        return [
            'moving' => $moving,
            'warehouse_entry' => max(0, $actualTravelMinutes - $moving),
        ];
    }

    /**
     * Mốc "đến theo định mức" = xuất phát + TG di chuyển, không bao giờ muộn hơn mốc đến thực tế.
     * Thiếu mốc xuất phát hoặc TG di chuyển thì trả về mốc đến thực tế.
     */
    public static function standardArrival(?CarbonInterface $departedAt, ?int $movingMinutes, ?CarbonInterface $arrivedAt): ?Carbon
    {
        $arrived = $arrivedAt ? Carbon::parse($arrivedAt) : null;

        if ($departedAt === null || $movingMinutes === null) {
            return $arrived;
        }

        $standard = Carbon::parse($departedAt)->addMinutes($movingMinutes);

        return ($arrived && $standard->gt($arrived)) ? $arrived : $standard;
    }

    /**
     * Định mức (phút) của tuyến đi → đến, null nếu chưa khai báo.
     *
     * @param  array<string, int>  $benchmarks  Bản đồ từ RouteTravelTime::activeBenchmarkMap()
     */
    public static function standardMinutes(array $benchmarks, ?int $fromLocationId, ?int $toLocationId): ?int
    {
        if ($fromLocationId === null || $toLocationId === null) {
            return null;
        }

        return $benchmarks["{$fromLocationId}:{$toLocationId}"] ?? null;
    }

    /**
     * Tính lần lượt từng điểm trả (dùng cho phí giờ chờ, modal, bảng kê theo khách).
     *
     * Mỗi chặng đi từ mốc "con trỏ" (xe chạy, sau đó là mốc muộn nhất của điểm trước) tới "Đến nơi" của điểm,
     * định mức tra theo cặp (điểm trước → điểm này). Kết quả mỗi điểm:
     *   - moving:              phút di chuyển tính theo định mức (null nếu thiếu mốc)
     *   - standard_arrived_at: mốc đến theo định mức
     *   - warehouse_entry:     phút chờ vào kho (đến thực tế − mốc đến theo định mức)
     *   - unloading:           phút hạ hàng thực tế (Hạ hàng − Đến nơi thực tế)
     *   - billable_unloading:  phút hạ hàng dùng để tính phí chờ = warehouse_entry + unloading
     *
     * @param  list<array{location_id: ?int, arrived_at: ?CarbonInterface, delivered_at: ?CarbonInterface}>  $points
     * @param  array<string, int>|null  $benchmarks  Null thì tự đọc định mức đang bật
     * @return list<array{moving: ?int, standard_arrived_at: ?Carbon, warehouse_entry: int, unloading: int, billable_unloading: int}>
     */
    public static function deliveryLegs(?int $fromLocationId, ?CarbonInterface $departedAt, array $points, ?array $benchmarks = null): array
    {
        $benchmarks ??= RouteTravelTime::activeBenchmarkMap();
        $minute = fn (?CarbonInterface $time): ?Carbon => $time ? Carbon::parse($time)->second(0) : null;

        $cursor = $minute($departedAt);
        $previousLocationId = $fromLocationId;
        $legs = [];

        foreach ($points as $point) {
            $arrived = $minute($point['arrived_at']);
            $delivered = $minute($point['delivered_at']);

            $actualTravel = ($cursor && $arrived)
                ? ($arrived->gt($cursor) ? (int) $cursor->diffInMinutes($arrived) : 0)
                : null;
            $split = $actualTravel === null
                ? null
                : self::splitTravel($actualTravel, self::standardMinutes($benchmarks, $previousLocationId, $point['location_id']));
            $warehouseEntry = $split['warehouse_entry'] ?? 0;
            $unloading = ($arrived && $delivered) ? (int) abs($delivered->diffInMinutes($arrived)) : 0;

            $legs[] = [
                'moving' => $split['moving'] ?? null,
                'standard_arrived_at' => $arrived?->copy()->subMinutes($warehouseEntry),
                'warehouse_entry' => $warehouseEntry,
                'unloading' => $unloading,
                'billable_unloading' => $warehouseEntry + $unloading,
            ];

            foreach ([$arrived, $delivered] as $time) {
                if ($time && ($cursor === null || $time->gt($cursor))) {
                    $cursor = $time;
                }
            }

            if ($point['location_id'] !== null) {
                $previousLocationId = $point['location_id'];
            }
        }

        return $legs;
    }
}
