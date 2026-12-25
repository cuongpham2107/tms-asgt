<?php

namespace App\Services\Billing;

use App\Enums\CargoType;
use App\Enums\CheckpointType;
use App\Enums\FeeCalcMethod;
use App\Enums\FreightPricingMethod;
use App\Models\FeeType;
use App\Models\FreightRate;
use App\Models\Order;
use App\Models\OrderCharge;
use App\Models\RouteTravelTime;
use App\Models\WaitingFeeRate;
use App\Services\Export\TripExcelExportService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Tính cước cho 1 đơn hàng ngoài và lưu vào order_charges.
 *
 * Lần đầu: lấy dữ liệu đầu vào từ đơn (loại hàng, trọng tải tính cước, trọng lượng); % dầu nhập tay trên page Thống kê.
 * Các lần sau: giữ nguyên các trường người dùng đã sửa, chỉ tra lại giá, giờ chờ và tổng tiền.
 * Dòng đã xuất bảng kê (exported_at) thì không đụng tới.
 */
class OrderChargeCalculator
{
    /** Giới hạn của cột order_charges.chargeable_tonnage decimal(5, 2). */
    public const MAX_CHARGEABLE_TONNAGE = 999.99;

    /** Giá theo khoảng: trọng lượng tính tiền dưới mốc (tấn) thì phí giờ chờ lấy bậc xe tương ứng (công thức kế toán). */
    private const WAITING_TIERS_BY_WEIGHT = [
        ['below' => 2, 'tier' => 2.5],
        ['below' => 3, 'tier' => 3.5],
        ['below' => 4, 'tier' => 5.0],
    ];

    /** Từ 4 tấn đến hết mốc này lấy bậc 8 tấn; trên mốc này kế toán chưa quy định. */
    private const WAITING_MAX_WEIGHT = 7;

    private const WAITING_TOP_TIER = 8.0;

    /** @var array<string, Collection<int, WaitingFeeRate>> Bảng giá phí chờ theo khách + loại phụ phí, đọc 1 lần cho cả lần xuất bảng kê. */
    private array $waitingRatesByCustomer = [];

    /** @var array<string, int>|null */
    private ?array $routeBenchmarks = null;

    public function __construct(private readonly TripExcelExportService $tripSummary) {}

    public function calculate(Order $order, ?OrderCharge $charge = null): OrderCharge
    {
        $charge ??= OrderCharge::firstOrNew(['order_id' => $order->id]);

        if ($charge->isLocked()) {
            return $charge;
        }

        $order->loadMissing(['pickupLocation', 'deliveryPoints.location', 'trip.vehicle']);
        $chargeDate = $order->planned_loading_at ?? $order->created_at ?? now();

        if (! $charge->exists) {
            $order->loadMissing('customer');
            $charge->fill([
                'customer_id' => $order->customer_id,
                'fuel_adjustment_percent' => (float) ($order->customer?->fuel_adjustment_percent ?? 0),
                'cancel_trip_percent' => (float) ($order->customer?->cancel_trip_percent ?? 0),
                'cargo_type' => $order->cargo_type,
                'rate_type' => (string) $order->rate_type,
                'chargeable_tonnage' => self::sanitizeChargeableTonnage($order->chargeable_weight),
                'is_return_trip' => (bool) $order->is_return_trip,
                'delivery_notes' => [[
                    'number' => null,
                    'actual_weight' => $order->total_weight === null ? null : (float) $order->total_weight,
                    'chargeable_weight' => $order->total_weight === null ? null : (float) $order->total_weight,
                ]],
            ]);
        }

        $charge->chargeable_tonnage = self::sanitizeChargeableTonnage($charge->chargeable_tonnage ?? $order->chargeable_weight);
        $charge->trip_id = $order->trip_id;

        $this->applyFreightRate($order, $charge, $chargeDate);

        $waiting = $this->waiting($order, $charge, $chargeDate);
        [$charge->waiting_minutes, $charge->waiting_fee] = [$waiting['minutes'], $waiting['fee']];

        $charge->save();
        $this->applyAutoFees($order, $charge);
        $charge->recalculateTotals()->save();

        return $charge;
    }

