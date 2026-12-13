<?php

namespace App\Services\Km;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderDeliveryPoint;
use App\Models\TripCheckpoint;
use Illuminate\Support\Collection;

/**
 * Km có hàng của từng đơn = km mốc Hoàn thành lớn nhất − km mốc Đến lấy hàng ĐẦU TIÊN theo thứ tự truyền vào.
 * Nơi gọi quyết định thứ tự: tính km chuyến / ca truyền mốc sắp theo km, lúc giao xong đơn truyền theo thứ tự tạo.
 */
class OrderLoadedKm
{
    /**
     * @param  Collection<int, TripCheckpoint>  $checkpoints  mốc arrived_pickup / completed có order_id và km
     * @return array<int, float> order_id => loaded km (chỉ đơn có đủ cả hai mốc)
     */
    public static function fromCheckpoints(Collection $checkpoints): array
    {
        $result = [];

        foreach ($checkpoints->groupBy('order_id') as $orderId => $orderCheckpoints) {
            $pickupKm = $orderCheckpoints->first(fn (TripCheckpoint $cp): bool => $cp->getRawOriginal('checkpoint_type') === 'arrived_pickup')?->km_reading;
            $completedKm = $orderCheckpoints->filter(fn (TripCheckpoint $cp): bool => $cp->getRawOriginal('checkpoint_type') === 'completed')->max('km_reading');

            if ($pickupKm !== null && $completedKm !== null) {
                $result[(int) $orderId] = max(0, (float) $completedKm - (float) $pickupKm);
            }
        }

        return $result;
    }

    /**
     * Ghi thẳng vào DB (không qua model event), giữ nguyên cách ghi cũ của tính km chuyến / ca.
     *
     * @param  Collection<int, TripCheckpoint>  $checkpoints
     */
    public static function record(Collection $checkpoints): void
    {
        foreach (self::fromCheckpoints($checkpoints) as $orderId => $loadedKm) {
            Order::query()->where('id', $orderId)->update(['loaded_km' => $loadedKm]);
        }
    }

    /**
     * Số mốc Hoàn thành một đơn phải có thì mới hết hàng trên xe. Đơn chưa hoàn thành còn chở hàng
     * cho tới khi đủ số điểm giao; đơn đã hoàn thành lấy số mốc thực có (đơn cũ có thể thiếu mốc).
     *
     * @param  Collection<int, TripCheckpoint>  $checkpoints  mốc arrived_pickup / completed có order_id
     * @return array<int, int> order_id => số mốc Hoàn thành cần có
     */
    public static function expectedCompletions(Collection $checkpoints): array
    {
        $expected = $checkpoints
            ->filter(fn (TripCheckpoint $cp): bool => $cp->getRawOriginal('checkpoint_type') === 'completed')
            ->countBy(fn (TripCheckpoint $cp): int => (int) $cp->order_id)
            ->all();

        if ($expected === []) {
            return [];
        }

        $pointCounts = OrderDeliveryPoint::query()
            ->whereIn('order_id', Order::query()
                ->whereIn('id', array_keys($expected))
                ->where('status', '!=', OrderStatus::Completed->value)
                ->select('id'))
            ->groupBy('order_id')
            ->selectRaw('order_id, count(*) as aggregate')
            ->pluck('aggregate', 'order_id');

        foreach ($pointCounts as $orderId => $pointCount) {
            $expected[(int) $orderId] = max($expected[(int) $orderId], (int) $pointCount);
        }

        return $expected;
    }
}
