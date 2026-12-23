<?php

use App\Http\Controllers\Admin\EmployeeProfileController;
use App\Http\Controllers\Admin\ExportController;
use App\Http\Controllers\Admin\HrDashboardController;
use App\Http\Controllers\Admin\HrReviewController;
use App\Http\Controllers\Admin\HrSearchController;
use App\Http\Controllers\Admin\LeaveApprovalController;
use App\Http\Controllers\Admin\MasterData\ActivityCategoryController;
use App\Http\Controllers\Admin\MasterData\AuditLogController;
use App\Http\Controllers\Admin\MasterData\DivisionController;
use App\Http\Controllers\Admin\MasterData\ExportMappingController;
use App\Http\Controllers\Admin\MasterData\HolidayController;
use App\Http\Controllers\Admin\MasterData\LeaveBalanceAdminController;
use App\Http\Controllers\Admin\MasterData\LocationController;
use App\Http\Controllers\Admin\MasterData\ScheduleOverrideController;
use App\Http\Controllers\Admin\MasterData\ShiftController;
use App\Http\Controllers\Admin\MasterData\ShiftPatternController;
use App\Http\Controllers\Admin\MasterData\UserAdminController;
use App\Http\Controllers\Admin\MasterDataController;
use App\Http\Controllers\Attendance\AttendanceRequestController;
use App\Http\Controllers\Attendance\HistoryController;
use App\Http\Controllers\Attendance\OfficeAttendanceController;
use App\Http\Controllers\Attendance\SalesVisitController;
use App\Http\Controllers\Auth\ConsentController;
use App\Http\Controllers\Leave\GantiHariRequestController;
use App\Http\Controllers\Leave\LeaveController;
use App\Http\Controllers\Security\EvidenceController;
use App\Http\Controllers\Security\TokenController;
use App\Http\Responses\LoginResponse;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route(auth()->check() ? 'dashboard' : 'login'))->name('home');

Route::middleware(['auth', 'active', 'password.changed'])->group(function () {
    Route::get('consent', [ConsentController::class, 'show'])->name('consent.show');
    Route::post('consent/accept', [ConsentController::class, 'accept'])->name('consent.accept');
    Route::post('consent/decline', [ConsentController::class, 'decline'])->name('consent.decline');
});

