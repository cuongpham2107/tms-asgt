<?php

namespace App\Services\Maintenance;

use App\Enums\MaintenanceJobStatus;
use App\Enums\MaintenanceType;
use App\Enums\Priority;
use App\Filament\Resources\Trips\Actions\CreateBdscTripAction;
use App\Models\Trip;
use App\Models\VehicleMaintenanceJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Chuyến BDSC luôn đi kèm một Công việc bảo dưỡng: tạo chuyến là tạo công việc, xe sửa xong thì hoàn thành công việc.
 */
class MaintenanceWorkflowService
{
    /**
     * Tạo Công việc bảo dưỡng và chuyến BDSC gắn với nó từ form "Tạo chuyến đi sửa chữa".
     *
     * @param  array{maintenance_types?: list<string>, vehicle_id?: int|string|null, driver_id?: int|string|null, start_location_id?: int|string|null, end_location_id?: int|string|null, planned_at?: string|null, note?: string|null}  $data
     */
    public function createJobWithTrip(array $data, int $userId): Trip
    {
        $types = self::maintenanceTypes($data);

        return DB::transaction(function () use ($data, $types, $userId): Trip {
            $job = VehicleMaintenanceJob::query()->create([
                ...self::jobAttributes($data, $types),
                'priority' => Priority::Medium->value,
                'status' => MaintenanceJobStatus::Pending,
                'created_by' => $userId,
            ]);

            return CreateBdscTripAction::createBdscTrip([...$data, 'maintenance_job_id' => $job->id], $userId);
        });
    }

    /**
     * Sửa chuyến BDSC chưa bắt đầu (bấm biển số ở tab Kế hoạch BDSC) và đồng bộ sang Công việc đi kèm.
     *
     * @param  array{maintenance_types?: list<string>, vehicle_id?: int|string|null, start_location_id?: int|string|null, end_location_id?: int|string|null, planned_at?: string|null, note?: string|null}  $data
     */
    public function updatePlannedTrip(Trip $trip, array $data): Trip
    {
        $types = self::maintenanceTypes($data);

        return DB::transaction(function () use ($trip, $data, $types): Trip {
            $trip->update([
                'vehicle_id' => (int) $data['vehicle_id'],
                'maintenance_types' => array_map(fn (MaintenanceType $type): string => $type->value, $types),
                'start_location_id' => filled($data['start_location_id'] ?? null) ? (int) $data['start_location_id'] : null,
                'end_location_id' => filled($data['end_location_id'] ?? null) ? (int) $data['end_location_id'] : null,
                'planned_at' => $data['planned_at'] ?? $trip->planned_at,
                'note' => filled($data['note'] ?? null) ? trim((string) $data['note']) : null,
            ]);

            $trip->maintenanceJob?->update(self::jobAttributes($data, $types));

            return $trip->refresh();
        });
    }

    /**
     * Nhập chi phí khi xe sửa xong.
     *
     * @param  array{completed_at?: string|null, km_at_service?: float|int|string|null, actual_cost?: int|null, garage?: string|null, technician?: string|null, notes?: string|null}  $data
     */
    public function completeJob(VehicleMaintenanceJob $job, array $data): VehicleMaintenanceJob
    {
        return DB::transaction(function () use ($job, $data): VehicleMaintenanceJob {
            $job = VehicleMaintenanceJob::query()->lockForUpdate()->findOrFail($job->id);

            if ($job->status === MaintenanceJobStatus::Completed) {
                return $job;
            }

            $job->update([
                'status' => MaintenanceJobStatus::Completed,
                'completed_at' => filled($data['completed_at'] ?? null) ? Carbon::parse($data['completed_at'])->startOfDay() : today(),
                'km_at_service' => filled($data['km_at_service'] ?? null) ? (float) $data['km_at_service'] : null,
                'actual_cost' => $data['actual_cost'] ?? $job->actual_cost,
                'garage' => $data['garage'] ?? $job->garage,
                'technician' => $data['technician'] ?? $job->technician,
                'notes' => $data['notes'] ?? $job->notes,
            ]);

            return $job->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return non-empty-list<MaintenanceType>
     */
    private static function maintenanceTypes(array $data): array
    {
        $types = array_values(array_filter(array_map(
            fn ($value): ?MaintenanceType => $value instanceof MaintenanceType ? $value : MaintenanceType::tryFrom((string) $value),
            (array) ($data['maintenance_types'] ?? []),
        )));

        if ($types === []) {
            throw new InvalidArgumentException('Vui lòng chọn ít nhất một loại hình BDSC.');
        }

        if ((int) ($data['vehicle_id'] ?? 0) <= 0) {
            throw new InvalidArgumentException('Vui lòng chọn phương tiện.');
        }

        return $types;
    }

    /**
     * Công việc lấy loại hình đầu tiên làm loại, tiêu đề là các loại hình đã chọn.
     *
     * @param  array<string, mixed>  $data
     * @param  non-empty-list<MaintenanceType>  $types
     * @return array<string, mixed>
     */
    private static function jobAttributes(array $data, array $types): array
    {
        return [
            'vehicle_id' => (int) $data['vehicle_id'],
            'title' => implode(', ', array_map(fn (MaintenanceType $type): string => $type->getLabel(), $types)),
            'job_type' => $types[0]->jobType(),
            'planned_date' => Carbon::parse($data['planned_at'] ?? now())->toDateString(),
            'description' => filled($data['note'] ?? null) ? trim((string) $data['note']) : null,
        ];
    }
}
