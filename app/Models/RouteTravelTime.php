<?php

namespace App\Models;

use App\Models\Concerns\LogsChanges;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RouteTravelTime extends Model
{
    use HasFactory;
    use LogsChanges;

    protected $fillable = [
        'from_location_id',
        'to_location_id',
        'standard_minutes',
        'is_active',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'from_location_id' => 'integer',
            'to_location_id' => 'integer',
            'standard_minutes' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function fromLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'from_location_id');
    }

    public function toLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'to_location_id');
    }

    /**
     * Trả về bản đồ định mức đang hoạt động theo khoá "{from_location_id}:{to_location_id}".
     *
     * @return array<string, int>
     */
    public static function activeBenchmarkMap(): array
    {
        $map = [];

        $records = static::query()
            ->where('is_active', true)
            ->get(['from_location_id', 'to_location_id', 'standard_minutes']);

        foreach ($records as $record) {
            $map["{$record->from_location_id}:{$record->to_location_id}"] = (int) $record->standard_minutes;
        }

        return $map;
    }
}
