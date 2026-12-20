<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\Courier\CourierController as Cou;
use App\Http\Controllers\Api\Courier\SenderAccountController as Acc;
use App\Http\Controllers\Api\Courier\SenderController as Snd;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\GeoController as Geo;
use App\Http\Controllers\Api\PushAckController;
use App\Http\Controllers\Api\VehicleTypeController;
use Illuminate\Support\Facades\Route;

// Préfixe /api/v1 — place de marché (D25–D30). Jetons porteurs ; livreur et expéditeur dérivés du compte.

// D51 : catalogue public des véhicules (libellés, images) défini par le super administrateur
Route::get('vehicle-types', [VehicleTypeController::class, 'index'])->middleware('throttle:120,1,marketplace:vehicle-types');
Route::get('vehicle-types/{code}/image', [VehicleTypeController::class, 'image'])->where('code', '[a-z][a-z0-9_]{0,29}')->middleware('throttle:300,1,marketplace:vehicle-image');

// configuration publique des applications (fonctions activées par le super administrateur)
Route::get('app-config/{app}', [\App\Http\Controllers\Api\AppConfigController::class, 'show'])->whereIn('app', array_keys(\App\Support\AppConfig::APPS))->middleware('throttle:120,1,marketplace:app-config');

// suivi du destinataire par lien secret (sans compte) : statut, temps restant, code de remise ; jamais de coordonnées GPS
Route::get('suivi/{token}', [\App\Http\Controllers\Api\PublicTrackingController::class, 'show'])->where('token', '[A-Za-z0-9]{32}')->middleware('throttle:60,1,marketplace:suivi');

// accusé de sonnerie du téléphone livreur (application fermée : pas de session, clé signée propre à chaque envoi)
Route::post('push/ack', [PushAckController::class, 'store'])->middleware('throttle:240,1,marketplace:push-ack');

