<?php

use App\Http\Controllers\Api\AttendanceApiController;
use Illuminate\Support\Facades\Route;

Route::middleware('api.token')->group(function () {
    Route::get('/employees', [AttendanceApiController::class, 'employees']);
    Route::get('/attendance', [AttendanceApiController::class, 'attendance']);
    Route::get('/attendance/summary', [AttendanceApiController::class, 'summary']);
});
