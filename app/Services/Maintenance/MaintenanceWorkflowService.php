<?php

namespace App\Services\Maintenance;

use App\Enums\MaintenanceJobStatus;
use App\Enums\MaintenanceJobType;
use App\Enums\MaintenanceTriggerType;
use App\Filament\Resources\Trips\Actions\CreateBdscTripAction;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceJob;
use App\Models\VehicleMaintenanceSchedule;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Nối Lịch bảo dưỡng → Công việc bảo dưỡng → Chuyến BDSC.
 */
class MaintenanceWorkflowService
{
    /**
     * @param  array{vehicle_id: int, title: string, job_type: string|MaintenanceJobType, priority?: string|null, planned_date: string|CarbonInterface, estimated_cost?: int|null, garage?: string|null, description?: string|null, schedule_id?: int|null}  $jobData
     * @param  array{start_location_id?: int|null, end_location_id?: int|null, driver_id?: int|null}  $tripData
     */
    public function createJobWithTrip(array $jobData, array $tripData, int $userId): VehicleMaintenanceJob
    {
        $jobType = $jobData['job_type'] instanceof MaintenanceJobType
            ? $jobData['job_type']
            : MaintenanceJobType::from($jobData['job_type']);

        $tripType = $jobType->tripMaintenanceType();
        if ($tripType === null) {
            throw new InvalidArgumentException("Loại \"{$jobType->getLabel()}\" không cần đưa xe đi nên không tạo chuyến BDSC.");
        }

        return DB::transaction(function () use ($jobData, $tripData, $jobType, $tripType, $userId): VehicleMaintenanceJob {
            $job = VehicleMaintenanceJob::query()->create([
                'vehicle_id' => $jobData['vehicle_id'],
                'title' => $jobData['title'],
                'job_type' => $jobType,
                'priority' => filled($jobData['priority'] ?? null) ? $jobData['priority'] : 'medium',
                'planned_date' => $jobData['planned_date'],
                'estimated_cost' => $jobData['estimated_cost'] ?? null,
                'garage' => $jobData['garage'] ?? null,
                'description' => $jobData['description'] ?? null,
                'schedule_id' => $jobData['schedule_id'] ?? null,
                'status' => MaintenanceJobStatus::Pending,
                'created_by' => $userId,
            ]);

            CreateBdscTripAction::createBdscTrip([
                'maintenance_types' => [$tripType->value],
                'vehicle_id' => $job->vehicle_id,
                'driver_id' => $tripData['driver_id'] ?? null,
                'start_location_id' => $tripData['start_location_id'] ?? null,
                'end_location_id' => $tripData['end_location_id'] ?? null,
                'planned_at' => $job->planned_date->copy()->setTimeFrom(now()),
                'note' => trim($job->title."\n".($job->description ?? '')),
                'maintenance_job_id' => $job->id,
            ], $userId);

            return $job;
        });
    }

