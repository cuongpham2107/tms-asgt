<?php

namespace App\Services\Import;

use App\Models\Location;
use App\Models\RouteTravelTime;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Import định mức thời gian di chuyển trung bình theo tuyến.
 *
 * Mỗi dòng cần một ô hành trình dạng "ĐIỂM ĐI -> ĐIỂM ĐẾN" và ô số phút ngay bên phải
 * (khớp file "Thời gian di chuyển TB" của điều vận: cột C hành trình, cột D số phút).
 * Mã điểm so khớp với `locations.code` (không phân biệt hoa thường). Mã trùng ở nhiều khu vực
 * thì tạo định mức cho mọi địa điểm cùng mã. Tuyến đã có thì cập nhật số phút và bật lại.
 */
class RouteTravelTimeImporter
{
    public const SHEET_NAME = 'Thời gian di chuyển TB';

    /**
     * @return array{created: int, updated: int, errors: list<string>}
     */
    public function import(string $path): array
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $workbook = $reader->load($path);
        $sheet = $workbook->getSheetByName(self::SHEET_NAME) ?? $workbook->getSheet(0);

        /** @var array<string, list<int>> $locationIdsByCode */
        $locationIdsByCode = Location::query()
            ->get(['id', 'code'])
            ->groupBy(fn (Location $location): string => self::normalizeCode((string) $location->code))
            ->map(fn ($locations): array => $locations->pluck('id')->all())
            ->all();

        $created = 0;
        $updated = 0;
        $errors = [];

        DB::transaction(function () use ($sheet, $locationIdsByCode, &$created, &$updated, &$errors): void {
            foreach ($sheet->toArray(null, true, false, false) as $offset => $row) {
                $rowNumber = $offset + 1;
                $parsed = $this->parseRow($row);

                if ($parsed === null) {
                    continue;
                }

                if (is_string($parsed)) {
                    $errors[] = "Dòng {$rowNumber}: {$parsed}";

                    continue;
                }

                [$fromCode, $toCode, $minutes] = $parsed;
                $missing = array_values(array_filter(
                    [$fromCode, $toCode],
                    fn (string $code): bool => ! isset($locationIdsByCode[$code]),
                ));

                if ($missing !== []) {
                    $errors[] = "Dòng {$rowNumber}: chưa có địa điểm mã ".implode(', ', array_unique($missing)).'.';

                    continue;
                }

                foreach ($locationIdsByCode[$fromCode] as $fromId) {
                    foreach ($locationIdsByCode[$toCode] as $toId) {
                        $record = RouteTravelTime::query()->updateOrCreate(
                            ['from_location_id' => $fromId, 'to_location_id' => $toId],
                            ['standard_minutes' => $minutes, 'is_active' => true],
                        );

                        $record->wasRecentlyCreated ? $created++ : $updated++;
                    }
                }
            }
        });

        return ['created' => $created, 'updated' => $updated, 'errors' => $errors];
    }

    /**
     * Trả về [mã đi, mã đến, số phút], chuỗi lỗi, hoặc null khi dòng không chứa hành trình (tiêu đề, dòng trống).
     *
     * @param  array<int, mixed>  $row
     * @return array{0: string, 1: string, 2: int}|string|null
     */
    private function parseRow(array $row): array|string|null
    {
        $values = array_values($row);

        foreach ($values as $index => $value) {
            if (! is_string($value) || ! str_contains($value, '->')) {
                continue;
            }

            [$from, $to] = array_map(self::normalizeCode(...), explode('->', $value, 2));
            $minutes = $values[$index + 1] ?? null;

            if ($from === '' || $to === '') {
                return "hành trình \"{$value}\" thiếu điểm đi hoặc điểm đến.";
            }

            if (! is_numeric($minutes) || (int) $minutes <= 0 || (int) $minutes > 32767) {
                return "số phút của \"{$value}\" không hợp lệ.";
            }

            return [$from, $to, (int) round((float) $minutes)];
        }

        return null;
    }

    private static function normalizeCode(string $code): string
    {
        return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $code) ?? $code));
    }
}