Route::middleware(['auth', 'active', 'password.changed', 'consent'])->group(function () {
    Route::post('notifications/read-all', function (Request $request) {
        $request->user()?->unreadNotifications()->update(['read_at' => now('UTC')]);

        return $request->wantsJson()
            ? response()->json(['ok' => true])
            : back();
    })->middleware('throttle:60,1')->name('notifications.read-all');

    Route::post('notifications/{id}/read', function (Request $request, string $id) {
        /** @var User $user */
        $user = $request->user();
        $notification = $user->notifications()->whereKey($id)->firstOrFail();
        $notification->markAsRead();

        return ($request->expectsJson() || $request->wantsJson())
            ? response()->json(['ok' => true])
            : back();
    })->middleware('throttle:60,1')->name('notifications.read');

    Route::get('dashboard', function (Request $request) {
        /** @var User $user */
        $user = $request->user();

        return redirect()->to(LoginResponse::landingPath($request, $user));
    })->name('dashboard');

    Route::middleware('role:EMPLOYEE,HR_ADMIN')->group(function () {
        Route::get('attendance/office', [OfficeAttendanceController::class, 'index'])->name('attendance.office');
        Route::post('attendance/office/clock-in', [OfficeAttendanceController::class, 'clockIn'])->middleware('throttle:20,1')->name('attendance.office.clock-in');
        Route::post('attendance/office/clock-out', [OfficeAttendanceController::class, 'clockOut'])->middleware('throttle:20,1')->name('attendance.office.clock-out');
    });

    Route::middleware('role:EMPLOYEE,HR_ADMIN')->group(function () {
        Route::get('attendance/sales', fn () => redirect('/attendance/office?tab=kunjungan'))->name('attendance.sales');
        Route::get('attendance/sales/outlets', [SalesVisitController::class, 'searchOutlets'])->name('attendance.sales.outlets');
        Route::post('attendance/sales/noo', [SalesVisitController::class, 'storeNoo'])->name('attendance.sales.noo');
        Route::post('attendance/sales/visit-in', [SalesVisitController::class, 'visitIn'])->middleware('throttle:30,1')->name('attendance.sales.visit-in');
        Route::post('attendance/sales/{visit}/cancel', [SalesVisitController::class, 'cancelVisitIn'])->name('attendance.sales.cancel');
        Route::post('attendance/sales/{visit}/visit-out', [SalesVisitController::class, 'visitOut'])->middleware('throttle:30,1')->name('attendance.sales.visit-out');
    });

    Route::get('attendance/history', [HistoryController::class, 'index'])->name('attendance.history');

    Route::post('attendance-requests', [AttendanceRequestController::class, 'store'])->middleware('throttle:20,1')->name('attendance-requests.store');
    Route::post('attendance-requests/{attendanceRequest}/cancel', [AttendanceRequestController::class, 'cancel'])->name('attendance-requests.cancel');

    Route::get('leave', [LeaveController::class, 'index'])->name('leave.index');
    Route::post('leave', [LeaveController::class, 'store'])->middleware('throttle:20,1')->name('leave.store');
    Route::post('leave/{leaveRequest}/cancel', [LeaveController::class, 'cancelOwn'])->name('leave.cancel');
    Route::post('ganti-hari-requests', [GantiHariRequestController::class, 'store'])->middleware('throttle:20,1')->name('ganti-hari-requests.store');
    Route::post('ganti-hari-requests/{gantiHariRequest}/cancel', [GantiHariRequestController::class, 'cancel'])->name('ganti-hari-requests.cancel');

    Route::middleware('role:HR_ADMIN')->prefix('admin')->name('admin.')->group(function () {
        Route::get('dashboard', [HrDashboardController::class, 'index'])->name('dashboard');
        Route::get('rekap-harian', [HrDashboardController::class, 'recapIndex'])->name('daily-recap');
        Route::get('recap/detail', [HrDashboardController::class, 'recapDetail'])->name('recap.detail');
        Route::get('recap/visit-detail/{salesVisit}', [HrDashboardController::class, 'recapVisitDetail'])->name('recap.visit-detail');
        Route::get('search', HrSearchController::class)->middleware('throttle:60,1')->name('search');
        Route::get('absen-saya', [OfficeAttendanceController::class, 'adminIndex'])->name('absen-saya');
        Route::get('pengajuan-saya', [LeaveController::class, 'adminIndex'])->name('pengajuan-saya');
        Route::post('attendance/{attendanceLog}/review', [HrReviewController::class, 'reviewAttendance'])->name('attendance.review');
        Route::post('attendance/{attendanceLog}/correct', [HrReviewController::class, 'correctAttendanceStatus'])->name('attendance.correct');
        Route::post('visits/{salesVisit}/review', [HrReviewController::class, 'reviewVisit'])->name('visits.review');
        Route::post('visits/{salesVisit}/correct', [HrReviewController::class, 'correctVisitStatus'])->name('visits.correct');
        Route::post('visits/dismiss-watch', [HrReviewController::class, 'dismissWatch'])->name('visits.dismiss-watch');
        Route::post('visits/bulk-watch', [HrReviewController::class, 'bulkWatch'])->name('visits.bulk-watch');
        Route::post('visits/{salesVisit}/promote-place', [HrReviewController::class, 'promoteVisitPlace'])->name('visits.promote-place');
        Route::post('reviews/bulk-approve', [HrReviewController::class, 'bulkApprove'])->middleware('throttle:20,1')->name('reviews.bulk-approve');

        Route::get('exports/office-attendance', [ExportController::class, 'officeAttendance'])->middleware('throttle:exports')->name('exports.office-attendance');
        Route::get('exports/sales-visits', [ExportController::class, 'salesVisits'])->middleware('throttle:exports')->name('exports.sales-visits');

        Route::post('attendance-requests/{attendanceRequest}/approve', [AttendanceRequestController::class, 'approve'])->name('attendance-requests.approve');
        Route::post('attendance-requests/{attendanceRequest}/reject', [AttendanceRequestController::class, 'reject'])->name('attendance-requests.reject');
        Route::get('leaves', [LeaveApprovalController::class, 'index'])->name('leaves.index');
        Route::post('leaves/{leaveRequest}/approve', [LeaveApprovalController::class, 'approve'])->name('leaves.approve');
        Route::post('leaves/{leaveRequest}/reject', [LeaveApprovalController::class, 'reject'])->name('leaves.reject');
        Route::post('leaves/{leaveRequest}/partial-cancel', [LeaveApprovalController::class, 'partialCancel'])->name('leaves.partial-cancel');
        Route::post('ganti-hari-requests/{gantiHariRequest}/approve', [GantiHariRequestController::class, 'approve'])->name('ganti-hari-requests.approve');
        Route::post('ganti-hari-requests/{gantiHariRequest}/reject', [GantiHariRequestController::class, 'reject'])->name('ganti-hari-requests.reject');

        Route::get('employees', [EmployeeProfileController::class, 'index'])->name('employees.index');
        Route::get('employees/{user}', [EmployeeProfileController::class, 'show'])->name('employees.show');
        Route::post('divisions', [DivisionController::class, 'storeDivision'])->name('divisions.store');
        Route::patch('divisions/{division}', [DivisionController::class, 'updateDivision'])->name('divisions.update');
        Route::delete('divisions/{division}', [DivisionController::class, 'destroyDivision'])->name('divisions.destroy');
        Route::post('divisions/{division}/deactivate', [DivisionController::class, 'deactivateDivision'])->name('divisions.deactivate');
        Route::get('master-data', [MasterDataController::class, 'index'])->name('master-data');
        Route::post('consent/request', [UserAdminController::class, 'requestConsent'])
            ->middleware('throttle:10,1')
            ->name('consent.request');
        Route::post('users', [UserAdminController::class, 'storeUser'])
            ->middleware('throttle:10,1')
            ->name('users.store');
        Route::get('users/import-template', [UserAdminController::class, 'downloadUserImportTemplate'])->name('users.import-template');
        Route::get('users/import-guide', [UserAdminController::class, 'downloadUserImportGuide'])->name('users.import-guide');
        Route::post('users/import', [UserAdminController::class, 'importUsersExcel'])->middleware('throttle:10,1')->name('users.import');
        Route::patch('users/{user}', [UserAdminController::class, 'updateUser'])->name('users.update');
        Route::delete('users/{user}', [UserAdminController::class, 'destroyUser'])->name('users.destroy');
        Route::post('users/{user}/reset-password', [UserAdminController::class, 'resetPassword'])->middleware('throttle:10,1')->name('users.reset-password');
        Route::post('users/{user}/reset-password/approve', [UserAdminController::class, 'approveHrPasswordReset'])->middleware('throttle:10,1')->name('users.reset-password.approve');
        Route::post('users/{user}/unlock', [UserAdminController::class, 'unlockUser'])->name('users.unlock');
        Route::post('users/{user}/leave-balance', [LeaveBalanceAdminController::class, 'adjustLeaveBalance'])->name('users.leave-balance');
        Route::post('users/{user}/schedule-override', [ScheduleOverrideController::class, 'overrideSchedule'])->name('users.schedule-override');
        Route::post('users/{user}/schedule-override/cancel', [ScheduleOverrideController::class, 'cancelScheduleOverride'])->name('users.schedule-override.cancel');
        Route::post('users/{user}/schedule-override/extend-deadline', [ScheduleOverrideController::class, 'extendDeadline'])->name('users.schedule-override.extend-deadline');

        Route::post('holidays', [HolidayController::class, 'storeHoliday'])->name('holidays.store');
        Route::patch('holidays/{holiday}', [HolidayController::class, 'updateHoliday'])->name('holidays.update');
        Route::delete('holidays/{holiday}', [HolidayController::class, 'destroyHoliday'])->name('holidays.destroy');

        Route::get('locations/geocode-search', [LocationController::class, 'searchAddress'])->middleware('throttle:30,1')->name('locations.geocode-search');
        Route::post('locations', [LocationController::class, 'storeLocation'])->name('locations.store');
        Route::patch('locations/{location}', [LocationController::class, 'updateLocation'])->name('locations.update');
        Route::delete('locations/{location}', [LocationController::class, 'destroyLocation'])->name('locations.destroy');
        Route::get('locations/outlets/import-template', [LocationController::class, 'downloadOutletImportTemplate'])->name('locations.outlets.import-template');
        Route::get('locations/outlets/import-guide', [LocationController::class, 'downloadOutletImportGuide'])->name('locations.outlets.import-guide');
        Route::post('locations/outlets/import', [LocationController::class, 'importOutletsExcel'])->middleware('throttle:10,1')->name('locations.outlets.import');
        Route::post('locations/{location}/verify-noo', [LocationController::class, 'verifyNooOutlet'])->name('locations.verify-noo');
        Route::post('locations/{location}/deactivate', [LocationController::class, 'deactivateLocation'])->name('locations.deactivate');

        Route::post('shifts', [ShiftController::class, 'storeShift'])->name('shifts.store');
        Route::patch('shifts/{shift}', [ShiftController::class, 'updateShift'])->name('shifts.update');
        Route::delete('shifts/{shift}', [ShiftController::class, 'destroyShift'])->name('shifts.destroy');
        Route::post('shifts/{shift}/deactivate', [ShiftController::class, 'deactivateShift'])->name('shifts.deactivate');

        Route::post('shift-patterns', [ShiftPatternController::class, 'storeShiftPattern'])->name('shift-patterns.store');
        Route::patch('shift-patterns/{shiftPattern}', [ShiftPatternController::class, 'updateShiftPattern'])->name('shift-patterns.update');
        Route::delete('shift-patterns/{shiftPattern}', [ShiftPatternController::class, 'destroyShiftPattern'])->name('shift-patterns.destroy');
        Route::post('shift-patterns/{shiftPattern}/deactivate', [ShiftPatternController::class, 'deactivateShiftPattern'])->name('shift-patterns.deactivate');

        Route::post('activity-categories', [ActivityCategoryController::class, 'storeActivityCategory'])->name('activity-categories.store');
        Route::patch('activity-categories/{activityCategory}', [ActivityCategoryController::class, 'updateActivityCategory'])->name('activity-categories.update');
        Route::delete('activity-categories/{activityCategory}', [ActivityCategoryController::class, 'destroyActivityCategory'])->name('activity-categories.destroy');
        Route::post('activity-categories/{activityCategory}/deactivate', [ActivityCategoryController::class, 'deactivateActivityCategory'])->name('activity-categories.deactivate');

        Route::get('export-mapping', [ExportMappingController::class, 'exportMappingIndex'])->name('export-mapping.index');
        Route::patch('export-mapping/{exportMapping}', [ExportMappingController::class, 'updateExportMapping'])->name('export-mapping.update');
    });

    Route::get('admin/audit-logs', [AuditLogController::class, 'auditLogsIndex'])->name('admin.audit-logs.index');

    Route::post('api/tokens/gps', [TokenController::class, 'issueGps'])->middleware('throttle:30,1')->name('tokens.gps');
    Route::post('api/tokens/camera', [TokenController::class, 'issueCamera'])->middleware('throttle:30,1')->name('tokens.camera');
});

Route::middleware(['auth', 'active', 'password.changed', 'signed'])
    ->get('evidence/file', [EvidenceController::class, 'show'])
    ->name('evidence.show');

require __DIR__.'/settings.php';
