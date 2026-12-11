<?php

use App\Http\Controllers\Api\Courier\CourierController as Cou;
use App\Http\Controllers\Api\Courier\SenderController as Snd;
use Illuminate\Support\Facades\Route;

// Préfixe /api/v1 — place de marché (D25–D30). Jetons porteurs ; livreur et expéditeur dérivés du compte.

Route::prefix('courier')->group(function () {
    Route::post('register', [Cou::class, 'register'])->middleware('throttle:5,1,marketplace:register');
    Route::post('auth/login', [Cou::class, 'login'])->middleware('throttle:20,1,marketplace:auth-login');
    Route::post('auth/forgot', [\App\Http\Controllers\Api\AuthController::class, 'forgot'])->middleware('throttle:5,1,marketplace:auth-forgot');
    Route::middleware('token:courier')->group(function () {
        Route::get('me', [Cou::class, 'show']);
        Route::post('logout', [Cou::class, 'logout']);
        Route::post('verify', [Cou::class, 'verify'])->middleware('throttle:10,1,marketplace:verify');
        Route::post('resend', [Cou::class, 'resend'])->middleware('throttle:5,1,marketplace:resend');
        Route::put('profile', [Cou::class, 'updateProfile']);
        Route::post('documents', [Cou::class, 'uploadDocument'])->middleware('throttle:20,1,marketplace:documents');
        Route::post('availability', [Cou::class, 'availability'])->middleware('throttle:30,1,marketplace:availability');
        Route::post('position', [Cou::class, 'position'])->middleware('throttle:120,1,marketplace:position');
        Route::get('offers', [Cou::class, 'offers'])->middleware('throttle:120,1,marketplace:offers');
        Route::post('offers/{id}', [Cou::class, 'respond'])->middleware('throttle:30,1,marketplace:offers-id');
        Route::get('missions', [Cou::class, 'missions']);
        Route::get('missions/{id}', [Cou::class, 'mission']);
        Route::post('missions/{id}/actions', [Cou::class, 'action'])->middleware('throttle:30,1,marketplace:missions-id-actions');
        Route::get('earnings', [Cou::class, 'earnings']);
        Route::get('notifications', [Cou::class, 'notifications']);
        Route::post('notifications/read', [Cou::class, 'readNotifications']);
    });
});

Route::prefix('sender')->middleware('token:sender')->group(function () {
    Route::get('config', [Snd::class, 'config']);
    Route::get('requests', [Snd::class, 'index'])->middleware('throttle:120,1,marketplace:requests');
    Route::post('requests', [Snd::class, 'store'])->middleware('throttle:20,1,marketplace:requests');
    Route::get('requests/{id}', [Snd::class, 'show'])->middleware('throttle:120,1,marketplace:requests-id');
    Route::post('requests/{id}/raise', [Snd::class, 'raise'])->middleware('throttle:20,1,marketplace:requests-id-raise');
    Route::post('requests/{id}/counters/{offer}/accept', [Snd::class, 'acceptCounter'])->middleware('throttle:20,1,marketplace:requests-id-counters-offer-accept');
    Route::post('requests/{id}/cancel', [Snd::class, 'cancel'])->middleware('throttle:20,1,marketplace:requests-id-cancel');
});
