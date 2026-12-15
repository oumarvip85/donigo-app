<?php

use App\Http\Controllers\Api\Webhooks\OrangeSmsController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// Accusés de réception Orange SMS (URL secrète, déclarée à Orange via « Configure Callback »)
Route::post('v1/webhooks/orange/sms-dr/{token}', [OrangeSmsController::class, 'dr'])->middleware('throttle:300,1');
