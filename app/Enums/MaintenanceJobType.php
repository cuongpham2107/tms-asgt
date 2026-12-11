<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum MaintenanceJobType: string implements HasColor, HasLabel
{
    case PeriodicMaintenance = 'periodic_maintenance';
    case Repair = 'repair';
    case Inspection = 'inspection';
    case Registration = 'registration';
    case Insurance = 'insurance';

    public function getLabel(): string
    {
        return match ($this) {
            self::PeriodicMaintenance => 'Bảo dưỡng định kỳ',
            self::Repair => 'Sửa chữa',
            self::Inspection => 'Đăng kiểm',
            self::Registration => 'Đăng ký',
            self::Insurance => 'Bảo hiểm',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::PeriodicMaintenance => 'info',
            self::Repair => 'warning',
            self::Inspection => 'warning',
            self::Registration => 'primary',
            self::Insurance => 'success',
        };
    }

    /**
     * Loại hình chuyến BDSC tương ứng; null = việc giấy tờ, không cần đưa xe đi.
     */
    public function tripMaintenanceType(): ?MaintenanceType
    {
        return match ($this) {
            self::PeriodicMaintenance => MaintenanceType::Maintenance,
            self::Repair => MaintenanceType::Repair,
            self::Inspection => MaintenanceType::Inspection,
            self::Registration, self::Insurance => null,
        };
    }

    /**
     * @return array<string, string>
     */
    public static function tripOptions(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            if ($case->tripMaintenanceType() !== null) {
                $options[$case->value] = $case->getLabel();
            }
        }

        return $options;
    }
}
