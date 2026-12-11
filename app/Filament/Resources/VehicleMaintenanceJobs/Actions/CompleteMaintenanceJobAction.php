<?php

namespace App\Filament\Resources\VehicleMaintenanceJobs\Actions;

use App\Models\VehicleMaintenanceJob;
use App\Services\Maintenance\MaintenanceWorkflowService;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\RawJs;
use Illuminate\Support\Carbon;
use Throwable;

class CompleteMaintenanceJobAction
{
    public static function make(string $name = 'complete_maintenance_job'): Action
    {
        return Action::make($name)
            ->label('Hoàn thành BDSC')
            ->icon('heroicon-o-check-badge')
            ->color('success')
            ->visible(fn (VehicleMaintenanceJob $record): bool => $record->isOpen())
            ->authorize(fn (VehicleMaintenanceJob $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->modalHeading(fn (VehicleMaintenanceJob $record): string => "Hoàn thành: {$record->title}")
            ->modalSubmitActionLabel('Xác nhận hoàn thành')
            ->fillForm(fn (VehicleMaintenanceJob $record): array => [
                'completed_at' => today()->toDateString(),
                'km_at_service' => $record->latestTrip?->end_km ?? $record->vehicle?->current_mileage,
                'garage' => $record->garage,
            ])
            ->schema([
                DatePicker::make('completed_at')->label('Ngày hoàn thành')->native(true)->required()->live(onBlur: true),
                TextInput::make('km_at_service')->label('Km lúc làm')->numeric()->required()->live(onBlur: true),
                TextInput::make('actual_cost')->label('Chi phí thực tế')->mask(RawJs::make('$money($input)'))->stripCharacters(',')->numeric(),
                TextInput::make('garage')->label('Garage'),
                TextInput::make('technician')->label('Kỹ thuật viên'),
                Textarea::make('notes')->label('Ghi chú')->rows(2),
                Placeholder::make('next_occurrence')
                    ->label('Lần kế tiếp')
                    ->visible(fn (VehicleMaintenanceJob $record): bool => $record->schedule?->is_active ?? false)
                    ->content(function (VehicleMaintenanceJob $record, Get $get): string {
                        $next = app(MaintenanceWorkflowService::class)->nextTriggers(
                            $record->schedule,
                            (float) ($get('km_at_service') ?: 0),
                            Carbon::parse($get('completed_at') ?: today()),
                        );
                        $parts = array_filter([
                            $next['km_next_trigger'] !== null ? '~'.number_format($next['km_next_trigger'], 0, ',', '.').' km' : null,
                            $next['date_next_trigger'] !== null ? Carbon::parse($next['date_next_trigger'])->format('d/m/Y') : null,
                        ]);

                        return implode(' / ', $parts).' — sẽ tự tạo công việc và chuyến BDSC';
                    }),
            ])
            ->action(function (VehicleMaintenanceJob $record, array $data): void {
                try {
                    app(MaintenanceWorkflowService::class)->completeJob($record, $data, (int) auth()->id());
                    Notification::make()->success()->title('Đã hoàn thành công việc bảo dưỡng')->send();
                } catch (Throwable $e) {
                    report($e);
                    Notification::make()->danger()->title('Lỗi khi hoàn thành')->body($e->getMessage())->send();
                }
            });
    }
}
