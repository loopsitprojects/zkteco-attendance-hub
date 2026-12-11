<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\ActivityController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AttendanceEditController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\LiveController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'login']);
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

    // Everyone signed in can view and export.
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/attendance', [AttendanceController::class, 'index'])->name('attendance');
    Route::get('/attendance/data', [AttendanceController::class, 'data'])->name('attendance.data');
    Route::get('/attendance/export', [AttendanceController::class, 'export'])->name('attendance.export');
    Route::get('/reports', [ReportController::class, 'index'])->name('reports');
    Route::get('/reports/export', [ReportController::class, 'export'])->name('reports.export');
    Route::get('/live/feed', [LiveController::class, 'feed'])->name('live.feed');
    Route::get('/employees', [EmployeeController::class, 'index'])->name('employees');
    Route::get('/device', [DeviceController::class, 'index'])->name('device');
    Route::get('/device/status', [DeviceController::class, 'status'])->name('device.status');
    Route::get('/account', [AccountController::class, 'edit'])->name('account');
    Route::put('/account/password', [AccountController::class, 'updatePassword'])->name('account.password');

    // Only administrators can change the terminal, settings or logins.
    Route::middleware('admin')->group(function () {
        Route::post('/device/sync', [DeviceController::class, 'sync'])->name('device.sync');
        Route::post('/device/time', [DeviceController::class, 'syncTime'])->name('device.time');
        Route::post('/device/voice', [DeviceController::class, 'testVoice'])->name('device.voice');
        Route::post('/device/restart', [DeviceController::class, 'restart'])->name('device.restart');
        Route::post('/employees', [EmployeeController::class, 'save'])->name('employees.save');
        Route::delete('/employees', [EmployeeController::class, 'destroy'])->name('employees.destroy');
        Route::post('/reports/push', [ReportController::class, 'push'])->name('reports.push');

        Route::get('/attendance/day', [AttendanceEditController::class, 'show'])->name('attendance.day');
        Route::put('/attendance/day', [AttendanceEditController::class, 'update'])->name('attendance.day.update');

        Route::get('/activity', [ActivityController::class, 'index'])->name('activity');
        Route::get('/activity/export', [ActivityController::class, 'export'])->name('activity.export');

        Route::get('/settings', [SettingsController::class, 'edit'])->name('settings');
        Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
        Route::post('/settings/test', [SettingsController::class, 'test'])->name('settings.test');
        Route::post('/settings/day-start', [SettingsController::class, 'dayStart'])->name('settings.day-start');

        Route::get('/webhooks', [WebhookController::class, 'index'])->name('webhooks');
        Route::post('/webhooks', [WebhookController::class, 'store'])->name('webhooks.store');
        Route::put('/webhooks/{webhook}', [WebhookController::class, 'update'])->name('webhooks.update');
        Route::post('/webhooks/{webhook}/test', [WebhookController::class, 'test'])->name('webhooks.test');
        Route::delete('/webhooks/{webhook}', [WebhookController::class, 'destroy'])->name('webhooks.destroy');
        Route::post('/webhooks/tokens', [WebhookController::class, 'storeToken'])->name('webhooks.tokens.store');
        Route::delete('/webhooks/tokens/{token}', [WebhookController::class, 'destroyToken'])->name('webhooks.tokens.destroy');
        Route::patch('/webhooks/tokens/{token}', [WebhookController::class, 'updateToken'])->name('webhooks.tokens.update');

        Route::get('/users', [UserController::class, 'index'])->name('users');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
    });
});