    /**
     * Tính lại riêng phần giờ chờ theo bảng phí hiện tại (giữ nguyên đơn giá cước và các phí khác).
     * Trả về true nếu số phút hoặc phí giờ chờ thay đổi.
     */
    public function refreshWaiting(Order $order, OrderCharge $charge): bool
    {
        if ($charge->isLocked()) {
            return false;
        }

        $order->loadMissing(['pickupLocation', 'deliveryPoints.location', 'trip.vehicle']);
        $waiting = $this->waiting($order, $charge, $order->planned_loading_at ?? $order->created_at ?? now());

        $charge->waiting_minutes = $waiting['minutes'];
        $charge->waiting_fee = $waiting['fee'];

        if (! $charge->isDirty(['waiting_minutes', 'waiting_fee'])) {
            return false;
        }

        $charge->recalculateTotals()->save();

        return true;
    }

    /**
     * Thêm các phí bật "Tự cộng mặc định" (ưu tiên phí riêng của khách, sau đó đến phí dùng chung),
     * khớp điều kiện tuyến / địa điểm nếu có.
     * Chỉ thay các dòng phí tự động; mã phí kế toán đã chọn/nhập tay thì giữ nguyên, không cộng thêm.
     */
    public function applyAutoFees(Order $order, OrderCharge $charge): void
    {
        $charge->fees()->where('is_auto', true)->delete();
        // Cùng mã = cùng loại phí (VD: "Chi phí bốc xếp" dùng chung nhập tay và bốc xếp riêng của khách), không cộng trùng.
        $appliedCodes = FeeType::query()->whereIn('id', $charge->fees()->select('fee_type_id'))->pluck('code')->all();

        $order->loadMissing('deliveryPoints.location');

        $candidates = FeeType::query()
            ->where(function ($query) use ($charge): void {
                $query->whereNull('customer_id');
                if ($charge->customer_id !== null) {
                    $query->orWhere('customer_id', $charge->customer_id);
                }
            })
            ->where('is_active', true)
            ->where('auto_apply', true)
            ->where('calc_method', '!=', FeeCalcMethod::Manual)
            ->when($appliedCodes !== [], fn ($q) => $q->whereNotIn('code', $appliedCodes))
            ->orderByRaw('CASE WHEN customer_id IS NOT NULL THEN 0 ELSE 1 END')
            ->orderBy('sort')
            ->get();

        foreach ($candidates as $feeType) {
            if (in_array($feeType->code, $appliedCodes, true)) {
                continue;
            }

            if (! $feeType->matchesRoute($order)) {
                continue;
            }

            $fee = $feeType->calculate($feeType->suggestedQuantity($order), $charge->base_price === null ? null : (float) $charge->base_price);
            if ($fee !== null && $fee['amount'] > 0) {
                $charge->fees()->create([
                    'fee_type_id' => $feeType->id,
                    'amount' => $fee['amount'],
                    'quantity' => $fee['quantity'],
                    'note' => $fee['note'] ?: null,
                    'is_auto' => true,
                ]);
                $appliedCodes[] = $feeType->code;
            }
        }

        $charge->unsetRelation('fees');
    }

    public static function sanitizeChargeableTonnage(mixed $value): ?float
    {
        if (blank($value)) {
            return null;
        }

        $clean = str_replace(',', '.', trim((string) $value));
        if (! is_numeric($clean)) {
            return null;
        }

        $tonnage = round((float) $clean, 2);

        if ($tonnage < 0 || $tonnage > self::MAX_CHARGEABLE_TONNAGE) {
            return null;
        }

        return $tonnage;
    }

    public static function parseKgToTons(mixed $weight): ?float
    {
        if (blank($weight)) {
            return null;
        }
        $clean = str_replace(',', '.', trim((string) $weight));
        if (! is_numeric($clean)) {
            return null;
        }
        $val = (float) $clean;

        return $val > 0 ? $val / 1000 : null;
    }

    /**
     * Tra lại đơn giá theo các giá trị đang sửa trên form (chưa lưu) — dùng để xem trước.
     *
     * @param  array{cargo_type?: mixed, rate_type?: ?string, chargeable_tonnage?: mixed, delivery_notes?: ?array, is_return_trip?: mixed, return_trip_percent?: mixed, is_cancelled_trip?: mixed, cancel_trip_percent?: mixed}  $attributes
     */
    public function previewFreightRate(Order $order, OrderCharge $charge, array $attributes): OrderCharge
    {
        $cargoType = $attributes['cargo_type'] ?? null;
        if (is_string($cargoType)) {
            $cargoType = CargoType::tryFrom($cargoType);
        }

        $draft = (clone $charge)->fill([
            'cargo_type' => $cargoType ?? $charge->cargo_type ?? $order->cargo_type ?? CargoType::Gcr,
            'rate_type' => (string) ($attributes['rate_type'] ?? ''),
            'chargeable_tonnage' => self::sanitizeChargeableTonnage($attributes['chargeable_tonnage'] ?? null),
            'delivery_notes' => $attributes['delivery_notes'] ?? $charge->delivery_notes ?? [],
            'is_return_trip' => (bool) ($attributes['is_return_trip'] ?? false),
            'return_trip_percent' => (float) ($attributes['return_trip_percent'] ?? 0),
            'is_cancelled_trip' => (bool) ($attributes['is_cancelled_trip'] ?? false),
            'cancel_trip_percent' => (float) ($attributes['cancel_trip_percent'] ?? 0),
        ]);

        $order->loadMissing(['pickupLocation', 'deliveryPoints.location', 'trip.vehicle']);
        $this->applyFreightRate($order, $draft, $order->planned_loading_at ?? $order->created_at ?? now());

        return $draft;
    }

