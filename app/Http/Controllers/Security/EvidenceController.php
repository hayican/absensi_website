<?php

namespace App\Http\Controllers\Security;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EvidenceController extends Controller
{
    public function show(Request $request): StreamedResponse
    {
        /** @var User $user */
        $user = $request->user();
        $path = (string) $request->query('path', '');

        $isEvidence = str_starts_with($path, 'evidence/');
        $isAttendanceRequest = str_starts_with($path, 'attendance-requests/');
        $isLeaveAttachment = str_starts_with($path, 'leave-attachments/');

        if ($path === '' || str_contains($path, '..') || (! $isEvidence && ! $isAttendanceRequest && ! $isLeaveAttachment)) {
            abort(404);
        }

        $segments = explode('/', $path);
        $ownerId = isset($segments[1]) && is_numeric($segments[1]) ? (int) $segments[1] : null;

        if ($ownerId === null) {
            abort(404);
        }

        if ($user->role !== UserRole::HR_ADMIN && $user->id !== $ownerId) {
            abort(403, 'Anda tidak berwenang mengakses berkas bukti ini.');
        }

        $disk = Storage::disk('local');

        if (! $disk->exists($path)) {
            abort(404);
        }

        $response = $disk->response($path, headers: [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);

        $isPdf = $disk->mimeType($path) === 'application/pdf'
            || strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'pdf';

        if ($isPdf) {
            $response->headers->set(
                'Content-Disposition',
                HeaderUtils::makeDisposition(
                    HeaderUtils::DISPOSITION_ATTACHMENT,
                    basename($path),
                    'lampiran.pdf',
                ),
            );
            $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");
        }

        return $response;
    }
}
