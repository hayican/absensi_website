<?php

namespace App\Enums;

enum LeaveType: string
{
    case CUTI = 'CUTI';
    case SAKIT = 'SAKIT';
    case IZIN = 'IZIN';

    /** Human label used by dashboards and exports. */
    public function label(): string
    {
        return match ($this) {
            self::CUTI => 'Cuti',
            self::SAKIT => 'Sakit',
            self::IZIN => 'Izin',
        };
    }
}
