<?php

namespace App\Console\Commands;

use App\Models\AttendanceLog;
use App\Models\AttendanceRequest;
use App\Models\LeaveRequest;
use App\Models\SalesVisit;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PruneRetentionCommand extends Command
{
    protected $signature = 'attendance:prune-retention';

    protected $description = 'Purge photos, SKD attachments, raw GPS coordinates, and raw IPs older than retention months (FR-6)';

    public function handle(): int
    {
        /** @var int|numeric-string $configured */
        $configured = config('attendance.retention_months', 12);
        $months = max(1, (int) $configured);
        $cutoff = now('UTC')->subMonths($months);
        $disk = Storage::disk('local');

        AttendanceLog::query()
            ->where('created_at', '<', $cutoff)
            ->where(function ($q): void {
                $q->whereNotNull('clock_in_photo_url')
                    ->orWhereNotNull('clock_out_photo_url')
                    ->orWhereNotNull('clock_in_lat')
                    ->orWhereNotNull('clock_in_lng')
                    ->orWhereNotNull('clock_in_ip')
                    ->orWhereNotNull('clock_out_lat')
                    ->orWhereNotNull('clock_out_lng')
                    ->orWhereNotNull('clock_out_ip');
            })
            ->chunkById(200, function ($logs) use ($disk): void {
                foreach ($logs as $log) {
                    $updates = [
                        'clock_in_lat' => null,
                        'clock_in_lng' => null,
                        'clock_in_ip' => null,
                        'clock_out_lat' => null,
                        'clock_out_lng' => null,
                        'clock_out_ip' => null,
                    ];

                    if ($log->clock_in_photo_url !== null) {
                        if ($disk->delete($log->clock_in_photo_url) || ! $disk->exists($log->clock_in_photo_url)) {
                            $updates['clock_in_photo_url'] = null;
                        } else {
                            $this->warn("Gagal menghapus foto clock-in log #{$log->id}: {$log->clock_in_photo_url}");
                        }
                    }

                    if ($log->clock_out_photo_url !== null) {
                        if ($disk->delete($log->clock_out_photo_url) || ! $disk->exists($log->clock_out_photo_url)) {
                            $updates['clock_out_photo_url'] = null;
                        } else {
                            $this->warn("Gagal menghapus foto clock-out log #{$log->id}: {$log->clock_out_photo_url}");
                        }
                    }

                    $log->update($updates);
                }
            });

        SalesVisit::query()
            ->where('created_at', '<', $cutoff)
            ->where(function ($q): void {
                $q->whereNotNull('visit_in_photo_url')
                    ->orWhereNotNull('visit_in_lat')
                    ->orWhereNotNull('visit_in_lng')
                    ->orWhereNotNull('visit_in_ip')
                    ->orWhereNotNull('visit_out_lat')
                    ->orWhereNotNull('visit_out_lng')
                    ->orWhereNotNull('visit_out_ip');
            })
            ->chunkById(200, function ($visits) use ($disk): void {
                foreach ($visits as $visit) {
                    $updates = [
                        'visit_in_lat' => null,
                        'visit_in_lng' => null,
                        'visit_in_ip' => null,
                        'visit_out_lat' => null,
                        'visit_out_lng' => null,
                        'visit_out_ip' => null,
                    ];

                    if ($visit->visit_in_photo_url !== null) {
                        if ($disk->delete($visit->visit_in_photo_url) || ! $disk->exists($visit->visit_in_photo_url)) {
                            $updates['visit_in_photo_url'] = null;
                        } else {
                            $this->warn("Gagal menghapus foto visit-in #{$visit->id}: {$visit->visit_in_photo_url}");
                        }
                    }

                    $visit->update($updates);
                }
            });

        LeaveRequest::query()
            ->where('created_at', '<', $cutoff)
            ->where(fn ($query) => $query->whereNotNull('attachment_path')->orWhereNotNull('attachment_paths'))
            ->chunkById(200, function ($leaves) use ($disk): void {
                foreach ($leaves as $leave) {
                    $paths = is_array($leave->attachment_paths) && $leave->attachment_paths !== []
                        ? $leave->attachment_paths
                        : ($leave->attachment_path !== null ? [$leave->attachment_path] : []);
                    $allDeleted = true;

                    foreach ($paths as $path) {
                        if (! ($disk->delete($path) || ! $disk->exists($path))) {
                            $allDeleted = false;
                            $this->warn("Gagal menghapus lampiran pengajuan #{$leave->id}: {$path}");
                        }
                    }

                    if ($allDeleted) {
                        $leave->update(['attachment_path' => null, 'attachment_paths' => null]);
                    }
                }
            });

        AttendanceRequest::query()
            ->where('created_at', '<', $cutoff)
            ->where(fn ($query) => $query->whereNotNull('attachment_path')->orWhereNotNull('attachment_paths'))
            ->chunkById(200, function ($requests) use ($disk): void {
                foreach ($requests as $request) {
                    $paths = is_array($request->attachment_paths) && $request->attachment_paths !== []
                        ? $request->attachment_paths
                        : ($request->attachment_path !== null ? [$request->attachment_path] : []);
                    $allDeleted = true;

                    foreach ($paths as $path) {
                        if (! ($disk->delete($path) || ! $disk->exists($path))) {
                            $allDeleted = false;
                            $this->warn("Gagal menghapus lampiran pengajuan absensi #{$request->id}: {$path}");
                        }
                    }

                    if ($allDeleted) {
                        $request->update(['attachment_path' => null, 'attachment_paths' => null]);
                    }
                }
            });

        User::query()
            ->where('is_active', false)
            ->whereNotNull('deactivated_at')
            ->where('deactivated_at', '<', $cutoff)
            ->whereNotNull('reference_photo_url')
            ->chunkById(200, function ($inactiveUsers) use ($disk): void {
                foreach ($inactiveUsers as $user) {
                    $path = $user->reference_photo_url;
                    if ($path === null) {
                        continue;
                    }

                    $deleted = $disk->delete($path);
                    if ($deleted || ! $disk->exists($path)) {
                        $user->update(['reference_photo_url' => null]);
                    } else {
                        $this->warn("Gagal menghapus foto referensi user #{$user->id}: {$path}");
                    }
                }
            });

        $this->info('Retention cleanup completed.');

        return self::SUCCESS;
    }
}
