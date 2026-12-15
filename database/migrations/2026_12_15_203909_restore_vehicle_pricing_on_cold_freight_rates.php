<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Giá 7T của báo giá VFC Lạnh (sheet "3.2 Đơn giá VFC Lạnh") bị bỏ sót khi import, theo khu vực đến (đi từ KCN Quế Võ 1).
     *
     * @var array<string, int>
     */
    private const COLD_7T_PRICES = [
        'KCN-HOANG-MAI-I' => 9_419_190,
        'KCN-THANG-LONG-II' => 2_750_920,
        'HONG-BANG' => 4_246_660,
        'THANH-DONG' => 4_246_660,
        'CUM-CN-CAO-THANG' => 2_966_260,
    ];

    /**
     * Bảng giá "Hàng lạnh" bị chuyển nhầm sang tính theo khoảng trọng tải hàng (map 2.5→Dưới 2T… chỉ đúng cho VFC Thường),
     * khiến mỗi khoảng lấy giá của bậc xe kế tiếp (5T ra giá 8T). Báo giá lạnh tính theo tải xe: đưa về by_vehicle.
     */
    public function up(): void
    {
        DB::table('freight_rates')
            ->join('billing_zones as origin', 'origin.id', '=', 'freight_rates.origin_zone_id')
            ->join('billing_zones as destination', 'destination.id', '=', 'freight_rates.destination_zone_id')
            ->where('freight_rates.rate_type', 'Hàng lạnh')
            ->where('freight_rates.pricing_method', 'by_weight_range')
            ->get(['freight_rates.id', 'freight_rates.prices', 'origin.code as origin_code', 'destination.code as destination_code'])
            ->each(function (object $rate): void {
                $prices = json_decode($rate->prices ?? '{}', true) ?: [];
                $missing7t = $rate->origin_code === 'KCN-QUE-VO-1' ? (self::COLD_7T_PRICES[$rate->destination_code] ?? null) : null;

                if ($missing7t !== null && ! isset($prices['7'])) {
                    $prices['7'] = $missing7t;
                    uksort($prices, fn (string $a, string $b): int => (float) $a <=> (float) $b);
                }

                DB::table('freight_rates')->where('id', $rate->id)->update([
                    'pricing_method' => 'by_vehicle',
                    'range_prices' => null,
                    'prices' => json_encode($prices, JSON_FORCE_OBJECT),
                    'updated_at' => now(),
                ]);
            });
    }

    /**
     * Không khôi phục: khoảng trọng tải cũ là dữ liệu sai cho bảng giá lạnh.
     */
    public function down(): void {}
};