    public function applyFreightRate(Order $order, OrderCharge $charge, CarbonInterface $date): void
    {
        $rate = $this->findFreightRate($order, $charge, $date);
        $charge->freight_rate_id = $rate?->id;
        $charge->setRelation('freightRate', $rate);
        $charge->price_code = $rate?->priceCode($charge->chargeable_tonnage);

        if ($rate === null) {
            $charge->base_price = null;

            return;
        }

        $multiplier = $charge->priceMultiplier();

        $validNotes = collect($charge->delivery_notes ?? [])
            ->filter(fn ($n) => filled($n['chargeable_weight'] ?? null));

        if ($rate->pricing_method === FreightPricingMethod::ByWeightRange && $validNotes->isNotEmpty()) {
            $totalBase = 0;
            $allMatched = true;

            foreach ($validNotes as $note) {
                $ton = self::parseKgToTons($note['chargeable_weight']);
                $price = $ton !== null ? $rate->priceFor($ton) : null;
                if ($price !== null) {
                    $totalBase += $price;
                } else {
                    $allMatched = false;
                }
            }

            $charge->base_price = $allMatched ? round($totalBase * $multiplier) : null;

            return;
        }

        $charge->base_price = $rate->priceFor($charge->chargeable_tonnage) !== null
            ? round($rate->priceFor($charge->chargeable_tonnage) * $multiplier)
            : null;
    }

    /**
     * Phí giờ chờ cho số phút đã trừ miễn phí: đủ block thì tính, phần lẻ vượt "thời gian miễn thêm" tính thêm 1 block.
     */
    public static function waitingFee(int $billableMinutes, float $fee, int $blockMinutes, int $graceMinutes): int
    {
        $blockMinutes = max(1, $blockMinutes);
        $blocks = intdiv($billableMinutes, $blockMinutes)
            + ($billableMinutes % $blockMinutes > $graceMinutes ? 1 : 0);

        return (int) round($blocks * $fee);
    }

    /**
     * Tuyến khu vực tính cước của điểm đi → khu vực của điểm trả đầu tiên, không có thì thử chiều ngược lại;
     * bảng giá phải có đơn giá cho trọng tải tính cước. Giá đúng loại xe được ưu tiên hơn giá áp mọi loại xe.
     */
    public function findFreightRate(Order $order, OrderCharge $charge, CarbonInterface $date): ?FreightRate
    {
        $origin = $order->pickupLocation?->billing_zone_id;
        $destination = $order->deliveryPoints->sortBy('sequence')->first()?->location?->billing_zone_id;

        $validNotes = collect($charge->delivery_notes ?? [])
            ->filter(fn ($n) => filled($n['chargeable_weight'] ?? null));

        if ($origin === null || $destination === null || ($charge->chargeable_tonnage === null && $validNotes->isEmpty())) {
            return null;
        }

        $vehicleType = $order->trip?->vehicle?->vehicle_type;
        $isStandardRate = blank($charge->rate_type) || $charge->rate_type === 'Chuẩn';

        $primaryCargoType = $charge->cargo_type ?? $order->cargo_type ?? CargoType::Gcr;
        $cargoTypes = [$primaryCargoType];
        if ($primaryCargoType !== CargoType::Gcr) {
            $cargoTypes[] = CargoType::Gcr;
        }

        foreach ($cargoTypes as $cargoType) {
            foreach ([[$origin, $destination], [$destination, $origin]] as [$from, $to]) {
                $rate = FreightRate::query()
                    ->with(['customer', 'originZone', 'destinationZone'])
                    ->where('customer_id', $charge->customer_id)
                    ->where('origin_zone_id', $from)
                    ->where('destination_zone_id', $to)
                    ->where('cargo_type', $cargoType)
                    ->when(
                        $isStandardRate,
                        fn (Builder $q) => $q->where(fn (Builder $sq) => $sq->whereNull('rate_type')->orWhere('rate_type', '')->orWhere('rate_type', 'Chuẩn')),
                        fn (Builder $q) => $q->where('rate_type', $charge->rate_type)
                    )
                    ->where(fn (Builder $q) => $q->whereNull('vehicle_type')->orWhere('vehicle_type', $vehicleType))
                    ->effectiveOn($date)
                    ->orderByDesc('vehicle_type')
                    ->get()
                    ->first(fn (FreightRate $r): bool => $this->rateCanPrice($r, $charge, $validNotes));

                if ($rate !== null) {
                    return $rate;
                }
            }
        }

        return null;
    }

