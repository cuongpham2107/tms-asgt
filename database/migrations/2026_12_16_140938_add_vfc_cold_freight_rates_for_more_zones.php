<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const NOTE = 'Báo giá VFC Lạnh (sheet 3.2) ghép khu vực 16/12/2026';

    /**
     * Đơn giá theo tải xe của sheet "3.2 Đơn giá VFC Lạnh": dòng Excel => [CODE tìm giá, [tải => giá]].
     *
     * @var array<int, array{0: string, 1: array<string, float|int>}>
     */
    private const QUOTE_ROWS = [
        2 => ['Đông Anh', ['1.25' => 727500, '2.5' => 1006860, '3.5' => 1229960, '5' => 1789650]],
        3 => ['Vĩnh Yên', ['1.25' => 1118410, '2.5' => 1565580, '3.5' => 1789650, '5' => 2796510]],
        4 => ['Bình Xuyên', ['1.25' => 1006860, '2.5' => 1342480, '3.5' => 1565580, '5' => 2460890]],
        5 => ['Phúc Yên', ['1.25' => 894340, '2.5' => 1342480, '3.5' => 1565580, '5' => 2460890]],
        7 => ['Hoàng Mai', ['1.25' => 1118410, '2.5' => 1565580, '3.5' => 1789650, '5' => 2796510]],
        8 => ['Sóc Sơn', ['1.25' => 727500, '2.5' => 1006860, '3.5' => 1229960, '5' => 1789650]],
        10 => ['TP Hải Dương', ['1.25' => 1342480, '2.5' => 1789650, '3.5' => 2125270, '5' => 3132130]],
        11 => ['Hoài Đức', ['1.25' => 1342480, '2.5' => 1789650, '3.5' => 2125270, '5' => 3132130]],
        14 => ['Vân trung', ['1.25' => 791520, '2.5' => 1338600, '3.5' => 1606320, '5' => 1927390, '10' => 2677200]],
        15 => ['Hà Nam', ['1.25' => 2002080, '2.5' => 2723760, '3.5' => 3305760, '5' => 3841200, '7' => 4268000, '8' => 4462000]],
        16 => ['Chương Mỹ', ['1.25' => 1096100, '2.5' => 1707200, '3.5' => 2007900, '5' => 2565650]],
        18 => ['Ninh Bình', ['1.25' => 2565650, '2.5' => 3486180, '3.5' => 4219500, '5' => 4947000]],
        19 => ['Hưng Yên', ['1.25' => 970000, '2.5' => 1634450, '3.5' => 1843000, '5' => 2386200, '7' => 2750920, '8' => 2871200, '10' => 3113700, '15' => 3249500]],
        20 => ['thanh trì', ['1.25' => 1026260, '2.5' => 1594680, '3.5' => 1884710, '5' => 2397840]],
        21 => ['thường tín', ['1.25' => 1152360, '2.5' => 1841060, '3.5' => 2131866, '5' => 2624820]],
        22 => ['Hải Phòng', ['1.25' => 1940000, '2.5' => 2603480, '3.5' => 3147650, '5' => 3365900, '7' => 4246660, '8' => 4671326, '10' => 5138458.6, '15' => 5206960]],
        23 => ['Hải dương', ['1.25' => 1152360, '2.5' => 1841060, '3.5' => 2131866, '5' => 2624820, '7' => 2966260, '8' => 3083630, '10' => 3307700, '15' => 3542440]],
        24 => ['Hòa Phú', ['1.25' => 785700, '2.5' => 1324050, '3.5' => 1550060, '5' => 1995290, '7' => 2400750, '8' => 2640340, '10' => 2904180, '15' => 2859560]],
        28 => ['KCN Yên Phong', ['1.25' => 791520, '2.5' => 1338600, '3.5' => 1606320, '5' => 1959400]],
        29 => ['KCN Tiên Sơn', ['1.25' => 791520, '2.5' => 1338600, '3.5' => 1606320, '5' => 1959400]],
    ];

    /**
     * Khu vực đến (đi từ KCN Quế Võ 1) => dòng báo giá: chỉ các cặp "Đề xuất" trong bảng ghép đã gửi kế toán.
     *
     * @var array<string, int>
     */
    private const DESTINATIONS = [
        'THIEN-LOC' => 2,
        'NGUYEN-KHE' => 2,
        'CUM-CN-NGUYEN-KHE-2' => 2,
        'PHUC-THINH' => 2,
        'KCN-KHAI-QUANG' => 3,
        'KHAI-QUANG' => 3,
        'KCN-BINH-XUYEN' => 4,
        'PHUC-YEN' => 5,
        'HOANG-MAI' => 7,
        'SOC-SON' => 8,
        'KCN-NOI-BAI' => 8,
        'NOI-BAI' => 8,
        'KIM-ANH' => 8,
        'KHU-TAN-LAP' => 10,
        'HOAI-DUC' => 11,
        'KCN-LAI-XA' => 11,
        'AN-KHANH' => 11,
        'KCN-VAN-TRUNG' => 14,
        'KCN-DONG-VAN-4' => 15,
        'KCN-DONGVAN' => 15,
        'KCN-CHUONG-MY' => 16,
        'KCN-PHU-NGHIA' => 16,
        'QUANG-BI' => 16,
        'KCN-KHANH-PHU' => 18,
        'KCN-TAN-QUANG' => 19,
        'KCN-HUNG-YEN' => 19,
        'CUM-CN-NGOC-HOI' => 20,
        'THUONG-TIN' => 21,
        'THON-VAN-GIAP' => 21,
        'CUM-CN-HA-BINH-PHUONG' => 21,
        'CUM-CN-LIEN-PHUONG' => 21,
        'CUM-CN-NINH-SO' => 21,
        'KCN-QUAT-DONG' => 21,
        'THUONG-PHUC' => 21,
        'KCN-NAM-DINH-VU' => 22,
        'HAI-PHONG' => 22,
        'KCN-HAI-PHONG' => 22,
        'KCN-TRANG-DUE' => 22,
        'DONG-HAI' => 22,
        'CUM-CN-HAI-PHONG' => 23,
        'CHI-LINH' => 23,
        'KCN-HOA-PHU' => 24,
        'KCN-YEN-PHONG' => 28,
        'KCN-YEN-PHONG-II-C' => 28,
        'KCN-YEN-PHONG-MO-RONG' => 28,
        'KCN-TIEN-SON' => 29,
    ];

    /**
     * Bộ import chỉ tạo giá Lạnh cho tuyến có trong sheet 6.2 (9 tuyến); bổ sung các khu vực còn lại.
     * Bỏ qua khu vực chưa có hoặc đã có giá Lạnh, nên chạy lại không trùng.
     */
    public function up(): void
    {
        $customerId = DB::table('customers')->where('code', 'ASGS (VFC)')->value('id');
        $originId = DB::table('billing_zones')->where('code', 'KCN-QUE-VO-1')->value('id');
        if ($customerId === null || $originId === null) {
            return;
        }

        $zoneIds = DB::table('billing_zones')->whereIn('code', array_keys(self::DESTINATIONS))->pluck('id', 'code');
        $existing = DB::table('freight_rates')
            ->where('customer_id', $customerId)
            ->where('origin_zone_id', $originId)
            ->where('cargo_type', 'GCR')
            ->where('rate_type', 'Hàng lạnh')
            ->whereNull('vehicle_type')
            ->pluck('destination_zone_id')
            ->all();

        $now = now();
        $rows = [];
        foreach (self::DESTINATIONS as $zoneCode => $quoteRow) {
            $zoneId = $zoneIds[$zoneCode] ?? null;
            if ($zoneId === null || in_array($zoneId, $existing, true)) {
                continue;
            }

            [$code, $prices] = self::QUOTE_ROWS[$quoteRow];
            $rows[] = [
                'customer_id' => $customerId,
                'origin_zone_id' => $originId,
                'destination_zone_id' => $zoneId,
                'cargo_type' => 'GCR',
                'rate_type' => 'Hàng lạnh',
                'vehicle_type' => null,
                'pricing_method' => 'by_vehicle',
                'prices' => json_encode($prices, JSON_FORCE_OBJECT),
                'range_prices' => null,
                'notes' => self::NOTE." (dòng {$quoteRow}: {$code})",
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('freight_rates')->insert($rows);
    }

    public function down(): void
    {
        DB::table('freight_rates')->where('notes', 'like', self::NOTE.'%')->delete();
    }
};
