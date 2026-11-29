<?php

namespace App\Filament\Widgets\Concerns;

use App\Enums\OrderStatus;
use App\Filament\Pages\DriverMonthlyKmReport;
use App\Models\Order;
use App\Services\Shift\ShiftScheduleService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Bộ lọc kỳ (tháng / tuần / hôm nay / toàn bộ) theo ngày dự kiến đóng hàng (ca 8h–8h+),
 * loại trừ đơn Nháp và Đã huỷ để đồng bộ với số liệu chuyến vận hành.
 */
trait FiltersOrdersByPeriod
{
    public ?string $filter = 'month';

    /**
     * @return array<string, string>
     */
    public function getFilters(): array
    {
        return [
            'month' => 'Tháng này',
            'week' => 'Tuần này',
            'today' => 'Hôm nay',
            'all' => 'Toàn bộ thời gian',
        ];
    }

    /**
     * @return Builder<Order>
     */
    protected function ordersInPeriod(): Builder
    {
        $filter = $this->filter ?: 'month';
        $query = Order::query()
            ->whereNotIn('orders.status', [
                OrderStatus::Draft->value,
                OrderStatus::Cancelled->value,
            ]);

        if ($filter !== 'all') {
            $shiftDate = ShiftScheduleService::getShiftWindow()[0]->toDateString();
            [$from, $to] = DriverMonthlyKmReport::rangeFor($filter, $shiftDate);
            $query->where('orders.planned_loading_at', '>=', $from)
                ->where('orders.planned_loading_at', '<', $to);
        }

        return $query;
    }
}
