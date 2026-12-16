<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\Platform\ConfigController as Cfg;
use App\Http\Controllers\Api\Platform\FinanceController as Fin;
use App\Http\Controllers\Api\Platform\NetworkController as Net;
use App\Http\Controllers\Api\Platform\PartnerController as Prt;
use App\Http\Controllers\Api\Platform\SupportController as Sup;
use Illuminate\Support\Facades\Route;

// Préfixe /api/v1, middleware web (session, CSRF) + idempotence.

Route::get('auth/csrf', [AuthController::class, 'csrf']);
Route::post('auth/platform/login', [AuthController::class, 'login'])->middleware('throttle:30,1,platform:auth-platform-login');
Route::post('auth/platform/mfa', [AuthController::class, 'verifyMfa'])->middleware('throttle:30,1,platform:auth-platform-mfa');
Route::post('auth/password/forgot', [AuthController::class, 'forgot'])->middleware('throttle:10,1,platform:auth-password-forgot');
Route::post('auth/password/reset', [AuthController::class, 'reset'])->middleware('throttle:10,1,platform:auth-password-reset');
Route::get('invitations/{token}', [AuthController::class, 'invitation'])->middleware('throttle:30,1,platform:invitations-token');
Route::post('invitations/{token}/accept', [AuthController::class, 'acceptInvitation'])->middleware('throttle:10,1,platform:invitations-token-accept');
Route::post('setup/owner', [AuthController::class, 'setupOwner'])->middleware('throttle:5,1,platform:setup-owner')->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class);

