<?php

namespace Database\Seeders;

use App\Models\Location;
use App\Models\RouteTravelTime;
use Illuminate\Database\Seeder;

class RouteTravelTimeSeeder extends Seeder
{
    /**
     * Danh sách định mức thời gian di chuyển trung bình theo tuyến (đơn vị: phút).
     *
     * @var list<array{0: string, 1: string, 2: int}>
     */
    public const DEFAULT_ROUTES = [
        ['NCTS', 'ALSB', 35],
        ['ALSC', 'ALSB', 35],
        ['ACSV', 'ALSB', 35],
        ['ALSB', 'ACSV', 30],
        ['ALSB', 'NCTS', 30],
        ['ALSB', 'ALSC', 30],
        ['ALSB', 'NBA', 30],
        ['ALSB', 'ASG', 30],
        ['ALSB', 'DHL KCN QUANG MINH', 35],
        ['ALSC', 'ASGL', 60],
        ['NCTS', 'ASGL', 60],
        ['ACSV', 'ASGL', 60],
        ['ASG', 'ASGL', 60],
        ['DHL TRẠI CÁ', 'ASGL', 60],
        ['ASGL', 'NBA', 60],
        ['ASGL', 'ACSV', 60],
        ['ASGL', 'ALSC', 60],
        ['ASGL', 'NCTS', 60],
        ['ASGL', 'ASG', 60],
        ['ASGL', 'DHL KCN QUANG MINH', 60],
        ['ASGL', 'CN2', 60],
        ['ASG', 'ALSC', 5],
        ['ASG', 'ACSV', 5],
        ['ASG', 'NCTS', 5],
        ['ASG', 'ASG', 5],
        ['SDV', 'SEVT 1-2', 50],
        ['SEV', 'SEVT 1-2', 50],
        ['SEV', 'SEVT 3-4', 50],
        ['ALSB', 'SEVT 1-2', 50],
        ['ALSB', 'SEVT 3-4', 50],
        ['SDV', 'SEVT 3-4', 50],
        ['CLC', 'SEVT 3-4', 50],
        ['SEVT 3-4', 'SEV', 50],
        ['SEVT 3-4', 'SDV', 50],
        ['SEVT 1-2', 'SEV', 50],
        ['SEVT 1-2', 'SDV', 50],
        ['ALSC', 'SDV', 35],
        ['NCTS', 'SDV', 35],
        ['NCTS', 'CLC', 35],
        ['ACSV', 'CLC', 35],
        ['ALSC', 'CLC', 35],
        ['ALSC', 'SEV', 35],
        ['ACSV', 'SDV', 35],
        ['NCTS', 'SEV', 35],
        ['CLC', 'SEV', 35],
        ['CLC', 'SDV', 35],
        ['SEMV', 'ALSC', 60],
        ['NCTS', 'SEMV', 60],
        ['SEMV', 'ALSW', 60],
        ['ALSC', 'SEMV', 60],
        ['SEMV', 'NCTS', 60],
        ['SEMV', 'NBA', 60],
        ['NCTS', 'HEV', 60],
        ['SEMV', 'ASG', 60],
        ['ACSV', 'SEMV', 60],
        ['NCTS', 'SEVT 3-4', 60],
        ['ALSC', 'HADANBI', 60],
        ['ALSC', 'SR TECH', 60],
        ['ALSC', 'SEVT 3-4', 60],
        ['ALSC', 'VDS', 60],
        ['NCTS', 'SEVT 1-2', 60],
        ['ALSC', 'SEVT 1-2', 60],
        ['ASGL', 'SEV', 50],
        ['SEV', 'ASGL', 50],
        ['ASGS', 'SDV', 5],
        ['ALSC', 'ASG', 5],
        ['ACSV', 'ASG', 5],
        ['SEVT 3-4', 'ASGL', 5],
        ['SEVT 1-2', 'ASGL', 5],
        ['ASGL', 'SEMV', 5],
        ['HEV', 'ASGL', 5],
        ['ASGL', 'SEVT 1-2', 5],
        ['ASGL', 'SEVT 3-4', 5],
        ['ASGL', 'ASGL3', 5],
        ['ASGL', 'KCN YÊN BÌNH', 5],
        ['ASGL', 'ASGL', 5],
        ['SEMV', 'ASGL', 5],
        ['ASGL', 'HEV', 5],
        ['ASGL', 'JUKWANG', 10],
        ['ASGL', 'SHINSUNG', 10],
        ['ASGL', 'UTI VINA', 10],
    ];

    public function run(): void
    {
        $locationIdsByCode = Location::query()
            ->get(['id', 'code'])
            ->mapWithKeys(fn (Location $location): array => [mb_strtoupper(trim((string) $location->code)) => $location->id])
            ->all();

        foreach (self::DEFAULT_ROUTES as [$fromCode, $toCode, $standardMinutes]) {
            $fromId = $locationIdsByCode[mb_strtoupper(trim($fromCode))] ?? null;
            $toId = $locationIdsByCode[mb_strtoupper(trim($toCode))] ?? null;

            if ($fromId === null || $toId === null) {
                continue;
            }

            RouteTravelTime::query()->updateOrCreate(
                [
                    'from_location_id' => $fromId,
                    'to_location_id' => $toId,
                ],
                [
                    'standard_minutes' => $standardMinutes,
                    'is_active' => true,
                ],
            );
        }
    }
}
