<?php

namespace App\Observers;

use App\Jobs\RecalculateWaitingAfterBenchmarkChange;
use App\Models\RouteTravelTime;

/**
 * Thêm / sửa / xoá định mức tuyến (kể cả Import Excel) thì tính lại giờ chờ các cước chưa khoá và chưa sửa tay,
 * để số đã lưu khớp với phần diễn giải tính theo định mức mới.
 */
class RouteTravelTimeObserver
{
    public function saved(RouteTravelTime $routeTravelTime): void
    {
        RecalculateWaitingAfterBenchmarkChange::dispatch();
    }

    public function deleted(RouteTravelTime $routeTravelTime): void
    {
        RecalculateWaitingAfterBenchmarkChange::dispatch();
    }
}
