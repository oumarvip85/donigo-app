<?php

use App\Http\Controllers\Api\Tenant\ApplicationController as App_;
use App\Http\Controllers\Api\Tenant\AuthController as TAuth;
use Illuminate\Support\Facades\Route;

// Préfixe /api/v1 — tableau de bord des entreprises de livraison (D). Tenant dérivé de la session uniquement.

Route::post('auth/tenant/login', [TAuth::class, 'login'])->middleware('throttle:30,1,tenant:auth-tenant-login');
Route::post('auth/tenant/select', [TAuth::class, 'select'])->middleware('throttle:30,1,tenant:auth-tenant-select');

// W06 / S26 — candidature en ligne d'une entreprise de livraison (espace privé du demandeur, sans accès D)
Route::post('auth/partner/register', [App_::class, 'register'])->middleware('throttle:5,1,tenant:auth-partner-register');
Route::prefix('partner-application')->middleware('throttle:60,1,tenant:partner-application')->group(function () {
    Route::get('/', [App_::class, 'show']);
    Route::put('/', [App_::class, 'update']);
    Route::post('verify', [App_::class, 'verify'])->middleware('throttle:10,1,tenant:verify');
    Route::post('resend', [App_::class, 'resend'])->middleware('throttle:5,1,tenant:resend');
    Route::post('documents', [App_::class, 'uploadDocument']);
    Route::get('documents/{document}', [App_::class, 'downloadDocument']);
    Route::delete('documents/{document}', [App_::class, 'deleteDocument']);
    Route::post('submit', [App_::class, 'submit']);
    Route::post('logout', [App_::class, 'logout']);
});

Route::middleware('tenant')->prefix('tenant')->group(base_path('routes/tenant-core.php'));