    private function rateCanPrice(FreightRate $rate, OrderCharge $charge, Collection $validNotes): bool
    {
        if ($rate->pricing_method === FreightPricingMethod::ByWeightRange && $validNotes->isNotEmpty()) {
            return $validNotes->every(function ($note) use ($rate): bool {
                $ton = self::parseKgToTons($note['chargeable_weight']);

                return $ton !== null && $rate->priceFor($ton) !== null;
            });
        }

        return $charge->chargeable_tonnage !== null && $rate->priceFor($charge->chargeable_tonnage) !== null;
    }

    /**
     * Thời gian chờ = (đến điểm lấy hàng → rời điểm lấy hàng) + (đến điểm trả → hoàn thành).
     * Phí chỉ tính trên phần vượt thời gian miễn phí của từng chặng.
     * Lấy dòng phí giờ chờ theo khách hàng + loại hình tính phụ phí (xem previewWaiting).
     *
     * @return array{minutes: int, fee: float, loading: int, unloading: int, rate: ?WaitingFeeRate, tier: ?array{tonnage: mixed, fee: mixed, free_minutes: mixed}, billable: int}
     */
    private function waiting(Order $order, OrderCharge $charge, CarbonInterface $date): array
    {
        return $this->previewWaiting($order, $charge, null, null, $date);
    }

    /**
     * Bậc xe để tra phí giờ chờ. Bảng phí chờ chỉ có các bậc xe cố định, nên đơn tính giá theo khoảng trọng tải
     * phải quy tổng trọng lượng tính tiền về bậc xe; trọng tải tính cước trên đơn vẫn giữ nguyên.
     */
    private function waitingTonnage(OrderCharge $charge): float|string|null
    {
        $charge->loadMissing('freightRate');

        if ($charge->freightRate?->pricing_method !== FreightPricingMethod::ByWeightRange) {
            return $charge->chargeable_tonnage;
        }

        $weight = collect($charge->delivery_notes ?? [])
            ->sum(fn (array $note): float => self::parseKgToTons($note['chargeable_weight'] ?? null) ?? 0.0);

        if ($weight <= 0) {
            $weight = (float) $charge->chargeable_tonnage;
            $vehicleTiers = [1.25, ...array_column(self::WAITING_TIERS_BY_WEIGHT, 'tier'), self::WAITING_TOP_TIER];

            // Chưa nhập kg: trọng tải lấy từ đơn thường đã là bậc xe.
            if ($weight <= 0 || in_array($weight, $vehicleTiers, true)) {
                return $charge->chargeable_tonnage;
            }
        }

        foreach (self::WAITING_TIERS_BY_WEIGHT as $range) {
            if ($weight < $range['below']) {
                return $range['tier'];
            }
        }

        return $weight <= self::WAITING_MAX_WEIGHT ? self::WAITING_TOP_TIER : $charge->chargeable_tonnage;
    }

    /**
     * Các dòng phí giờ chờ còn hiệu lực trong ngày và có bậc xe cần tra, dòng "Thường" đứng trước.
     *
     * @return Collection<int, WaitingFeeRate>
     */
    private function waitingRates(OrderCharge $charge, CarbonInterface $date): Collection
    {
        $day = $date->toDateString();
        $tonnage = $this->waitingTonnage($charge);

        return ($this->waitingRatesByCustomer["{$charge->customer_id}:{$charge->surcharge_type}"] ??= WaitingFeeRate::query()
            ->where('customer_id', $charge->customer_id)
            ->where('surcharge_type', $charge->surcharge_type)
            ->get())
            ->filter(fn (WaitingFeeRate $rate): bool => ($rate->effective_from === null || $rate->effective_from->toDateString() <= $day)
                && ($rate->effective_to === null || $rate->effective_to->toDateString() >= $day))
            ->filter(fn (WaitingFeeRate $rate): bool => $rate->tierFor($tonnage) !== null)
            ->sortBy(fn (WaitingFeeRate $rate): array => [
                $rate->waiting_mode !== WaitingFeeRate::MODE_NORMAL,
                $rate->id,
            ])
            ->values();
    }

