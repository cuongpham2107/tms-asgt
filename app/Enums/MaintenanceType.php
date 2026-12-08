<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum MaintenanceType: string implements HasColor, HasLabel
{
    case Maintenance = 'maintenance';
    case Repair = 'repair';
    case Inspection = 'inspection';

    public function getLabel(): string
    {
        return match ($this) {
            self::Maintenance => 'Bảo dưỡng',
            self::Repair => 'Sửa chữa',
            self::Inspection => 'Đăng kiểm',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Maintenance => 'info',
            self::Repair => 'warning',
            self::Inspection => 'primary',
        };
    }
}
