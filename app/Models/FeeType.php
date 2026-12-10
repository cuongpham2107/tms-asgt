<?php

namespace App\Models;

use App\Enums\FeeCalcMethod;
use App\Models\Concerns\LogsChanges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Loại phí. Không có khách = phí dùng chung (nhập tay). Có khách = phí riêng của khách với cách tính + đơn giá:
 * kế toán chọn phí trong modal cước thì số tiền tự điền; bật "Tự cộng cho mọi đơn" thì hệ thống tự thêm.
 * Mã (code) là nhóm cột trong bảng kê nên nhiều dòng được trùng mã.
 */
class FeeType extends Model
{
    use LogsChanges;

    protected $fillable = [
        'customer_id',
        'pickup_location_id',
        'destination_zone_id',
        'match_location_ids',
        'location_match_mode',
        'code',
        'name',
        'calc_method',
        'amount',
        'auto_apply',
        'description',
        'sort',
        'is_active',
    ];

    protected $attributes = [
        'calc_method' => 'manual',
        'location_match_mode' => 'any',
    ];

    protected function casts(): array
    {
        return [
            'sort' => 'integer',
            'is_active' => 'boolean',
            'calc_method' => FeeCalcMethod::class,
            'amount' => 'decimal:2',
            'auto_apply' => 'boolean',
            'match_location_ids' => 'array',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function pickupLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'pickup_location_id');
    }

    public function destinationZone(): BelongsTo
    {
        return $this->belongsTo(BillingZone::class, 'destination_zone_id');
    }

    /**
     * Điều kiện tuyến / địa điểm của phí tự cộng: bỏ trống = mọi đơn.
     * - `pickup_location_id` / `destination_zone_id`: lọc theo điểm đóng và vùng trả đầu tiên.
     * - `match_location_ids` + `location_match_mode`: lọc theo danh sách địa điểm (đóng hoặc trả / chỉ đóng / chỉ trả).
     */
    public function matchesRoute(Order $order): bool
    {
        if ($this->pickup_location_id !== null && (int) $this->pickup_location_id !== (int) $order->pickup_location_id) {
            return false;
        }

        if ($this->destination_zone_id !== null) {
            $order->loadMissing('deliveryPoints.location');
            if ((int) $this->destination_zone_id !== (int) $order->deliveryPoints->sortBy('sequence')->first()?->location?->billing_zone_id) {
                return false;
            }
        }

        $locationIds = array_values(array_filter(
            array_map('intval', is_array($this->match_location_ids) ? $this->match_location_ids : []),
            fn (int $id): bool => $id > 0,
        ));

        if ($locationIds !== []) {
            $order->loadMissing('deliveryPoints');

            $matchesPickup = $order->pickup_location_id !== null
                && in_array((int) $order->pickup_location_id, $locationIds, true);
            $matchesDelivery = $order->deliveryPoints->contains(
                fn (OrderDeliveryPoint $dp): bool => $dp->location_id !== null
                    && in_array((int) $dp->location_id, $locationIds, true),
            );

            $mode = $this->location_match_mode ?: 'any';

            return match ($mode) {
                'pickup' => $matchesPickup,
                'delivery' => $matchesDelivery,
                default => $matchesPickup || $matchesDelivery,
            };
        }

        return true;
    }

    /**
     * Cách tính, mặc định "Nhập tay" khi bản ghi chưa có giá trị (VD: DB chưa chạy migration mới).
     */
    public function method(): FeeCalcMethod
    {
        return $this->calc_method ?? FeeCalcMethod::Manual;
    }

    /**
     * Phí dùng chung + phí riêng của khách.
     *
     * @param  Builder<FeeType>  $query
     */
    public function scopeAvailableFor(Builder $query, ?int $customerId): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('customer_id')->when($customerId, fn (Builder $q) => $q->orWhere('customer_id', $customerId)));
    }

    /**
     * Tên hiển thị trong ô chọn phí: phí riêng ghi thêm đơn giá.
     */
    public function optionLabel(): string
    {
        $method = $this->method();

        return $method->isAuto() && $this->amount !== null
            ? $this->name.' · '.self::money((float) $this->amount).' '.$method->unit()
            : $this->name;
    }

    /**
     * Số lượng gợi ý khi chọn phí cho đơn: số pallet, số thùng, số điểm rớt; còn lại 1.
     */
    public function suggestedQuantity(Order $order): float
    {
        return match ($this->method()) {
            FeeCalcMethod::PerPallet => (float) $order->pallet_count,
            FeeCalcMethod::PerPackage => (float) $order->total_packages,
            FeeCalcMethod::PerExtraDrop => (float) max(0, $order->deliveryPoints()->count() - 1),
            default => 1.0,
        };
    }

    /**
     * Số tiền phí theo cách tính. Phí nhập tay trả null (kế toán tự điền).
     *
     * @return array{amount: float, quantity: float, note: string}|null
     */
    public function calculate(float $quantity, ?float $basePrice): ?array
    {
        $method = $this->method();
        $rate = (float) $this->amount;

        if (! $method->isAuto() || $this->amount === null) {
            return null;
        }

        $amount = $method === FeeCalcMethod::PercentOfBase
            ? round((float) $basePrice * $rate / 100 * $quantity)
            : round($quantity * $rate);

        $note = match ($method) {
            FeeCalcMethod::Fixed => $quantity == 1 ? ($this->description ?: '') : self::number($quantity).' × '.self::money($rate),
            FeeCalcMethod::PercentOfBase => self::number($rate).'% đơn giá chính',
            default => self::number($quantity).' '.$method->quantityLabel().' × '.self::money($rate),
        };

        return ['amount' => $amount, 'quantity' => $quantity, 'note' => $note];
    }

    private static function money(float $value): string
    {
        return number_format($value, 0, ',', '.').' đ';
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
    }
}
