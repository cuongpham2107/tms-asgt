<?php

namespace App\Services\Import;

use App\Models\Vehicle;
use App\Models\VehicleKmCycle;
use App\Services\Km\VehicleKmCycleRecorder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Cập nhật km đầu kỳ KM over đang chạy theo số đã chốt với kế toán (Excel: Biển số xe + Km đầu kỳ).
 *
 * Km đầu kỳ này và km cuối kỳ trước là cùng một mốc 12:00 ngày 23, nên kỳ trước cũng được tính lại km vượt, tiền vượt.
 * Có dòng lỗi thì không ghi gì; dòng để trống km thì bỏ qua. Dòng có km, kể cả bằng số cũ, là số đã chốt nên không bị tự hạ nữa.
 */
class CycleStartKmImporter
{
    public const string PERMISSION = 'Update:VehicleKmCycle';

    public const int MAX_ROWS = 2000;

    /** Kế toán thường chỉ chỉnh ít km: lệch nhiều hơn mức này thì nhắc kiểm tra lại. */
    private const int LARGE_CHANGE_KM = 500;

    /** Tiêu đề phải nằm trong các dòng đầu (file "Xuất Excel" của trang có tiêu đề ở dòng 2). */
    private const int HEADER_SEARCH_ROWS = 10;

    private const array PLATE_HEADERS = ['biển số xe', 'biển số', 'bsx'];

    private const array KM_HEADERS = ['km đầu kỳ', 'số km đầu kỳ'];

    public function __construct(private readonly VehicleKmCycleRecorder $recorder) {}

    /**
     * Đọc và kiểm tra file mà không ghi gì; import() cũng chạy qua đây nên hai bên luôn khớp nhau.
     *
     * @return array{
     *     error: ?string,
     *     rows: list<array{line: int, status: 'new'|'skipped'|'error', messages: list<string>, cells: array<string, string>, vehicle_id: ?int, km: ?float}>
     * }
     */
    public function preview(string $path): array
    {
        $rows = $this->readRows($path);
        if (is_string($rows)) {
            return ['error' => $rows, 'rows' => []];
        }

        $cycleStart = VehicleKmCycleRecorder::cycleStartFor(now());
        $vehicles = Vehicle::query()->get()->keyBy(fn (Vehicle $vehicle): string => VehicleDocumentImporter::normalizePlate((string) $vehicle->plate_number));
        $previousCycles = VehicleKmCycle::query()->where('cycle_start', $cycleStart->copy()->subMonthNoOverflow())->get()->keyBy('vehicle_id');

        $result = [];
        $seen = [];
        foreach ($rows as $line => [$plate, $rawKm]) {
            $key = VehicleDocumentImporter::normalizePlate($plate);
            $vehicle = $key === '' ? null : $vehicles->get($key);
            $checked = isset($seen[$key]) && $key !== ''
                ? ['status' => 'error', 'messages' => ["trùng biển số với dòng {$seen[$key]}"], 'km' => null]
                : $this->checkRow($plate, $rawKm, $vehicle, $vehicle ? $previousCycles->get($vehicle->id) : null);
            $seen[$key] ??= $line;

            $result[] = [
                'line' => $line,
                'status' => $checked['status'],
                'messages' => $checked['messages'],
                'cells' => $this->displayCells($plate, $rawKm, $checked['km'], $vehicle, $vehicle ? $previousCycles->get($vehicle->id) : null),
                'vehicle_id' => $vehicle?->id,
                'km' => $checked['km'],
            ];
        }

        return ['error' => null, 'rows' => $result];
    }

