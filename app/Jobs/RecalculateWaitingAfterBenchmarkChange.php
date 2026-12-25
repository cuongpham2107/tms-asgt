<?php

namespace App\Jobs;

use App\Models\OrderCharge;
use App\Services\Billing\OrderChargeCalculator;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Định mức thời gian di chuyển (route_travel_times) đổi → phần "chờ vào kho" tính vào giờ chờ của khách đổi theo
 * (xem TravelTimeFormula), nên tính lại giờ chờ của cước:
 *   - chưa khoá (chưa xuất bảng kê), và
 *   - chưa từng được kế toán sửa tay (manually_updated_at rỗng) — cước sửa tay luôn giữ nguyên.
 * Unique: import hàng trăm tuyến một lúc chỉ tạo một job.
 */
class RecalculateWaitingAfterBenchmarkChange implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return 'route-travel-benchmarks';
    }

    public function handle(OrderChargeCalculator $calculator): void
    {
        $total = 0;
        $updated = 0;

        OrderCharge::query()
            ->whereNull('exported_at')
            ->whereNull('manually_updated_at')
            ->with(['order', 'freightRate'])
            ->chunkById(200, function (Collection $charges) use ($calculator, &$total, &$updated): void {
                foreach ($charges as $charge) {
                    if ($charge->order === null) {
                        continue;
                    }

                    $total++;
                    $updated += $calculator->refreshWaiting($charge->order, $charge) ? 1 : 0;
                }
            });

        Log::info("[RecalculateWaitingAfterBenchmarkChange] {$updated}/{$total} cước tự động được tính lại giờ chờ.");
    }
}