    /**
     * Dòng phí theo kiểu chờ; rỗng nếu khách không có đủ cả hai dòng "Nổ máy" và "Không nổ máy".
     *
     * @param  Collection<int, WaitingFeeRate>  $rates
     * @return array<string, WaitingFeeRate>
     */
    private function engineWaitingRates(Collection $rates): array
    {
        $engineOn = $rates->firstWhere('waiting_mode', WaitingFeeRate::MODE_ENGINE_ON);
        $engineOff = $rates->firstWhere('waiting_mode', WaitingFeeRate::MODE_ENGINE_OFF);

        return $engineOn === null || $engineOff === null ? [] : [
            WaitingFeeRate::MODE_ENGINE_ON => $engineOn,
            WaitingFeeRate::MODE_ENGINE_OFF => $engineOff,
        ];
    }

    /** Khách có giá chờ riêng cho cả nổ máy và không nổ máy → kế toán chọn kiểu chờ từng điểm. */
    public function hasEngineWaitingModes(Order $order, OrderCharge $charge): bool
    {
        return $this->engineWaitingRates($this->waitingRates($charge, $order->planned_loading_at ?? $order->created_at ?? now())) !== [];
    }

    /**
     * Tra trước phí giờ chờ theo thời lượng đóng/hạ hàng truyền vào (hoặc tự lấy theo đơn).
     * Với đơn nhiều điểm trả (hàng rớt điểm): miễn phí được trừ riêng cho từng điểm hạ hàng.
     * "minutes" trả về là tổng thời gian chờ tính tiền (đã trừ thời gian miễn phí từng chặng).
     * Điểm đã chọn nổ máy / không nổ máy: dùng đơn giá + miễn phí của kiểu đó, làm tròn block riêng từng điểm.
     * Các điểm chưa chọn: gộp phút rồi tính theo dòng phí chính như trước.
     *
     * @param  array<int, int>|int|null  $unloadingMinutes  Nhiều điểm trả: phút hạ hàng theo id điểm trả.
     * @return array{minutes: int, fee: float, loading: int, unloading: int, unloading_legs: list<int>, free_unloading_by_point: array<int, int>, mode_legs: list<array{label: string, minutes: int, mode: string, free: int, billable: int, price: float, fee: float}>, unselected: array{labels: list<string>, billable: int, fee: float}, billable_loading: int, billable_unloading: int, free_loading: int, free_unloading: int, rate: ?WaitingFeeRate, tier: ?array{tonnage: mixed, fee: mixed, free_minutes: mixed}, billable: int}
     */
    public function previewWaiting(
        Order $order,
        OrderCharge $charge,
        ?int $loadingMinutes = null,
        array|int|null $unloadingMinutes = null,
        ?CarbonInterface $date = null
    ): array {
        $date ??= $order->planned_loading_at ?? $order->created_at ?? now();

        $tonnage = $this->waitingTonnage($charge);
        $rates = $this->waitingRates($charge, $date);
        $engineRates = $this->engineWaitingRates($rates);
        $rate = $rates->first();
        $tier = $rate?->tierFor($tonnage);

        // Khách có dòng riêng "Đóng hàng" / "Hạ hàng" (hoặc dữ liệu cũ "Không nổ máy" / "Nổ máy")
        // thì mỗi đầu trừ miễn phí theo dòng của nó; không có thì dùng chung dòng phí chính.
        $loadingTier = ($rates->firstWhere('waiting_mode', WaitingFeeRate::MODE_LOADING)
            ?? $rates->firstWhere('waiting_mode', WaitingFeeRate::MODE_ENGINE_OFF))
            ?->tierFor($tonnage) ?? $tier;
        $unloadingTier = ($rates->firstWhere('waiting_mode', WaitingFeeRate::MODE_UNLOADING)
            ?? $rates->firstWhere('waiting_mode', WaitingFeeRate::MODE_ENGINE_ON))
            ?->tierFor($tonnage) ?? $tier;
        $freeLoadingMinutes = (int) ($loadingTier['free_minutes'] ?? 0);
        $freeUnloadingMinutes = (int) ($unloadingTier['free_minutes'] ?? 0);

        $order->loadMissing(['deliveryPoints', 'tripCheckpoints', 'trip.checkpoints']);

        // Đã chọn kiểu chờ thì phút phải đúng từng điểm → tính theo thứ tự xe ghé thật, giống form; còn lại giữ thứ tự trên đơn.
        $deliveryPoints = $engineRates !== [] && $charge->waiting_modes !== null
            ? $order->orderedDeliveryPoints()
            : $order->deliveryPoints->sortBy('sequence')->values();
        $isMultiPoint = $deliveryPoints->count() > 1;

        if ($loadingMinutes === null) {
            $row = $order->trip_id === null ? [] : ($this->tripSummary
                ->getTripSummaryRowsFromOrders(Order::query()->whereKey($order->id))
                ->firstWhere('order_id', $order->id) ?? []);
            $loadingMinutes = (int) ($row['raw_time_loading'] ?? $row['time_loading'] ?? 0);
        }

        if (is_array($unloadingMinutes)) {
            $unloadingLegs = $unloadingMinutes;
        } elseif ($isMultiPoint && $unloadingMinutes === null) {
            $checkpoints = $order->tripCheckpoints->isNotEmpty()
                ? $order->tripCheckpoints
                : ($order->trip?->checkpoints ?? collect());

            $points = [];
            foreach ($deliveryPoints as $dp) {
                $dpCheckpoints = $checkpoints->where('delivery_point_id', $dp->id);
                $cpC = $dpCheckpoints->firstWhere('checkpoint_type', CheckpointType::ArrivedDelivery);
                $cpD = $dpCheckpoints->where('checkpoint_type', CheckpointType::Completed)->last();
                $points[] = [
                    'location_id' => $dp->location_id,
                    'arrived_at' => $cpC?->effectiveOccurredAt() ?? $dp->arrived_at,
                    'delivered_at' => $cpD?->effectiveOccurredAt() ?? $dp->delivered_at,
                ];
            }

            // Hạ hàng tính phí = chờ vào kho (vượt định mức tuyến) + hạ hàng thực tế — xem TravelTimeFormula.
            $departedAt = $checkpoints->firstWhere('checkpoint_type', CheckpointType::LeftPickup)?->effectiveOccurredAt();
            $unloadingLegs = array_combine($deliveryPoints->pluck('id')->all(), array_column(
                TravelTimeFormula::deliveryLegs($order->pickup_location_id, $departedAt, $points, $this->routeBenchmarks ??= RouteTravelTime::activeBenchmarkMap()),
                'billable_unloading',
            ));
        } else {
            if ($unloadingMinutes === null) {
                $row ??= $order->trip_id === null ? [] : ($this->tripSummary
                    ->getTripSummaryRowsFromOrders(Order::query()->whereKey($order->id))
                    ->firstWhere('order_id', $order->id) ?? []);
                // Hạ hàng tính phí = hạ hàng thực tế + chờ vào kho (cột M bảng tổng hợp) — xem TravelTimeFormula.
                $unloadingMinutes = (int) ($row['raw_time_unloading'] ?? $row['time_unloading'] ?? 0)
                    + (int) ($row['time_warehouse_entry'] ?? 0);
            }
            $unloadingLegs = [(int) $deliveryPoints->first()?->id => $unloadingMinutes];
        }

        $stops = [['label' => 'Đóng hàng', 'point' => null, 'minutes' => $loadingMinutes, 'mode' => $charge->loadingWaitingMode(), 'free' => $freeLoadingMinutes]];
        foreach ($unloadingLegs as $pointId => $minutes) {
            $stops[] = [
                'label' => count($unloadingLegs) > 1 ? 'Điểm '.count($stops) : 'Hạ hàng',
                'point' => $pointId,
                'minutes' => $minutes,
                'mode' => $charge->unloadingWaitingMode($pointId),
                'free' => $freeUnloadingMinutes,
            ];
        }

        $modeLegs = [];
        $unselected = ['labels' => [], 'billable' => 0, 'fee' => 0.0];
        $billableLoading = 0;
        $billableUnloading = 0;
        $freeUnloadingByPoint = [];

        foreach ($stops as $stop) {
            $modeRate = $engineRates[$stop['mode'] ?? ''] ?? null;
            $modeTier = $modeRate?->tierFor($tonnage);
            $free = (int) ($modeTier['free_minutes'] ?? $stop['free']);
            $billable = max(0, $stop['minutes'] - $free);

            if ($stop['point'] === null) {
                $freeLoadingMinutes = $free;
                $billableLoading = $billable;
            } else {
                $freeUnloadingByPoint[$stop['point']] = $free;
                $billableUnloading += $billable;
            }

            if ($modeRate === null) {
                $unselected['labels'][] = $stop['label'];
                $unselected['billable'] += $billable;

                continue;
            }

            $modeLegs[] = [
                'label' => $stop['label'],
                'minutes' => $stop['minutes'],
                'mode' => $stop['mode'],
                'free' => $free,
                'billable' => $billable,
                'price' => (float) $modeTier['fee'],
                'fee' => (float) self::waitingFee($billable, (float) $modeTier['fee'], $modeRate->fee_block_minutes, $modeRate->grace_minutes),
            ];
        }

        $unselected['fee'] = $rate === null ? 0.0 : (float) self::waitingFee($unselected['billable'], (float) $tier['fee'], $rate->fee_block_minutes, $rate->grace_minutes);
        $billableMinutes = $billableLoading + $billableUnloading;

        return [
            'minutes' => $billableMinutes,
            'fee' => array_sum(array_column($modeLegs, 'fee')) + $unselected['fee'],
            'loading' => $loadingMinutes,
            'unloading' => array_sum($unloadingLegs),
            'unloading_legs' => array_values($unloadingLegs),
            'free_unloading_by_point' => $freeUnloadingByPoint,
            'mode_legs' => $modeLegs,
            'unselected' => $unselected,
            'billable_loading' => $billableLoading,
            'billable_unloading' => $billableUnloading,
            'free_loading' => $freeLoadingMinutes,
            'free_unloading' => $freeUnloadingMinutes,
            'rate' => $rate,
            'tier' => $tier,
            'billable' => $billableMinutes,
        ];
    }