Route::prefix('courier')->group(function () {
    Route::post('register', [Cou::class, 'register'])->middleware('throttle:5,1,marketplace:register');
    Route::post('auth/login', [Cou::class, 'login'])->middleware('throttle:20,1,marketplace:auth-login');
    Route::post('auth/forgot', [AuthController::class, 'forgot'])->middleware('throttle:5,1,marketplace:auth-forgot');
    Route::middleware(['token:courier', 'appgate:livreur'])->group(function () {
        Route::get('me', [Cou::class, 'show']);
        Route::get('geo/config', [Geo::class, 'config']);
        Route::get('geo/suggest', [Geo::class, 'suggest'])->middleware('throttle:90,1,marketplace:c-geo');
        Route::get('geo/place', [Geo::class, 'place'])->middleware('throttle:60,1,marketplace:c-geo-place');
        Route::get('geo/reverse', [Geo::class, 'reverse'])->middleware('throttle:60,1,marketplace:c-geo-rev');
        Route::get('geo/route', [Geo::class, 'route'])->middleware('throttle:30,1,marketplace:c-geo-route');
        Route::post('logout', [Cou::class, 'logout']);
        Route::post('diagnostics', [Cou::class, 'diagnostic'])->middleware('throttle:10,1,marketplace:c-diag');
        Route::post('verify', [Cou::class, 'verify'])->middleware('throttle:10,1,marketplace:verify');
        Route::post('resend', [Cou::class, 'resend'])->middleware('throttle:5,1,marketplace:resend');
        Route::put('profile', [Cou::class, 'updateProfile']);
        Route::put('city', [\App\Http\Controllers\Api\CityController::class, 'update'])->middleware('throttle:10,1,marketplace:c-city');
        Route::post('documents', [Cou::class, 'uploadDocument'])->middleware('throttle:20,1,marketplace:documents');
        Route::post('availability', [Cou::class, 'availability'])->middleware('throttle:30,1,marketplace:availability');
        Route::post('dispatch-preferences', [Cou::class, 'dispatchPreferences'])->middleware('throttle:30,1,marketplace:dispatch-prefs');
        Route::post('push-test', [Cou::class, 'pushTest'])->middleware('throttle:3,10,marketplace:push-test');
        Route::post('push-opened', [Cou::class, 'pushOpened'])->middleware('throttle:60,1,marketplace:push-opened');
        Route::post('requests-preference', [Cou::class, 'requestsPreference'])->middleware('throttle:20,1,marketplace:requests-pref');
        Route::post('invitations/{id}', [Cou::class, 'respondInvitation'])->middleware('throttle:20,1,marketplace:c-invitations');
        Route::post('company/leave', [Cou::class, 'leaveCompany'])->middleware('throttle:5,1,marketplace:c-leave');
        Route::post('position', [Cou::class, 'position'])->middleware('throttle:120,1,marketplace:position');
        Route::get('offers', [Cou::class, 'offers'])->middleware('throttle:120,1,marketplace:offers');
        Route::post('offers/{id}', [Cou::class, 'respond'])->middleware('throttle:30,1,marketplace:offers-id');
        Route::get('missions', [Cou::class, 'missions']);
        Route::get('missions/{id}', [Cou::class, 'mission']);
        Route::post('missions/{id}/actions', [Cou::class, 'action'])->middleware('throttle:30,1,marketplace:missions-id-actions');
        Route::get('missions/{id}/tracking', [Cou::class, 'tracking'])->middleware('throttle:120,1,marketplace:c-tracking');
        Route::post('missions/{id}/tracking', [Cou::class, 'trackingPosition'])->middleware('throttle:240,1,marketplace:c-tracking-pos');
        Route::post('missions/{id}/tracking/route', [Cou::class, 'trackingRoute'])->middleware('throttle:60,1,marketplace:c-tracking-route');
        Route::post('missions/{id}/station-fare', [Cou::class, 'stationFare'])->middleware('throttle:10,1,marketplace:c-station-fare');
        Route::post('missions/{id}/return-price', [Cou::class, 'returnPrice'])->middleware(['feature:return_now', 'throttle:10,1,marketplace:c-return-price']);
        Route::get('groups/{id}', [Cou::class, 'group'])->middleware('throttle:120,1,marketplace:c-group');
        Route::post('groups/{id}/order', [Cou::class, 'groupOrder'])->middleware('throttle:30,1,marketplace:c-group-order');
        Route::post('groups/{id}/actions', [Cou::class, 'groupAction'])->middleware('throttle:30,1,marketplace:c-group-actions');
        // article payé à la livraison : sommes à remettre aux vendeurs
        Route::get('articles', [Cou::class, 'articles']);
        Route::post('missions/{id}/article-handed', [Cou::class, 'articleHanded'])->middleware('throttle:20,1,marketplace:c-article');
        Route::get('active-mission', [Cou::class, 'activeMission'])->middleware('throttle:120,1,marketplace:c-active');
        Route::get('earnings', [Cou::class, 'earnings']);
        Route::get('notifications', [Cou::class, 'notifications']);
        Route::post('notifications/read', [Cou::class, 'readNotifications']);
        Route::post('devices', [DeviceController::class, 'store'])->defaults('app', 'courier')->middleware('throttle:20,1,marketplace:c-devices');
        Route::delete('devices', [DeviceController::class, 'destroy'])->defaults('app', 'courier');
        Route::get('missions/{id}/messages', [Cou::class, 'messages'])->middleware('throttle:120,1,marketplace:c-messages');
        Route::post('missions/{id}/messages', [Cou::class, 'sendMessage'])->middleware(['feature:chat', 'throttle:30,1,marketplace:c-messages-send']);
        Route::get('missions/{id}/messages/{msg}/attachment', [Cou::class, 'messageAttachment']);
    });
});

