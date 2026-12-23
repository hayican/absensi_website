<?php

namespace App\Http\Controllers\Admin\MasterData;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\ExportMapping;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\CsvSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ExportMappingController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly CsvSanitizer $csvSanitizer,
    ) {}

    public function exportMappingIndex(): Response
    {
        ExportMapping::ensureDefaults();

        return Inertia::render('admin/ExportMapping', [
            'mappings' => ExportMapping::query()
                ->with('updater:id,nik,name')
                ->orderBy('mapping_key')
                ->get(),
        ]);
    }

    public function updateExportMapping(Request $request, ExportMapping $exportMapping): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $isBooleanOption = in_array($exportMapping->mapping_key, ExportMapping::BOOLEAN_KEYS, true);

        $validated = $request->validate([
            'mapping_value' => $isBooleanOption
                ? ['required', 'string', Rule::in(['true', 'false'])]
                : ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        $newValue = trim((string) $validated['mapping_value']);
        if (! $isBooleanOption && $this->csvSanitizer->hasFormulaPrefix($newValue)) {
            throw ValidationException::withMessages([
                'mapping_value' => ['Kode mapping tidak boleh diawali karakter formula (=, +, -, @).'],
            ]);
        }

        if (! $isBooleanOption) {
            $duplicate = ExportMapping::query()
                ->where('id', '!=', $exportMapping->id)
                ->whereNotIn('mapping_key', ExportMapping::BOOLEAN_KEYS)
                ->whereRaw('LOWER(TRIM(mapping_value)) = ?', [mb_strtolower($newValue)])
                ->exists();

            if ($duplicate) {
                throw ValidationException::withMessages([
                    'mapping_value' => ['Kode mapping sudah digunakan oleh status lain.'],
                ]);
            }
        }

        $newDescription = array_key_exists('description', $validated) && $validated['description'] !== null
            ? trim((string) $validated['description'])
            : $exportMapping->description;

        if ($newDescription !== null && $newDescription !== '' && $this->csvSanitizer->hasFormulaPrefix($newDescription)) {
            throw ValidationException::withMessages([
                'description' => ['Catatan mapping tidak boleh diawali karakter formula (=, +, -, @).'],
            ]);
        }

        $old = ['mapping_value' => $exportMapping->mapping_value, 'description' => $exportMapping->description];
        $exportMapping->update([
            'mapping_value' => $newValue,
            'description' => $newDescription,
            'updated_by' => $actor->id,
        ]);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'export_mappings',
            recordId: $exportMapping->id,
            action: AuditAction::UPDATE,
            oldValues: $old,
            newValues: ['mapping_value' => $exportMapping->mapping_value, 'description' => $exportMapping->description],
        );

        return response()->json(['mapping' => $exportMapping->fresh('updater:id,nik,name')]);
    }
}
