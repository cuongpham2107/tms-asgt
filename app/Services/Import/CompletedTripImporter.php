<?php

namespace App\Services\Import;

use App\Enums\CargoType;
use App\Enums\CheckpointType;
use App\Enums\OrderDeliveryPointStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TripStatus;
use App\Enums\VehicleOwnerType;
use App\Filament\Resources\Orders\Actions\Concerns\CreatesOrderTransportCards;
use App\Filament\Resources\Orders\Schemas\OrderForm;
use App\Jobs\CalculateOrderCharge;
use App\Models\Area;
use App\Models\Customer;
use App\Models\FreightRate;
use App\Models\Location;
use App\Models\Order;
use App\Models\Trip;
use App\Models\TripCheckpoint;
use App\Models\Vehicle;
use Carbon\Carbon;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Đẩy bổ sung các chuyến đã chạy xong nhưng thiếu trên hệ thống: mỗi dòng Excel tạo 1 đơn + 1 chuyến Hoàn thành + các mốc A/B/C/D.
 *
 * Cột nhận theo tên tiêu đề (cùng tên với file "Xuất Excel" của Bảng kê), không theo vị trí.
 * Có bất kỳ dòng lỗi nào thì không ghi gì; dòng đã có trên hệ thống thì bỏ qua, nên sửa file rồi import lại không tạo trùng.
 */
class CompletedTripImporter
{
    public const int MAX_ROWS = 200;

    /** Giờ gõ trong file thường lệch giờ tài xế bấm mốc: cùng xe, cùng tuyến trong khoảng này coi là một chuyến. */
    private const int DUPLICATE_WINDOW_MINUTES = 60;

    /** Năm gõ 2 chữ số ("26") và ô chỉ có giờ đều ra năm rất nhỏ. */
    private const int MIN_YEAR = 2020;

    private const int LOCK_SECONDS = 120;

    /** Tiêu đề phải nằm trong các dòng đầu (file mẫu: dòng 1, file xuất từ Bảng kê: dòng 4). */
    private const int HEADER_SEARCH_ROWS = 10;

    private const array REQUIRED_HEADERS = [
        'service' => 'Loại hình phục vụ',
        'code' => 'Mã đơn hàng',
        'date' => 'Ngày',
        'plate' => 'BSX',
        'journey' => 'Hành trình',
        'loading_at' => 'Thời gian đóng hàng',
        'departed_at' => 'Thời gian xe chạy',
        'arrived_at' => 'Thời gian vào kho',
        'unloaded_at' => 'Thời gian hạ hàng',
        'customer' => 'Khách hàng',
        'owner' => 'Quản lý xe (xe công ty or xe thuê)',
        'cargo' => 'Loại hàng',
        'tonnage' => 'Trọng tải tính cước',
        'area' => 'Khu vực',
    ];

    private const array TIME_FORMATS = ['d/m/Y H:i', 'd/m/Y H:i:s', 'Y-m-d H:i', 'Y-m-d H:i:s'];

    private const array TIME_FIELDS = ['loading_at', 'departed_at', 'arrived_at', 'unloaded_at'];

    /** @var Collection<string, Vehicle> */
    private Collection $vehicles;

    /** @var Collection<string, Customer> */
    private Collection $customers;

    /** @var Collection<string, Area> */
    private Collection $areas;

    /** @var Collection<string, Collection<int, Location>> */
    private Collection $locations;

    /**
     * @return array{created: list<string>, skipped: list<string>, warnings: list<string>, errors: list<string>}
     */
    public function import(string $path, int $userId): array
    {
        // Hai người import cùng file một lúc thì cả hai đều không thấy đơn của nhau, sẽ tạo trùng.
        $lock = Cache::lock('import-completed-trips', self::LOCK_SECONDS);
        if (! $lock->get()) {
            return ['created' => [], 'skipped' => [], 'warnings' => [], 'errors' => ['Đang có người khác import chuyến, vui lòng thử lại sau ít phút.']];
        }

        try {
            return $this->importRows($path, $userId);
        } finally {
            $lock->release();
        }
    }

