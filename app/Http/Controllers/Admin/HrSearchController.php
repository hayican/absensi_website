<?php

namespace App\Http\Controllers\Admin;

use App\Enums\LocationType;
use App\Http\Controllers\Controller;
use App\Models\ActivityCategory;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\Location;
use App\Models\Shift;
use App\Models\ShiftPattern;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HrSearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $term = trim((string) ($validated['q'] ?? ''));

        if (mb_strlen($term) < 2) {
            return response()->json([
                'query' => $term,
                'results' => [
                    'users' => [],
                    'locations' => [],
                    'shifts' => [],
                    'holidays' => [],
                    'categories' => [],
                    'leaves' => [],
                ],
            ]);
        }

        $escapedTerm = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
        $like = '%'.$escapedTerm.'%';

        $users = User::query()
            ->where(function ($query) use ($like): void {
                $query->whereRaw("nik LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("name LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("email LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("organization LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("job_position LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("role LIKE ? ESCAPE '!'", [$like]);
            })
            ->orderBy('name')
            ->limit(5)
            ->get()
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'nik' => $user->nik,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->value,
                'organization' => $user->organization,
                'job_position' => $user->job_position,
                'is_active' => $user->is_active,
                'href' => '/admin/employees?search='.rawurlencode($user->nik),
            ])
            ->values();

        $locations = Location::query()
            ->withoutPlaceholders()
            ->where(function ($query) use ($like): void {
                $query->whereRaw("code LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("name LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("address LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("status LIKE ? ESCAPE '!'", [$like]);
            })
            ->orderBy('name')
            ->limit(5)
            ->get()
            ->map(fn (Location $location): array => [
                'id' => $location->id,
                'code' => $location->code,
                'name' => $location->name,
                'type' => $location->type->value,
                'status' => $location->status->value,
                'address' => $location->address,
                'href' => $location->type === LocationType::OFFICE
                    ? '/admin/master-data?tab=offices'
                    : '/admin/master-data?tab=outlets&q='.rawurlencode((string) ($location->code ?? $location->name)),
            ])
            ->values();

        $shifts = Shift::query()
            ->where(function ($query) use ($like): void {
                $query->whereRaw("code LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("name LIKE ? ESCAPE '!'", [$like]);
            })
            ->orderBy('code')
            ->limit(5)
            ->get()
            ->map(fn (Shift $shift): array => [
                'id' => $shift->id,
                'code' => $shift->code,
                'name' => $shift->name,
                'kind' => 'shift',
                'detail' => substr((string) $shift->start_time, 0, 5).' - '.substr((string) $shift->end_time, 0, 5),
                'is_active' => $shift->is_active,
                'href' => '/admin/master-data?tab=shifts',
            ])
            ->concat(
                ShiftPattern::query()
                    ->whereRaw("name LIKE ? ESCAPE '!'", [$like])
                    ->orderBy('name')
                    ->limit(5)
                    ->get()
                    ->map(fn (ShiftPattern $pattern): array => [
                        'id' => $pattern->id,
                        'code' => null,
                        'name' => $pattern->name,
                        'kind' => 'pattern',
                        'detail' => 'Pola jadwal',
                        'is_active' => $pattern->is_active,
                        'href' => '/admin/master-data?tab=shifts',
                    ])
            )
            ->take(5)
            ->values();

        $holidays = Holiday::query()
            ->where(function ($query) use ($like): void {
                $query->whereRaw("description LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("holiday_date LIKE ? ESCAPE '!'", [$like]);
            })
            ->orderByDesc('holiday_date')
            ->limit(5)
            ->get()
            ->map(fn (Holiday $holiday): array => [
                'id' => $holiday->id,
                'holiday_date' => $holiday->holiday_date->toDateString(),
                'description' => $holiday->description,
                'holiday_type' => $holiday->holiday_type->value,
                'href' => '/admin/master-data?tab=holidays',
            ])
            ->values();

        $categories = ActivityCategory::query()
            ->whereRaw("name LIKE ? ESCAPE '!'", [$like])
            ->orderBy('name')
            ->limit(5)
            ->get()
            ->map(fn (ActivityCategory $category): array => [
                'id' => $category->id,
                'name' => $category->name,
                'is_active' => $category->is_active,
                'href' => '/admin/master-data?tab=categories',
            ])
            ->values();

        $leaves = LeaveRequest::query()
            ->with('user:id,nik,name')
            ->where(function ($query) use ($like): void {
                $query->whereRaw("type LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("reason LIKE ? ESCAPE '!'", [$like])
                    ->orWhereHas('user', fn ($user) => $user
                        ->whereRaw("name LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("nik LIKE ? ESCAPE '!'", [$like]));
            })
            ->latest('id')
            ->limit(5)
            ->get()
            ->map(fn (LeaveRequest $leave): array => [
                'id' => $leave->id,
                'type' => $leave->type->value,
                'status' => $leave->status->value,
                'user_name' => $leave->user->name,
                'user_nik' => $leave->user->nik,
                'start_date' => $leave->start_date->toDateString(),
                'end_date' => $leave->end_date->toDateString(),
                'href' => '/admin/leaves',
            ])
            ->values();

        return response()->json([
            'query' => $term,
            'results' => [
                'users' => $users,
                'locations' => $locations,
                'shifts' => $shifts,
                'holidays' => $holidays,
                'categories' => $categories,
                'leaves' => $leaves,
            ],
        ]);
    }
}
