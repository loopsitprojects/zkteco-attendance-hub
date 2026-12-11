<?php

use App\Http\Controllers\Api\AttendanceApiController;
use App\Http\Controllers\Api\WriteApiController;
use Illuminate\Support\Facades\Route;

Route::middleware('api.token')->group(function () {
    Route::get('/employees', [AttendanceApiController::class, 'employees']);
    Route::get('/attendance', [AttendanceApiController::class, 'attendance']);
    Route::get('/attendance/summary', [AttendanceApiController::class, 'summary']);
});

// Changing data needs a token with write access
Route::middleware(['api.token:write', 'throttle:60,1'])->group(function () {
    Route::post('/employees', [WriteApiController::class, 'saveEmployee']);
    Route::delete('/employees/{userId}', [WriteApiController::class, 'deleteEmployee'])->where('userId', '[0-9A-Za-z_-]{1,24}');
    Route::put('/attendance/day', [WriteApiController::class, 'editDay']);
    Route::get('/webhooks', [WriteApiController::class, 'webhooks']);
    Route::patch('/webhooks/{webhook}', [WriteApiController::class, 'setWebhookActive'])->whereNumber('webhook');
});
