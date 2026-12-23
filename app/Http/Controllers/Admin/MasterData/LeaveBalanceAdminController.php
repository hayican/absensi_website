<?php

namespace App\Http\Controllers\Admin\MasterData;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\LeaveBalance;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\LeaveBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LeaveBalanceAdminController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly LeaveBalanceService $balanceService,
    ) {}

    public function adjustLeaveBalance(Request $request, User $user): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($user->id === $actor->id) {
            abort(403, 'Dilarang menyesuaikan saldo cuti akun sendiri.');
        }

        $today = CarbonImmutable::now('Asia/Jakarta');
        $currentYear = (int) $today->year;

        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:'.$currentYear, 'max:'.($currentYear + 1)],
            'adjustment_days' => ['required', 'integer', 'between:-30,30'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ], [
            'year.min' => 'Tahun saldo hanya dapat dipilih untuk tahun berjalan atau tahun depan.',
            'year.max' => 'Tahun saldo hanya dapat dipilih untuk tahun berjalan atau tahun depan.',
            'adjustment_days.integer' => 'Penyesuaian saldo cuti harus berupa bilangan bulat.',
        ]);

        $year = (int) $validated['year'];
        $asOf = $year <= $today->year ? $today : null;

        $balance = DB::transaction(function () use ($user, $actor, $year, $asOf, $validated): LeaveBalance {
            $lockedBalance = LeaveBalance::query()
                ->whereKey($this->balanceService->ensureBalanceForYear($user, $year, $asOf)->id)
                ->lockForUpdate()
                ->firstOrFail();
            $oldAdjustment = (float) $lockedBalance->adjustment_days;

            $lockedBalance->update(['adjustment_days' => (float) $validated['adjustment_days']]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'leave_balances',
                recordId: $lockedBalance->id,
                action: AuditAction::UPDATE,
                oldValues: ['adjustment_days' => $oldAdjustment],
                newValues: ['adjustment_days' => (float) $lockedBalance->adjustment_days],
                reason: trim((string) $validated['reason']),
            );

            return $lockedBalance;
        });

        return response()->json(['leave_balance' => $balance->fresh()]);
    }
}
