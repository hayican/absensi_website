<?php

use App\Models\ExportMapping;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        ExportMapping::ensureDefaults();

        ExportMapping::query()
            ->where('mapping_key', 'export_offday_overtime_to_export')
            ->update(['mapping_value' => 'true']);
    }

    public function down(): void
    {
        ExportMapping::query()
            ->where('mapping_key', 'export_offday_overtime_to_export')
            ->update(['mapping_value' => 'false']);
    }
};