    /**
     * Đọc và kiểm tra file mà không ghi gì: dùng cho bước xem lại, và chính import() cũng chạy qua đây nên hai bên luôn khớp nhau.
     *
     * @return array{
     *     error: ?string,
     *     rows: list<array{line: int, status: 'new'|'skipped'|'error', messages: list<string>, cells: array<string, string>, trip: ?array<string, mixed>}>
     * }
     */
    public function preview(string $path): array
    {
        $rows = $this->readRows($path);
        if (is_string($rows)) {
            return ['error' => $rows, 'rows' => []];
        }

        $this->loadMasterData();
        $result = [];
        $seen = [];

        foreach ($rows as $line => $row) {
            $checked = $this->checkRow($row);

            if ($checked['trip'] !== null) {
                $trip = $checked['trip'];
                $key = implode('|', [
                    $trip['vehicle']->id, $trip['customer']->id, $trip['pickup']->id, $trip['delivery']->id, $trip['loading_at']->timestamp,
                ]);
                if (isset($seen[$key])) {
                    $checked = ['status' => 'skipped', 'messages' => ["trùng dòng {$seen[$key]} trong file"], 'trip' => null];
                } else {
                    $seen[$key] = $line;
                }
            }

            $result[] = ['line' => $line, ...$checked, 'cells' => $this->displayCells($row)];
        }

        return ['error' => null, 'rows' => $result];
    }