    /**
     * Diễn giải phí giờ chờ tính tự động (hiện trong modal cước).
     */
    public function explainWaiting(
        Order $order,
        OrderCharge $charge,
        ?int $loadingMinutes = null,
        array|int|null $unloadingMinutes = null
    ): string {
        $waiting = $this->previewWaiting($order, $charge, $loadingMinutes, $unloadingMinutes, $order->planned_loading_at ?? $order->created_at ?? now());

        $tierKey = FreightRate::tonnageKey($this->waitingTonnage($charge));
        $isConverted = $tierKey !== FreightRate::tonnageKey($charge->chargeable_tonnage);

        if ($waiting['mode_legs'] !== []) {
            return ($isConverted ? "Bậc {$tierKey}T · " : '').$this->explainWaitingModes($waiting);
        }

        $freeLoading = $waiting['free_loading'];
        $freeUnloading = $waiting['free_unloading'];

        if (count($waiting['unloading_legs']) > 1) {
            $legParts = ["Đóng hàng {$waiting['loading']}' (tính {$waiting['billable_loading']}')"];
            foreach ($waiting['unloading_legs'] as $idx => $dur) {
                $pt = $idx + 1;
                $billablePt = max(0, $dur - $freeUnloading);
                $legParts[] = "Điểm {$pt}: {$dur}' (tính {$billablePt}')";
            }
            $legs = implode(' + ', $legParts);
        } else {
            $legs = "Đóng hàng {$waiting['loading']}' + hạ hàng {$waiting['unloading']}'";
        }

        if ($waiting['rate'] === null) {
            return $legs.' · chưa có phí giờ chờ cho khách '.($charge->customer?->code ?? '—')
                .', loại hình phụ phí "'.($charge->surcharge_type ?: 'Chuẩn').'", bậc '.$tierKey.'T';
        }

        $rate = $waiting['rate'];
        $blocks = intdiv($waiting['billable'], max(1, $rate->fee_block_minutes))
            + ($rate->grace_minutes < $waiting['billable'] % max(1, $rate->fee_block_minutes) ? 1 : 0);

        $freeText = $freeLoading === $freeUnloading
            ? "miễn {$freeLoading}'/chặng"
            : "miễn đóng hàng {$freeLoading}', hạ hàng {$freeUnloading}'/điểm";

        $tierText = $isConverted ? "bậc {$tierKey}T · " : '';

        return "{$legs} · {$tierText}{$freeText} → tính {$waiting['billable']}'"
            ." = {$blocks} × ".number_format((float) $waiting['tier']['fee'], 0, ',', '.')." đ (block {$rate->fee_block_minutes}', lẻ quá {$rate->grace_minutes}' tính thêm 1 block)";
    }