    /**
     * @param  array{vehicle_id: int, name: string, job_type: string|MaintenanceJobType, priority?: string|null, trigger_type: string|MaintenanceTriggerType, km_interval?: int|null, date_interval_days?: int|null, is_mandatory?: bool, garage?: string|null, estimated_cost?: int|null, description?: string|null}  $scheduleData
     * @param  array{start_location_id?: int|null, end_location_id?: int|null, driver_id?: int|null, first_planned_date?: string|null}  $tripData
     */
    public function createScheduleWithFirstJob(array $scheduleData, array $tripData, int $userId): VehicleMaintenanceSchedule
    {
        $trigger = $scheduleData['trigger_type'] instanceof MaintenanceTriggerType
            ? $scheduleData['trigger_type']
            : MaintenanceTriggerType::from($scheduleData['trigger_type']);

        $kmInterval = (int) ($scheduleData['km_interval'] ?? 0);
        $dayInterval = (int) ($scheduleData['date_interval_days'] ?? 0);

        if ($trigger->usesKm() && $kmInterval <= 0) {
            throw new InvalidArgumentException('Lịch theo km cần nhập số km định kỳ.');
        }
        if ($trigger->usesDate() && $dayInterval <= 0) {
            throw new InvalidArgumentException('Lịch theo ngày cần nhập số ngày định kỳ.');
        }

        $firstDate = filled($tripData['first_planned_date'] ?? null)
            ? Carbon::parse($tripData['first_planned_date'])->startOfDay()
            : today()->addDays($trigger->usesDate() ? $dayInterval : 0);

        return DB::transaction(function () use ($scheduleData, $tripData, $trigger, $kmInterval, $dayInterval, $firstDate, $userId): VehicleMaintenanceSchedule {
            $vehicle = Vehicle::query()->findOrFail($scheduleData['vehicle_id']);
            $currentKm = (float) ($vehicle->current_mileage ?? 0);

            $schedule = VehicleMaintenanceSchedule::query()->create([
                'vehicle_id' => $vehicle->id,
                'name' => $scheduleData['name'],
                'job_type' => $scheduleData['job_type'],
                'priority' => filled($scheduleData['priority'] ?? null) ? $scheduleData['priority'] : 'medium',
                'description' => $scheduleData['description'] ?? null,
                'trigger_type' => $trigger,
                'km_interval' => $trigger->usesKm() ? $kmInterval : null,
                'km_current' => $currentKm,
                'km_next_trigger' => $trigger->usesKm() ? $currentKm + $kmInterval : null,
                'date_interval_days' => $trigger->usesDate() ? $dayInterval : null,
                'date_next_trigger' => $trigger->usesDate() ? $firstDate->toDateString() : null,
                'estimated_cost' => $scheduleData['estimated_cost'] ?? null,
                'garage' => $scheduleData['garage'] ?? null,
                'is_mandatory' => (bool) ($scheduleData['is_mandatory'] ?? false),
                'auto_create_job' => true,
                'is_active' => true,
                'created_by' => $userId,
            ]);

            $this->spawnJobForSchedule($schedule, $tripData, $firstDate, $userId);

            return $schedule->refresh();
        });
    }

    /**
     * Mốc kế tiếp tính từ lần làm (km + ngày).
     *
     * @return array{km_next_trigger: float|null, date_next_trigger: string|null}
     */
    public function nextTriggers(VehicleMaintenanceSchedule $schedule, float $km, CarbonInterface $from): array
    {
        return [
            'km_next_trigger' => $schedule->trigger_type->usesKm() ? $km + (int) $schedule->km_interval : null,
            'date_next_trigger' => $schedule->trigger_type->usesDate()
                ? $from->copy()->addDays((int) $schedule->date_interval_days)->toDateString()
                : null,
        ];
    }

    /**
     * Sinh Job + chuyến cho lần kế tiếp của Lịch; null nếu Lịch còn Job mở (chống sinh trùng).
     *
     * @param  array{start_location_id?: int|null, end_location_id?: int|null, driver_id?: int|null}  $tripData
     */
    public function spawnJobForSchedule(VehicleMaintenanceSchedule $schedule, array $tripData, CarbonInterface $plannedDate, int $userId): ?VehicleMaintenanceJob
    {
        $hasOpenJob = $schedule->maintenanceJobs()
            ->whereIn('status', MaintenanceJobStatus::openStatuses())
            ->exists();

        if ($hasOpenJob) {
            return null;
        }

        $job = $this->createJobWithTrip([
            'vehicle_id' => $schedule->vehicle_id,
            'title' => $schedule->name,
            'job_type' => $schedule->job_type,
            'priority' => $schedule->priority?->value,
            'planned_date' => $plannedDate->toDateString(),
            'estimated_cost' => $schedule->estimated_cost,
            'garage' => $schedule->garage,
            'description' => $schedule->description,
            'schedule_id' => $schedule->id,
        ], $tripData, $userId);

        $schedule->update(['last_triggered_at' => now()]);

        return $job;
    }
}