Route::prefix('sender')->middleware(['token:sender', 'appgate:expediteur'])->group(function () {
    Route::get('config', [Snd::class, 'config']);
    Route::get('geo/config', [Geo::class, 'config']);
    Route::get('geo/suggest', [Geo::class, 'suggest'])->middleware('throttle:90,1,marketplace:s-geo');
    Route::get('geo/place', [Geo::class, 'place'])->middleware('throttle:60,1,marketplace:s-geo-place');
    Route::get('geo/reverse', [Geo::class, 'reverse'])->middleware('throttle:60,1,marketplace:s-geo-rev');
    Route::get('geo/route', [Geo::class, 'route'])->middleware('throttle:30,1,marketplace:s-geo-route');
    Route::get('quote', [Snd::class, 'quote'])->middleware('throttle:60,1,marketplace:s-quote');
    Route::get('requests', [Snd::class, 'index'])->middleware('throttle:120,1,marketplace:requests');
    Route::post('groups', [Snd::class, 'storeGroup'])->middleware(['feature:group', 'throttle:10,1,marketplace:groups']);
    Route::get('groups/{id}', [Snd::class, 'showGroup'])->middleware('throttle:120,1,marketplace:groups-id');
    Route::post('groups/{id}/raise', [Snd::class, 'raiseGroup'])->middleware(['feature:raise_price', 'throttle:20,1,marketplace:groups-raise']);
    Route::post('groups/{id}/cancel', [Snd::class, 'cancelGroup'])->middleware('throttle:10,1,marketplace:groups-cancel');
    Route::post('groups/{id}/counters/{offer}/{decision}', [Snd::class, 'groupCounter'])->whereIn('decision', ['accept', 'reject'])->middleware('throttle:20,1,marketplace:groups-counter');
    Route::post('requests', [Snd::class, 'store'])->middleware('throttle:20,1,marketplace:requests');
    Route::get('requests/{id}', [Snd::class, 'show'])->middleware('throttle:120,1,marketplace:requests-id');
    Route::post('requests/{id}/share', [Snd::class, 'share'])->middleware('throttle:20,1,marketplace:s-share');
    Route::delete('requests/{id}/share', [Snd::class, 'unshare'])->middleware('throttle:20,1,marketplace:s-share');
    Route::get('requests/{id}/tracking', [Snd::class, 'tracking'])->middleware('throttle:240,1,marketplace:s-tracking');
    Route::post('requests/{id}/raise', [Snd::class, 'raise'])->middleware(['feature:raise_price', 'throttle:20,1,marketplace:requests-id-raise']);
    Route::post('requests/{id}/counters/{offer}/accept', [Snd::class, 'acceptCounter'])->middleware('throttle:20,1,marketplace:requests-id-counters-offer-accept');
    Route::post('requests/{id}/counters/{offer}/reject', [Snd::class, 'rejectCounter'])->middleware('throttle:60,1,marketplace:requests-id-counters-offer-reject');
    Route::post('requests/{id}/cancel', [Snd::class, 'cancel'])->middleware('throttle:20,1,marketplace:requests-id-cancel');
    Route::get('requests/{id}/messages', [Snd::class, 'messages'])->middleware('throttle:120,1,marketplace:s-messages');
    Route::post('requests/{id}/messages', [Snd::class, 'sendMessage'])->middleware(['feature:chat', 'throttle:30,1,marketplace:s-messages-send']);
    Route::get('requests/{id}/messages/{msg}/attachment', [Snd::class, 'messageAttachment']);
    Route::post('requests/{id}/station-picked-up', [Snd::class, 'stationPickedUp'])->middleware('throttle:10,1,marketplace:s-station-picked');
    Route::post('requests/{id}/article-received', [Snd::class, 'articleReceived'])->middleware('throttle:10,1,marketplace:s-article');
    Route::get('stations', [Snd::class, 'stations'])->middleware(['feature:station', 'throttle:60,1,marketplace:s-stations']);
    Route::post('requests/{id}/station-fare/{decision}', [Snd::class, 'stationFare'])->whereIn('decision', ['accept', 'reject'])->middleware('throttle:20,1,marketplace:s-station-fare');
    Route::get('requests/{id}/proofs/{proof}', [Snd::class, 'proof']);
    Route::post('requests/{id}/review', [Snd::class, 'review'])->middleware(['feature:reviews', 'throttle:10,1,marketplace:s-review']);
    Route::get('requests/{id}/receipt', [Snd::class, 'receipt'])->middleware('throttle:20,1,marketplace:s-receipt');
    Route::post('requests/{id}/attempt', [Snd::class, 'attempt'])->middleware('throttle:10,1,marketplace:s-attempt');
    Route::post('requests/{id}/return-price/{decision}', [Snd::class, 'returnPrice'])->whereIn('decision', ['accept', 'reject'])->middleware('throttle:10,1,marketplace:s-return-price');

    Route::get('addresses', [Acc::class, 'addresses']);
    Route::post('addresses', [Acc::class, 'saveAddress'])->middleware('throttle:30,1,marketplace:s-addr');
    Route::put('addresses/{id}', [Acc::class, 'saveAddress'])->middleware('throttle:30,1,marketplace:s-addr');
    Route::delete('addresses/{id}', [Acc::class, 'deleteAddress']);
    Route::get('recipients', [Acc::class, 'recipients']);
    Route::post('recipients', [Acc::class, 'saveRecipient'])->middleware('throttle:30,1,marketplace:s-rcp');
    Route::put('recipients/{id}', [Acc::class, 'saveRecipient'])->middleware('throttle:30,1,marketplace:s-rcp');
    Route::delete('recipients/{id}', [Acc::class, 'deleteRecipient']);
    Route::get('claims', [Acc::class, 'claims']);
    Route::post('claims', [Acc::class, 'openClaim'])->middleware(['feature:claims', 'throttle:10,1,marketplace:s-claim']);
    Route::get('claims/{id}', [Acc::class, 'claim']);
    Route::post('claims/{id}/info', [Acc::class, 'addClaimInfo'])->middleware('throttle:10,1,marketplace:s-claim-info');
    Route::get('tickets', [Acc::class, 'tickets']);
    Route::post('tickets', [Acc::class, 'openTicket'])->middleware(['feature:support', 'throttle:10,1,marketplace:s-ticket']);
    Route::get('tickets/{id}', [Acc::class, 'ticket']);
    Route::post('tickets/{id}/reply', [Acc::class, 'replyTicket'])->middleware('throttle:20,1,marketplace:s-ticket-reply');
    Route::post('tickets/{id}/close', [Acc::class, 'closeTicket']);
    Route::get('files/{kind}/{id}/{index}', [Acc::class, 'attachment'])->whereIn('kind', ['claim', 'ticket'])->whereNumber('index');
    Route::get('notifications', [Acc::class, 'notifications']);
    Route::post('notifications/read', [Acc::class, 'readNotifications']);
    Route::post('devices', [DeviceController::class, 'store'])->defaults('app', 'sender')->middleware('throttle:20,1,marketplace:s-devices');
    Route::delete('devices', [DeviceController::class, 'destroy'])->defaults('app', 'sender');
    Route::delete('notifications/{id}', [Acc::class, 'deleteNotification'])->whereNumber('id');
    Route::get('profile', [Acc::class, 'profile']);
    Route::put('profile', [Acc::class, 'updateProfile'])->middleware('throttle:10,1,marketplace:s-profile');
    Route::put('preferences', [Acc::class, 'updatePreferences']);
    Route::put('city', [\App\Http\Controllers\Api\CityController::class, 'update'])->middleware('throttle:10,1,marketplace:s-city');
    Route::post('password', [Acc::class, 'changePassword'])->middleware('throttle:5,1,marketplace:s-password');
    Route::post('account/delete', [Acc::class, 'deleteAccount'])->middleware('throttle:3,1,marketplace:s-delete');
});