    /**
     * @param  string  $cycleStart  đầu kỳ lúc xem lại: qua 12:00 ngày 23 giữa chừng thì không được ghi nhầm sang kỳ mới
     * @return array{updated: int, errors: list<string>}
     */
    public function import(string $path, string $cycleStart): array
    {
        if ($cycleStart !== VehicleKmCycleRecorder::cycleStartFor(now())->toDateTimeString()) {
            return ['updated' => 0, 'errors' => ['Đã sang kỳ KM over mới, hãy tải lại trang và kiểm tra lại file.']];
        }

        return DB::transaction(function () use ($path): array {
            $preview = $this->preview($path);
            $rows = collect($preview['rows']);
            $errors = $preview['error'] !== null
                ? [$preview['error']]
                : $rows->where('status', 'error')->map(fn (array $row): string => "Dòng {$row['line']}: ".implode('; ', $row['messages']).'.')->values()->all();

            if ($errors !== []) {
                return ['updated' => 0, 'errors' => $errors];
            }

            $changes = $rows->where('status', 'new');
            $cycleStart = VehicleKmCycleRecorder::cycleStartFor(now());
            $changes->each(fn (array $row) => $this->apply((int) $row['vehicle_id'], (float) $row['km'], $cycleStart));

            return ['updated' => $changes->count(), 'errors' => []];
        });
    }

    private function apply(int $vehicleId, float $km, Carbon $cycleStart): void
    {
        $vehicle = Vehicle::query()->lockForUpdate()->findOrFail($vehicleId);
        $vehicle->update(['monthly_start_km' => $km]);

        $cycleOf = fn (Carbon $start): ?VehicleKmCycle => VehicleKmCycle::query()->where('vehicle_id', $vehicleId)->where('cycle_start', $start)->first();

        $previous = $cycleOf($cycleStart->copy()->subMonthNoOverflow());
        $previous?->applyKm((float) $previous->start_km, $km)->fill(['cycle_end' => $previous->cycle_end->max($cycleStart)])->save();

        $current = $cycleOf($cycleStart);
        if ($current === null) {
            $this->recorder->record($vehicle, (float) $vehicle->current_mileage, $cycleStart, now()->startOfMinute());
            $current = $cycleOf($cycleStart);
        }
        // Giữ km cuối của bản tạm để các xe trong bảng cùng một thời điểm; lần lưu 12:10 kế tiếp sẽ cập nhật.
        $current?->applyKm($km, max($km, (float) $current->end_km))->forceFill(['start_km_confirmed_at' => now()])->save();
    }

    /**
     * @return array{status: 'new'|'skipped'|'error', messages: list<string>, km: ?float}
     */
    private function checkRow(string $plate, mixed $rawKm, ?Vehicle $vehicle, ?VehicleKmCycle $previous): array
    {
        $result = fn (string $status, string $message, ?float $km = null): array => ['status' => $status, 'messages' => $message === '' ? [] : [$message], 'km' => $km];

        if ($plate === '') {
            return $result('error', 'thiếu biển số xe');
        }
        if ($vehicle === null) {
            return $result('error', "không tìm thấy xe \"{$plate}\"");
        }
        if (self::text($rawKm) === '') {
            return $result('skipped', 'chưa điền km đầu kỳ');
        }

        $km = self::parseKm($rawKm);
        if ($km === null || $km <= 0) {
            return $result('error', 'km đầu kỳ "'.self::text($rawKm).'" không phải là số km hợp lệ');
        }
        if ($vehicle->current_mileage === null) {
            return $result('error', 'xe chưa có km hiện tại trên hệ thống');
        }
        if ($km > (float) $vehicle->current_mileage) {
            return $result('error', 'km đầu kỳ lớn hơn km hiện tại của xe ('.self::km((float) $vehicle->current_mileage).')');
        }
        if ($previous !== null && $km < (float) $previous->start_km) {
            return $result('error', 'km đầu kỳ nhỏ hơn km đầu kỳ trước ('.self::km((float) $previous->start_km).')');
        }

        if ($previous !== null && $km === (float) $previous->start_km && (float) $previous->km_run > 0) {
            return $result('error', 'trùng km đầu kỳ trước, có thể nhầm file của kỳ trước');
        }

        $oldKm = $vehicle->monthly_start_km === null ? null : (float) $vehicle->monthly_start_km;
        $previousEndDiffers = $previous !== null && (float) $previous->end_km !== $km;

        return $result('new', match (true) {
            $oldKm === $km && ! $previousEndDiffers => 'km không đổi, xác nhận giữ nguyên',
            $oldKm === $km => 'km đầu kỳ không đổi, chỉ sửa km cuối kỳ trước ('.self::km((float) $previous->end_km).')',
            $oldKm !== null && abs($km - $oldKm) > self::LARGE_CHANGE_KM => 'lệch nhiều so với số cũ, cần kiểm tra lại',
            default => '',
        }, $km);
    }

