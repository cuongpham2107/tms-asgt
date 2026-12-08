<?php

namespace Database\Seeders;

use App\Enums\LocationType;
use App\Models\Area;
use App\Models\Location;
use Illuminate\Database\Seeder;

class BdscLocationSeeder extends Seeder
{
    /** @var list<array{code: string, name: string}> */
    public const BDSC_DESTINATIONS = [
        ['code' => 'BDSC-DONGYEN', 'name' => 'Xưởng gầm cầy Đông Yên'],
        ['code' => 'BDSC-ASGL', 'name' => 'Xưởng ASGL'],
        ['code' => 'BDSC-VIETANH', 'name' => 'Xưởng Việt Anh'],
        ['code' => 'BDSC-HINOVIETDANG', 'name' => 'Xưởng HINO Việt Đăng'],
        ['code' => 'BDSC-TAMHOP', 'name' => 'Xưởng Tâm Hợp'],
        ['code' => 'BDSC-TAMBAO', 'name' => 'Xưởng Tam Bảo'],
        ['code' => 'BDSC-BACHUONGYEN', 'name' => 'Xưởng Bắc Hương Yên'],
        ['code' => 'BDSC-ISUZUNAMHONG', 'name' => 'Xưởng ISUZU Nam Hồng'],
        ['code' => 'DK-MAIDINH', 'name' => 'Đăng kiểm Mai Đình'],
        ['code' => 'DK-SONGCONG', 'name' => 'Đăng kiểm Sông Công'],
        ['code' => 'DK-BACNINH', 'name' => 'Đăng kiểm Bắc Ninh'],
        ['code' => 'DK-BACGIANG', 'name' => 'Đăng kiểm Bắc Giang'],
    ];

    /** @var array<string, string> */
    public const START_LOCATIONS = [
        'NBA' => 'Nội Bài (NBA)',
        'BN' => 'Bắc Ninh (BN)',
        'TN' => 'Thái Nguyên (TN)',
    ];

    public function run(): void
    {
        foreach (self::START_LOCATIONS as $code => $name) {
            if (! Location::query()->where('code', $code)->exists()) {
                $areaId = Area::query()->where('code', $code)->value('id');

                Location::query()->create([
                    'code' => $code,
                    'name' => $name,
                    'loc_type' => LocationType::Warehouse->value,
                    'area_id' => $areaId,
                    'is_active' => true,
                ]);
            }
        }

        foreach (self::BDSC_DESTINATIONS as $item) {
            Location::query()->updateOrCreate(
                ['code' => $item['code']],
                [
                    'name' => $item['name'],
                    'loc_type' => LocationType::Bdsc->value,
                    'is_active' => true,
                ],
            );
        }
    }
}