Route::middleware('platform')->prefix('platform')->group(function () {
    Route::get('me', [AuthController::class, 'show']);
    Route::post('logout', [AuthController::class, 'logout']);
    Route::get('notifications', [Net::class, 'notifications']);
    Route::post('notifications/read', [Net::class, 'readNotifications']);
    Route::get('search', [Net::class, 'search']);

    // D51 : véhicules et prix minimum — super administrateur uniquement
    Route::middleware('owner')->prefix('catalog')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\Platform\CatalogController::class, 'index']);
        Route::post('vehicles', [\App\Http\Controllers\Api\Platform\CatalogController::class, 'storeVehicle']);
        Route::post('vehicles/{vehicle}', [\App\Http\Controllers\Api\Platform\CatalogController::class, 'updateVehicle']);
        Route::delete('vehicles/{vehicle}', [\App\Http\Controllers\Api\Platform\CatalogController::class, 'destroyVehicle']);
        Route::post('min-prices', [\App\Http\Controllers\Api\Platform\CatalogController::class, 'storeRule']);
        Route::put('min-prices/{rule}', [\App\Http\Controllers\Api\Platform\CatalogController::class, 'updateRule']);
        Route::delete('min-prices/{rule}', [\App\Http\Controllers\Api\Platform\CatalogController::class, 'destroyRule']);
    });

    Route::get('dashboard', [Net::class, 'dashboard'])->middleware('perm:dashboard.read');
    Route::get('dashboard/export', [Net::class, 'dashboardCsv'])->middleware('perm:dashboard.read');

    // Partenaires
    Route::get('partners', [Prt::class, 'index'])->middleware('perm:partners.read');
    Route::post('partners', [Prt::class, 'store'])->middleware('perm:partners.create');
    Route::get('partners/{company}', [Prt::class, 'show'])->middleware('perm:partners.read');
    Route::put('partners/{company}', [Prt::class, 'update'])->middleware('perm:partners.create');
    Route::post('partners/{company}/documents', [Prt::class, 'uploadDocument'])->middleware('perm:partners.create');
    Route::delete('partners/{company}/documents/{document}', [Prt::class, 'deleteDocument'])->middleware('perm:partners.create');
    Route::get('partners/{company}/documents/{document}', [Prt::class, 'downloadDocument'])->middleware('perm:partners.documents');
    Route::post('partners/{company}/submit', [Prt::class, 'submit'])->middleware('perm:partners.create');
    Route::post('partners/{company}/decision', [Prt::class, 'decide'])->middleware('perm:partners.approve');
    Route::post('partners/{company}/invite', [Prt::class, 'invite'])->middleware('perm:partners.invite');
    Route::post('partners/{company}/suspend', [Prt::class, 'suspend'])->middleware('perm:partners.suspend');
    Route::post('partners/{company}/reactivate', [Prt::class, 'reactivate'])->middleware('perm:partners.suspend');

    // Réseau
    Route::get('couriers', [Net::class, 'couriers'])->middleware('perm:couriers.read');
    Route::post('couriers/{courier}/restriction', [Net::class, 'restrictCourier'])->middleware('perm:couriers.restrict');
    Route::get('couriers/{courier}', [\App\Http\Controllers\Api\Platform\CourierController::class, 'show'])->middleware('perm:couriers.read');
    Route::get('couriers/{courier}/documents/{doc}', [\App\Http\Controllers\Api\Platform\CourierController::class, 'document'])->middleware('perm:couriers.verify');
    Route::post('couriers/{courier}/documents/{doc}/review', [\App\Http\Controllers\Api\Platform\CourierController::class, 'review'])->middleware('perm:couriers.verify');
    Route::post('couriers/{courier}/decision', [\App\Http\Controllers\Api\Platform\CourierController::class, 'decide'])->middleware('perm:couriers.verify');
    Route::post('couriers/{courier}/suspension', [\App\Http\Controllers\Api\Platform\CourierController::class, 'suspend'])->middleware('perm:couriers.suspend');
    Route::get('shippers', [Net::class, 'shippers'])->middleware('perm:shippers.read');
    Route::post('shippers/{type}/{id}/suspension', [Net::class, 'suspendShipper'])->middleware('perm:shippers.suspend');
    Route::get('shipments', [Net::class, 'shipments'])->middleware('perm:shipments.read');
    Route::get('shipments/{shipment}', [Net::class, 'showShipment'])->middleware('perm:shipments.read');

    // Finance
    Route::get('plans', [Fin::class, 'plans'])->middleware('perm:plans.read');
    Route::post('plans', [Fin::class, 'savePlan'])->middleware('perm:plans.update');
    Route::get('plans/{plan}', [Fin::class, 'showPlan'])->middleware('perm:plans.read');
    Route::put('plans/{plan}', [Fin::class, 'savePlan'])->middleware('perm:plans.update');
    Route::post('plans/{plan}/archive', [Fin::class, 'archivePlan'])->middleware('perm:plans.update');
    Route::get('invoices', [Fin::class, 'invoices'])->middleware('perm:invoices.read');
    Route::get('payouts', [Fin::class, 'payouts'])->middleware('perm:payouts.read');
    Route::post('payouts', [Fin::class, 'preparePayout'])->middleware('perm:payouts.prepare');
    Route::get('payouts/{batch}', [Fin::class, 'showPayout'])->middleware('perm:payouts.read');
    Route::get('payouts/{batch}/export', [Fin::class, 'payoutCsv'])->middleware('perm:payouts.read');
    Route::post('payouts/{batch}/approve', [Fin::class, 'approvePayout'])->middleware('perm:payouts.approve');
    Route::post('payouts/{batch}/cancel', [Fin::class, 'cancelPayout'])->middleware('perm:payouts.approve');
    Route::post('payouts/{batch}/confirm', [Fin::class, 'confirmPayout'])->middleware('perm:payouts.confirm');
    Route::get('reconciliation', [Fin::class, 'reconciliation'])->middleware('perm:reconciliation.read');
    Route::get('reconciliation/{record}', [Fin::class, 'showReconciliation'])->middleware('perm:reconciliation.read');
    Route::post('reconciliation/{record}/reconcile', [Fin::class, 'reconcile'])->middleware('perm:reconciliation.reconcile');
    Route::post('reconciliation/{record}/flag', [Fin::class, 'flag'])->middleware('perm:reconciliation.reconcile');

    // Assistance
    Route::get('disputes', [Sup::class, 'disputes'])->middleware('perm:disputes.read');
    Route::get('disputes/{dispute}', [Sup::class, 'showDispute'])->middleware('perm:disputes.read');
    Route::post('disputes/{dispute}/actions', [Sup::class, 'disputeAction'])->middleware('perm:disputes.read');
    Route::get('tickets', [Sup::class, 'tickets'])->middleware('perm:tickets.read');
    Route::post('tickets', [Sup::class, 'createTicket'])->middleware('perm:tickets.reply');
    Route::get('tickets/{ticket}', [Sup::class, 'showTicket'])->middleware('perm:tickets.read');
    Route::post('tickets/{ticket}/messages', [Sup::class, 'ticketMessage'])->middleware('perm:tickets.reply');
    Route::get('tickets/{ticket}/messages/{message}/attachments/{index}', [Sup::class, 'ticketAttachment'])->middleware('perm:tickets.read');
    Route::post('tickets/{ticket}/actions', [Sup::class, 'ticketAction'])->middleware('perm:tickets.read');
    Route::get('broadcasts', [Sup::class, 'broadcasts'])->middleware('perm:broadcasts.read');
    Route::post('broadcasts/estimate', [Sup::class, 'estimate'])->middleware('perm:broadcasts.read');
    Route::post('broadcasts', [Sup::class, 'saveBroadcast'])->middleware('perm:broadcasts.send');
    Route::put('broadcasts/{broadcast}', [Sup::class, 'saveBroadcast'])->middleware('perm:broadcasts.send');
    Route::post('broadcasts/{broadcast}/send', [Sup::class, 'sendBroadcast'])->middleware('perm:broadcasts.send');
    Route::post('broadcasts/{broadcast}/cancel', [Sup::class, 'cancelBroadcast'])->middleware('perm:broadcasts.send');

    // Configuration
    Route::get('team', [Cfg::class, 'team'])->middleware('perm:team.read');
    Route::post('team/invitations', [Cfg::class, 'invite'])->middleware('perm:team.manage');
    Route::delete('team/invitations/{invitation}', [Cfg::class, 'revokeInvitation'])->middleware('perm:team.manage');
    Route::put('team/members/{membership}', [Cfg::class, 'updateMember'])->middleware('perm:team.manage');
    Route::post('team/roles', [Cfg::class, 'saveRole'])->middleware('perm:team.manage');
    Route::put('team/roles/{role}', [Cfg::class, 'saveRole'])->middleware('perm:team.manage');
    Route::get('audit', [Cfg::class, 'audit'])->middleware('perm:audit.read');
    Route::get('system', [Cfg::class, 'system'])->middleware('perm:system.read');
    Route::post('system/run', [Cfg::class, 'runHealth'])->middleware(['perm:system.run', 'throttle:6,1,platform:system-run']);
    Route::get('settings', [Cfg::class, 'settings'])->middleware('perm:settings.read');
    Route::get('marketplace', [\App\Http\Controllers\Api\Platform\MarketplaceController::class, 'show'])->middleware('perm:shipments.read');
    Route::get('tracking/live', [\App\Http\Controllers\Api\Platform\MarketplaceController::class, 'live'])->middleware('perm:shipments.read');
    Route::get('marketplace/requests/{id}/dispatch', [\App\Http\Controllers\Api\Platform\MarketplaceController::class, 'dispatch'])->middleware('perm:shipments.read');
    Route::post('marketplace/network', [\App\Http\Controllers\Api\Platform\MarketplaceController::class, 'createNetwork'])->middleware('perm:partners.approve');
    Route::put('settings/{section}', [Cfg::class, 'updateSettings'])->middleware('perm:settings.update');
    Route::get('apps-config', [Cfg::class, 'apps'])->middleware('perm:settings.read');
    Route::post('settings/logo', [Cfg::class, 'uploadLogo'])->middleware('perm:settings.update');
    Route::post('integrations/{key}', [Cfg::class, 'updateIntegration'])->middleware('perm:settings.update');
    Route::post('integrations/sms/send-test', [Cfg::class, 'smsTest'])->middleware(['perm:settings.update', 'throttle:5,1']);
    Route::get('integrations/sms/diagnostic', [Cfg::class, 'smsDiagnostic'])->middleware(['perm:settings.update', 'throttle:10,1']);
    Route::post('integrations/sms/log/{id}/not-received', [Cfg::class, 'smsNotReceived'])->middleware('perm:settings.update')->whereNumber('id');
    Route::get('integrations/sms/log', [Cfg::class, 'smsLog'])->middleware('perm:settings.update');
    Route::get('templates', [Cfg::class, 'templates'])->middleware('perm:templates.read');
    Route::post('templates', [Cfg::class, 'saveTemplate'])->middleware('perm:templates.update');
    Route::put('templates/{template}', [Cfg::class, 'saveTemplate'])->middleware('perm:templates.update');
    Route::get('promotions', [Cfg::class, 'promotions'])->middleware('perm:promotions.read');
    Route::post('promotions', [Cfg::class, 'savePromotion'])->middleware('perm:promotions.update');
    Route::put('promotions/{promotion}', [Cfg::class, 'savePromotion'])->middleware('perm:promotions.update');
    Route::post('promotions/{promotion}/toggle', [Cfg::class, 'togglePromotion'])->middleware('perm:promotions.update');
});
