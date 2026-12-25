<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_charges', function (Blueprint $table) {
            $table->json('waiting_modes')->nullable()->comment('Kiểu chờ nổ máy / không nổ máy kế toán chọn cho điểm lấy và từng điểm trả');
        });
    }

    public function down(): void
    {
        Schema::table('order_charges', function (Blueprint $table) {
            $table->dropColumn('waiting_modes');
        });
    }
};
