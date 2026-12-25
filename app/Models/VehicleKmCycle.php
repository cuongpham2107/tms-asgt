<?php

namespace App\Models;

use Database\Factories\VehicleKmCycleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Km của một xe trong một chu kỳ chốt KM over (12:00 ngày 23 → 12:00 ngày 23 tháng sau), ghi lúc job chốt chạy;
 * sau đó chỉ đổi khi import km đầu kỳ đã chốt với kế toán (CycleStartKmImporter) hoặc sửa km định mức.
 */
class VehicleKmCycle extends Model
{
    /** @use HasFactory<VehicleKmCycleFactory> */
    use HasFactory;

    protected $fillable = [
        'vehicle_id',
        'cycle_start',
        'cycle_end',
        'start_km',
        'end_km',
        'km_run',
        'tracks_km_over',
        'km_limit',
        'over_km',
        'over_fee_per_km',
        'over_fee',
        'vehicle_owner',
    ];

    protected function casts(): array
    {
        return [
            'cycle_start' => 'datetime',
            'cycle_end' => 'datetime',
            'start_km' => 'decimal:1',
            'end_km' => 'decimal:1',
            'km_run' => 'decimal:1',
            'over_km' => 'decimal:1',
            'tracks_km_over' => 'boolean',
            'km_limit' => 'integer',
            'over_fee_per_km' => 'integer',
            'over_fee' => 'integer',
            'start_km_confirmed_at' => 'datetime',
        ];
    }

    /**
     * Đặt km đầu / cuối kỳ và tính lại km chạy, km vượt, tiền vượt theo định mức, đơn giá đã lưu của chính kỳ này.
     */
    public function applyKm(float $startKm, float $endKm): static
    {
        $kmRun = max(0.0, $endKm - $startKm);
        $overKm = $this->tracks_km_over ? max(0.0, $kmRun - $this->km_limit) : 0.0;

        return $this->fill([
            'start_km' => $startKm,
            'end_km' => $endKm,
            'km_run' => $kmRun,
            'over_km' => $overKm,
            'over_fee' => (int) round($overKm * $this->over_fee_per_km),
        ]);
    }

    /**
     * Đổi km định mức của kỳ này và tính lại km vượt, tiền vượt.
     */
    public function applyLimit(int $kmLimit): static
    {
        return $this->fill(['km_limit' => $kmLimit])->applyKm((float) $this->start_km, (float) $this->end_km);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }
}