    /**
     * @return array<string, string>
     */
    private function displayCells(string $plate, mixed $rawKm, ?float $km, ?Vehicle $vehicle, ?VehicleKmCycle $previous): array
    {
        $oldKm = $vehicle?->monthly_start_km === null ? null : (float) $vehicle->monthly_start_km;
        $difference = $km !== null && $oldKm !== null ? $km - $oldKm : null;
        $previousAfter = $previous !== null && $previous->tracks_km_over && $km !== null
            ? (clone $previous)->applyKm((float) $previous->start_km, $km)
            : null;

        return [
            'plate' => $vehicle->plate_number ?? $plate,
            'owner' => (string) $vehicle?->owner,
            'old_km' => $oldKm === null ? '' : self::km($oldKm),
            'new_km' => $km === null ? self::text($rawKm) : self::km($km),
            'difference' => $difference === null ? '' : ($difference > 0 ? '+' : '').self::km($difference),
            'current_km' => $vehicle?->current_mileage === null ? '' : self::km((float) $vehicle->current_mileage),
            'previous_over' => $previousAfter === null ? '' : self::km((float) $previous->over_km).' → '.self::km((float) $previousAfter->over_km),
            'previous_fee' => $previousAfter === null ? '' : self::money($previous->over_fee).' → '.self::money($previousAfter->over_fee),
        ];
    }

    /**
     * @return array<int, array{0: string, 1: mixed}>|string số dòng Excel => [biển số, km], hoặc thông báo lỗi
     */
    private function readRows(string $path): array|string
    {
        try {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            $rows = $reader->load($path)->getSheet(0)->toArray(null, true, false, false);
        } catch (SpreadsheetException $e) {
            report($e);

            return 'Không đọc được file Excel, hãy mở file và lưu lại dạng .xlsx.';
        }

        $columns = null;
        $result = [];
        foreach ($rows as $index => $cells) {
            if ($columns === null) {
                if ($index >= self::HEADER_SEARCH_ROWS) {
                    break;
                }
                $headers = array_map(fn (mixed $cell): string => mb_strtolower(self::text($cell)), $cells);
                $plateColumn = array_key_first(array_intersect($headers, self::PLATE_HEADERS));
                $kmColumn = array_key_first(array_intersect($headers, self::KM_HEADERS));
                $columns = $plateColumn !== null && $kmColumn !== null ? [$plateColumn, $kmColumn] : null;

                continue;
            }

            $plate = self::text($cells[$columns[0]] ?? null);
            $km = $cells[$columns[1]] ?? null;
            if ($plate !== '' || self::text($km) !== '') {
                $result[$index + 1] = [$plate, $km];
            }
        }

        return match (true) {
            $columns === null => 'Không tìm thấy dòng tiêu đề, file cần có 2 cột: Biển số xe, Km đầu kỳ.',
            $result === [] => 'File không có dòng dữ liệu nào.',
            count($result) > self::MAX_ROWS => 'File có '.count($result).' dòng, mỗi lần chỉ import tối đa '.self::MAX_ROWS.' dòng.',
            default => $result,
        };
    }

    /**
     * Nhận cả ô số lẫn ô chữ gõ kiểu "179.199", "179,199", "179.199,5".
     */
    private static function parseKm(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return round((float) $value, 1);
        }

        $text = str_replace(' ', '', self::text($value));
        if (! preg_match('/^(?<whole>\d+|\d{1,3}(?:(?<group>[.,])\d{3})(?:\k<group>\d{3})*)(?:[.,](?<decimal>\d{1,2}))?$/', $text, $match)) {
            return null;
        }

        return round((float) (str_replace(['.', ','], '', $match['whole']).'.'.($match['decimal'] ?? '0')), 1);
    }

    private static function text(mixed $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $value));
    }

    private static function km(float $km): string
    {
        return number_format($km, 1, ',', '.');
    }

    private static function money(int $amount): string
    {
        return number_format($amount, 0, ',', '.');
    }
}