    /**
     * @return array{created: list<string>, skipped: list<string>, warnings: list<string>, errors: list<string>}
     */
    private function importRows(string $path, int $userId): array
    {
        $preview = $this->preview($path);
        $rows = collect($preview['rows']);
        $messagesOf = fn (string $status): array => $rows
            ->filter(fn (array $row): bool => $row['status'] === $status && $row['messages'] !== [])
            ->map(fn (array $row): string => "Dòng {$row['line']}: ".implode('; ', $row['messages']).'.')
            ->values()
            ->all();

        $result = [
            'created' => [],
            'skipped' => $messagesOf('skipped'),
            'warnings' => $messagesOf('new'),
            'errors' => $preview['error'] !== null ? [$preview['error']] : $messagesOf('error'),
        ];

        if ($result['errors'] !== []) {
            return $result;
        }

        $trips = $rows->pluck('trip')->filter()->values()->all();

        // Có người tạo đơn cùng lúc thì mã đơn / mã chuyến có thể trùng: làm lại cả lượt với mã mới.
        $result['created'] = retry(
            3,
            fn (): array => DB::transaction(fn (): array => array_map(
                fn (array $trip): string => $this->createTrip($trip, $userId),
                $trips,
            )),
            100,
            fn (\Throwable $e): bool => $e instanceof UniqueConstraintViolationException,
        );

        return $result;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{status: 'new'|'skipped'|'error', messages: list<string>, trip: ?array<string, mixed>}
     */
    private function checkRow(array $row): array
    {
        $result = fn (string $status, array $messages, ?array $trip = null): array => ['status' => $status, 'messages' => $messages, 'trip' => $trip];

        $code = self::text($row['code']);
        if ($code !== '') {
            return Order::query()->where('order_code', $code)->exists()
                ? $result('skipped', ["đơn {$code} đã có trên hệ thống"])
                : $result('error', ["không tìm thấy đơn {$code}, để trống cột Mã đơn hàng để hệ thống tự sinh mã"]);
        }

        [$trip, $errors] = $this->parseRow($row);
        if ($errors !== []) {
            return $result('error', $errors);
        }

        [$duplicate, $sameDayCode] = $this->findExisting($trip);
        if ($duplicate !== null) {
            return $result('skipped', [$duplicate]);
        }

        return $result('new', [
            ...($sameDayCode !== null ? ["cùng ngày đã có đơn {$sameDayCode} cùng xe, cùng tuyến nhưng khác giờ, cần kiểm tra lại"] : []),
            ...$this->warnings($row, $trip['vehicle']),
        ], $trip);
    }

    /**
     * Nội dung ô để người dùng đối chiếu; ô ngày giờ kiểu Excel được đổi từ số serial sang chữ.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, string>
     */
    private function displayCells(array $row): array
    {
        $cells = array_map(self::text(...), $row);
        foreach (self::TIME_FIELDS as $field) {
            $cells[$field] = self::dateTime($row[$field], self::TIME_FORMATS)?->format('H:i d/m/Y') ?? $cells[$field];
        }

        return $cells;
    }

    /**
     * @return array<int, array<string, mixed>>|string số dòng Excel => ô theo tên cột, hoặc thông báo lỗi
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
                $headers = array_map(self::key(...), $cells);
                if (! in_array(self::key('BSX'), $headers, true)) {
                    if ($index + 1 >= self::HEADER_SEARCH_ROWS) {
                        break;
                    }

                    continue;
                }

                $columns = array_map(fn (string $title): int|false => array_search(self::key($title), $headers, true), self::REQUIRED_HEADERS);
                $missing = array_keys(array_filter($columns, fn (int|false $column): bool => $column === false));
                if ($missing !== []) {
                    return 'File thiếu cột: '.implode(', ', array_map(fn (string $field): string => self::REQUIRED_HEADERS[$field], $missing)).'.';
                }

                continue;
            }

            $row = array_map(fn (int $column): mixed => $cells[$column] ?? null, $columns);
            if (array_filter($row, fn (mixed $value): bool => self::text($value) !== '') !== []) {
                $result[$index + 1] = $row;
            }
        }

        return match (true) {
            $columns === null => 'Không tìm thấy dòng tiêu đề (cần có cột BSX, Hành trình, Khách hàng…).',
            $result === [] => 'File không có dòng dữ liệu nào.',
            count($result) > self::MAX_ROWS => 'File có '.count($result).' dòng, mỗi lần chỉ import tối đa '.self::MAX_ROWS.' dòng.',
            default => $result,
        };
    }

    private function loadMasterData(): void
    {
        $this->vehicles = Vehicle::query()->get()->keyBy(fn (Vehicle $vehicle): string => VehicleDocumentImporter::normalizePlate((string) $vehicle->plate_number));
        $this->customers = Customer::query()->get()->keyBy(fn (Customer $customer): string => self::key($customer->code));
        $this->locations = Location::query()->get()->groupBy(fn (Location $location): string => self::key($location->code));
        // Bảng kê hiển thị khu vực PROVINCE là "Điểm khác"
        $this->areas = Area::query()->get()
            ->keyBy(fn (Area $area): string => self::key($area->code === 'PROVINCE' ? 'Điểm khác' : $area->code));
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{0: array<string, mixed>, 1: list<string>} [dữ liệu chuyến, lỗi]
     */
    private function parseRow(array $row): array
    {
        $errors = [];
        $find = function (Collection $items, string $label, mixed $value, string $key) use (&$errors): mixed {
            $item = $items->get($key);
            if ($item === null) {
                $errors[] = self::text($value) === '' ? "thiếu {$label}" : "không tìm thấy {$label} \"".self::text($value).'"';
            }

            return $item;
        };

        $type = match (self::key($row['service'])) {
            self::key('HHHK') => OrderType::Hhhk,
            self::key('Hàng ngoài') => OrderType::External,
            default => null,
        };
        if ($type === null) {
            $errors[] = 'Loại hình phục vụ phải là "HHHK" hoặc "Hàng ngoài"';
        }

        $cargoType = match (self::key($row['cargo'])) {
            self::key('GCR'), self::key('Hàng thường') => CargoType::Gcr,
            self::key('DGR'), self::key('Hàng nguy hiểm') => CargoType::Dangerous,
            default => null,
        };
        if ($cargoType === null) {
            $errors[] = 'Loại hàng phải là "GCR" hoặc "DGR"';
        }

        $area = $find($this->areas, 'khu vực', $row['area'], self::key($row['area']));
        $trip = [
            'type' => $type,
            'cargo_type' => $cargoType,
            'area' => $area,
            'vehicle' => $find($this->vehicles, 'xe', $row['plate'], VehicleDocumentImporter::normalizePlate(self::text($row['plate']))),
            'customer' => $find($this->customers, 'khách hàng', $row['customer'], self::key($row['customer'])),
        ];

        [$trip['pickup'], $trip['delivery'], $journeyErrors] = $this->parseJourney(self::text($row['journey']), $area);
        [$tonnage, $tonnageError] = $this->parseTonnage($row['tonnage'], $type);
        [$times, $timeErrors] = $this->parseTimes($row);

        return [
            [...$trip, 'tonnage' => $tonnage, ...$times],
            [...$errors, ...$journeyErrors, ...array_filter([$tonnageError]), ...$timeErrors],
        ];
    }

    /**
     * @return array{0: ?Location, 1: ?Location, 2: list<string>}
     */
    private function parseJourney(string $journey, ?Area $area): array
    {
        $codes = array_map(trim(...), preg_split('/->|→/u', $journey) ?: []);
        if (count($codes) !== 2 || in_array('', $codes, true)) {
            return [null, null, ["Hành trình \"{$journey}\" phải có dạng \"ĐIỂM LẤY -> ĐIỂM TRẢ\" (1 điểm trả)"]];
        }

        $errors = [];
        $locations = array_map(function (string $code) use ($area, &$errors): ?Location {
            $matches = $this->locations->get(self::key($code), collect());
            // Mã trùng ở nhiều khu vực: ưu tiên địa điểm thuộc khu vực của dòng, rồi tới địa điểm đã gán khu vực.
            foreach ([
                fn (Location $location): bool => $area !== null && $location->area_id === $area->id,
                fn (Location $location): bool => $location->area_id !== null,
            ] as $isPreferred) {
                if ($matches->count() > 1 && $matches->contains($isPreferred)) {
                    $matches = $matches->filter($isPreferred);
                }
            }

            if ($matches->count() !== 1) {
                $errors[] = $matches->isEmpty() ? "không tìm thấy địa điểm \"{$code}\"" : "mã địa điểm \"{$code}\" bị trùng, không xác định được";

                return null;
            }

            return $matches->first();
        }, $codes);

        return [...$locations, $errors];
    }

    /**
     * @return array{0: ?string, 1: ?string} [trọng tải, lỗi]
     */
    private function parseTonnage(mixed $value, ?OrderType $type): array
    {
        if (self::text($value) === '') {
            return [null, $type === OrderType::External ? 'hàng ngoài phải có Trọng tải tính cước' : null];
        }

        $tonnage = FreightRate::tonnageKey($value);

        return array_key_exists($tonnage, OrderForm::CHARGEABLE_WEIGHT_OPTIONS)
            ? [$tonnage, null]
            : [null, 'Trọng tải tính cước phải là một trong: '.implode(', ', OrderForm::CHARGEABLE_WEIGHT_OPTIONS).' (tấn)'];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{0: array<string, ?Carbon>, 1: list<string>}
     */
    private function parseTimes(array $row): array
    {
        $times = [];
        $errors = [];

        foreach (self::TIME_FIELDS as $field) {
            $times[$field] = self::dateTime($row[$field], self::TIME_FORMATS);
            if ($times[$field] === null) {
                $errors[] = self::REQUIRED_HEADERS[$field].' trống hoặc sai định dạng (dd/mm/yyyy hh:mm)';
            }
        }

        if ($errors !== []) {
            return [$times, $errors];
        }

        for ($i = 1; $i < count(self::TIME_FIELDS); $i++) {
            [$previous, $current] = [self::TIME_FIELDS[$i - 1], self::TIME_FIELDS[$i]];
            if ($times[$current]->lt($times[$previous])) {
                $errors[] = self::REQUIRED_HEADERS[$current].' sớm hơn '.self::REQUIRED_HEADERS[$previous];
            }
        }

        if ($times['unloaded_at']->isFuture()) {
            $errors[] = 'Thời gian hạ hàng ở tương lai, chỉ import chuyến đã chạy xong';
        }

        // Bảng kê lấy ngày theo giờ đóng hàng, lệch với cột Ngày thường là gõ nhầm.
        $date = self::dateTime($row['date'], ['d/m/Y', 'Y-m-d']);
        if ($date === null || ! $date->isSameDay($times['loading_at'])) {
            $errors[] = 'cột Ngày phải trùng ngày của Thời gian đóng hàng';
        }

        return [$times, $errors];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function warnings(array $row, Vehicle $vehicle): array
    {
        $isCompany = $vehicle->type === VehicleOwnerType::Company;
        $owner = $isCompany ? 'Xe công ty' : (self::text($vehicle->owner) ?: 'Xe thuê');
        $fileOwner = self::text($row['owner']);

        return array_values(array_filter([
            $fileOwner !== '' && self::key($fileOwner) !== self::key($owner)
                ? "file ghi quản lý xe \"{$fileOwner}\", hệ thống đang là \"{$owner}\" (giữ theo hệ thống)"
                : null,
            $isCompany ? "xe công ty {$vehicle->plate_number} chưa có lái xe, cần gán ở màn Chuyến đi" : null,
        ]));
    }

    /**
     * Đơn đã có của cùng xe, khách, điểm lấy và điểm trả (đơn chưa có điểm trả nào cũng tính, vì tài xế tự chọn điểm trên App).
     *
     * @param  array<string, mixed>  $trip
     * @return array{0: ?string, 1: ?string} [lý do coi là trùng, mã đơn cùng ngày nhưng khác giờ]
     */
    private function findExisting(array $trip): array
    {
        $loadingAt = $trip['loading_at'];
        $range = [
            $loadingAt->copy()->startOfDay()->subMinutes(self::DUPLICATE_WINDOW_MINUTES),
            $loadingAt->copy()->endOfDay()->addMinutes(self::DUPLICATE_WINDOW_MINUTES),
        ];

        $orders = Order::query()
            ->with(['tripCheckpoints' => fn ($query) => $query->where('checkpoint_type', CheckpointType::ArrivedPickup)])
            ->where('status', '!=', OrderStatus::Cancelled)
            ->where('customer_id', $trip['customer']->id)
            ->where('pickup_location_id', $trip['pickup']->id)
            ->whereHas('trip', fn (Builder $query) => $query->where('vehicle_id', $trip['vehicle']->id))
            ->where(fn (Builder $query) => $query
                ->whereDoesntHave('deliveryPoints')
                ->orWhereHas('deliveryPoints', fn (Builder $point) => $point->where('location_id', $trip['delivery']->id)))
            ->where(fn (Builder $query) => $query
                ->whereBetween('planned_loading_at', $range)
                ->orWhereHas('tripCheckpoints', fn (Builder $checkpoint) => $checkpoint
                    ->where('checkpoint_type', CheckpointType::ArrivedPickup)
                    ->where(fn (Builder $time) => $time->whereBetween('occurred_at', $range)->orWhereBetween('adjusted_at', $range))))
            ->orderBy('id')
            ->get();

        $sameDayCode = null;
        foreach ($orders as $order) {
            $existingAt = $order->tripCheckpoints->first()?->effectiveOccurredAt();
            if ($existingAt === null) {
                return ["đơn {$order->order_code} cùng xe, cùng tuyến đã được điều nhưng chưa có mốc đóng hàng, hãy cập nhật đơn đó thay vì tạo mới", null];
            }
            if (abs($existingAt->diffInMinutes($loadingAt)) <= self::DUPLICATE_WINDOW_MINUTES) {
                return ["trùng đơn {$order->order_code} (đóng hàng lúc {$existingAt->format('H:i d/m/Y')})", null];
            }
            if ($existingAt->isSameDay($loadingAt)) {
                $sameDayCode ??= $order->order_code;
            }
        }

        return [null, $sameDayCode];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createTrip(array $data, int $userId): string
    {
        $trip = Trip::create([
            'trip_code' => Trip::generateTripCode(),
            'vehicle_id' => $data['vehicle']->id,
            'created_by' => $userId,
            'status' => TripStatus::Completed,
            'started_at' => $data['loading_at'],
            'completed_at' => $data['unloaded_at'],
            'start_location_id' => $data['pickup']->id,
            'end_location_id' => $data['delivery']->id,
        ]);

        $order = Order::create([
            'order_code' => CreatesOrderTransportCards::generateOrderCode(),
            'type' => $data['type'],
            'area_id' => $data['area']->id,
            'customer_id' => $data['customer']->id,
            'cargo_type' => $data['cargo_type'],
            'chargeable_weight' => $data['tonnage'],
            'pickup_location_id' => $data['pickup']->id,
            'pickup_address' => $data['pickup']->address,
            'planned_loading_at' => $data['loading_at'],
            'trip_id' => $trip->id,
            'status' => OrderStatus::Completed,
            'sent_at' => $data['loading_at'],
            'created_by' => $userId,
        ]);

        $deliveryPoint = $order->deliveryPoints()->create([
            'location_id' => $data['delivery']->id,
            'address' => $data['delivery']->address,
            'sequence' => 1,
            'status' => OrderDeliveryPointStatus::Delivered,
            'arrived_at' => $data['arrived_at'],
            'delivered_at' => $data['unloaded_at'],
        ]);

        // Tắt event: mỗi mốc phát một broadcast đồng bộ, trong khi chuyến vừa tạo đã phát rồi.
        TripCheckpoint::withoutEvents(function () use ($data, $trip, $order, $deliveryPoint): void {
            foreach ([
                [CheckpointType::Started, 'loading_at', null],
                [CheckpointType::ArrivedPickup, 'loading_at', null],
                [CheckpointType::LeftPickup, 'departed_at', null],
                [CheckpointType::ArrivedDelivery, 'arrived_at', $deliveryPoint->id],
                [CheckpointType::Completed, 'unloaded_at', $deliveryPoint->id],
                [CheckpointType::End, 'unloaded_at', $deliveryPoint->id],
            ] as [$type, $time, $deliveryPointId]) {
                TripCheckpoint::create([
                    'trip_id' => $trip->id,
                    'order_id' => $order->id,
                    'delivery_point_id' => $deliveryPointId,
                    'checkpoint_type' => $type,
                    'occurred_at' => $data[$time],
                    'vehicle_id' => $trip->vehicle_id,
                ]);
            }
        });

        // OrderObserver chỉ tính cước khi đơn chuyển sang Hoàn thành, đơn này tạo ra đã Hoàn thành.
        if ($order->isExternal()) {
            CalculateOrderCharge::dispatch($order->id);
        }

        return $order->order_code;
    }

    /**
     * Ô ngày Excel (số serial) hoặc chuỗi theo các định dạng cho trước; làm tròn về phút.
     *
     * @param  list<string>  $formats
     */
    private static function dateTime(mixed $value, array $formats): ?Carbon
    {
        if (is_int($value) || is_float($value)) {
            $date = Carbon::parse(ExcelDate::excelToDateTimeObject($value)->format('Y-m-d H:i:s'))->roundMinute();

            return $date->year >= self::MIN_YEAR ? $date : null;
        }

        foreach ($formats as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, self::text($value));
            // 32/13/2026 không báo lỗi mà nhảy sang ngày khác, chỉ có cảnh báo.
            if ($date !== false && DateTimeImmutable::getLastErrors() === false && (int) $date->format('Y') >= self::MIN_YEAR) {
                return Carbon::instance($date)->startOfMinute();
            }
        }

        return null;
    }

    private static function text(mixed $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $value));
    }

    private static function key(mixed $value): string
    {
        return mb_strtolower(self::text($value));
    }
}