    /**
     * Diễn giải phí giờ chờ khi đã chọn kiểu chờ cho ít nhất một điểm.
     *
     * @param  array{mode_legs: list<array{label: string, minutes: int, mode: string, free: int, billable: int, price: float, fee: float}>, unselected: array{labels: list<string>, billable: int, fee: float}}  $waiting
     */
    private function explainWaitingModes(array $waiting): string
    {
        $money = fn (float $value): string => number_format($value, 0, ',', '.').' đ';

        $parts = array_map(
            fn (array $leg): string => "{$leg['label']} {$leg['minutes']}' (".mb_strtolower(WaitingFeeRate::MODE_LABELS[$leg['mode']]).", miễn {$leg['free']}') → tính {$leg['billable']}' = "
                .($leg['price'] > 0 ? (int) round($leg['fee'] / $leg['price']) : 0).' × '.$money($leg['price']),
            $waiting['mode_legs'],
        );

        if ($waiting['unselected']['labels'] !== []) {
            $parts[] = implode(', ', $waiting['unselected']['labels'])." chưa chọn kiểu chờ, tạm tính theo cách cũ: {$waiting['unselected']['billable']}' = ".$money($waiting['unselected']['fee']);
        }

        return implode(' + ', $parts);
    }

    /**
     * Diễn giải đơn giá gốc theo các giá trị đang có trên form cước (hiện trong modal).
     */
    public function explainPrice(Order $order, OrderCharge $charge, ?int $freightRateId): string
    {
        $tonnage = FreightRate::tonnageKey($charge->chargeable_tonnage);
        $rate = $freightRateId === null ? null : FreightRate::with(['originZone', 'destinationZone'])->find($freightRateId);

        $order->loadMissing(['pickupLocation.billingZone', 'deliveryPoints.location.billingZone']);
        $pickup = $order->pickupLocation;
        $delivery = $order->deliveryPoints->sortBy('sequence')->first()?->location;

        if ($rate !== null) {
            $isReverse = ($pickup?->billing_zone_id !== null && $rate->origin_zone_id !== $pickup->billing_zone_id);
            $direction = "{$rate->originZone?->name} → {$rate->destinationZone?->name}".($isReverse ? ' (chiều đối ứng)' : '');
            $cargoNote = ($charge->cargo_type !== null && $rate->cargo_type !== $charge->cargo_type)
                ? ' (áp dụng giá hàng thường)'
                : '';

            $validNotes = collect($charge->delivery_notes ?? [])
                ->filter(fn ($n) => filled($n['chargeable_weight'] ?? null));

            if ($validNotes->isNotEmpty() && $rate->pricing_method === FreightPricingMethod::ByWeightRange) {
                $parts = [];
                $totalBase = 0;
                foreach ($validNotes->values() as $idx => $n) {
                    $kgStr = str_replace(',', '.', trim((string) $n['chargeable_weight']));
                    $kg = (float) $kgStr;
                    $ton = $kg / 1000;
                    $p = $rate->priceFor($ton);
                    $tier = $rate->matchedTier($ton);
                    $label = $tier['label'] ?? ($rate->tonnageKey($ton).'T');
                    $noteNum = filled($n['number'] ?? null) ? "Phiếu {$n['number']}" : 'Phiếu '.($idx + 1);
                    $parts[] = "{$noteNum} (".number_format($kg, 0, ',', '.')." kg · {$label}: ".number_format((float) $p, 0, ',', '.').' đ)';
                    $totalBase += (float) $p;
                }

                $multiplier = $charge->priceMultiplier();
                $finalBase = round($totalBase * $multiplier);

                return "{$direction}{$cargoNote}: ".implode(' + ', $parts)
                    .($validNotes->count() > 1 ? ' = '.number_format($finalBase, 0, ',', '.').' đ' : '')
                    .$charge->priceMultiplierLabel();
            }

            return "{$direction} · {$tonnage}T{$cargoNote}: "
                .number_format((float) $rate->priceFor($charge->chargeable_tonnage), 0, ',', '.').' đ'
                .$charge->priceMultiplierLabel();
        }

        return match (true) {
            $pickup?->billingZone === null => 'Điểm lấy hàng '.($pickup?->code ?? '—').' chưa thuộc khu vực tính cước',
            $delivery?->billingZone === null => 'Điểm trả '.($delivery?->code ?? '—').' chưa thuộc khu vực tính cước',
            $tonnage === '' => 'Chưa có trọng tải tính cước',
            default => 'Bảng giá chưa có tuyến '.$pickup->billingZone->name.' ⇄ '.$delivery->billingZone->name
                .' (đã tìm cả 2 chiều đi và về cho khách '.($charge->customer?->code ?? '—').', '.($charge->cargo_type?->value ?? '—')
                .', loại hình "'.($charge->rate_type ?: 'Chuẩn').'") bậc '.$tonnage.'T',
        };
    }
}
