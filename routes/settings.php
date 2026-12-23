<?php

use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'active', 'password.changed', 'consent'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/contact', [ProfileController::class, 'updateContact'])
        ->middleware('throttle:current-password')
        ->name('profile.contact.update');

    Route::inertia('settings/appearance', 'settings/Appearance')->name('appearance.edit');
});

Route::middleware(['auth', 'active'])->group(function () {
    Route::get('change-password', [SecurityController::class, 'editForce'])->name('password.force.edit');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware('password.changed')
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:current-password')
        ->name('user-password.update');
});
