<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\Tenant\AuthController as TAuth;
use Illuminate\Support\Facades\Route;

// Préfixe /api/v1/mobile — application mobile Entreprise : jeton porteur (sans session ni cookie).

Route::post('auth/tenant/token', [TAuth::class, 'tokenLogin'])->middleware('throttle:20,1,mobile:auth-tenant-token');
Route::post('auth/tenant/token/select', [TAuth::class, 'tokenSelect'])->middleware('throttle:20,1,mobile:auth-tenant-select');
Route::post('auth/tenant/forgot', [AuthController::class, 'forgot'])->middleware('throttle:5,1,mobile:auth-forgot');
Route::middleware(['tenant', 'appgate:entreprise'])->prefix('tenant')->group(function () {
    Route::post('token/refresh', [TAuth::class, 'tokenRefresh'])->middleware('throttle:30,1,mobile:auth-refresh');
    Route::post('devices', [\App\Http\Controllers\Api\DeviceController::class, 'store'])->defaults('app', 'company')->middleware('throttle:20,1,mobile:devices');
    Route::delete('devices', [\App\Http\Controllers\Api\DeviceController::class, 'destroy'])->defaults('app', 'company');
    require base_path('routes/tenant-core.php');
});
