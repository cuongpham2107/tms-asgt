<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Chuyến BDSC đang chạy từng bị đồng bộ trạng thái thành "return_trip", làm app lái xe ẩn nút "Bàn giao xe".
     * Đưa các chuyến đó về "started".
     */
    public function up(): void
    {
        DB::table('trips')
            ->where('is_bdsc', true)
            ->where('status', 'return_trip')
            ->update(['status' => 'started']);
    }

    /**
     * Không khôi phục: "return_trip" là trạng thái sai cho chuyến BDSC.
     */
    public function down(): void {}
};
