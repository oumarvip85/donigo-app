<?php

use App\Http\Controllers\Api\Tenant\ApplicationController as App_;
use App\Http\Controllers\Api\Tenant\AuthController as TAuth;
use App\Http\Controllers\Api\Tenant\ClientController as Cli;
use App\Http\Controllers\Api\Tenant\FinanceController as Fin;
use App\Http\Controllers\Api\Tenant\FleetController as Flt;
use App\Http\Controllers\Api\Tenant\OpsController as Ops;
use App\Http\Controllers\Api\Tenant\TeamController as Tm;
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

Route::middleware('tenant')->prefix('tenant')->group(function () {
    Route::get('me', [TAuth::class, 'show']);
    Route::post('logout', [TAuth::class, 'logout']);
    Route::get('notifications', [TAuth::class, 'notifications']);
    Route::post('notifications/read', [TAuth::class, 'readNotifications']);
    Route::get('search', [Ops::class, 'search']);

    // Opérations
    Route::get('dashboard', [Ops::class, 'dashboard'])->middleware('tperm:dashboard.read');
    Route::get('map', [Ops::class, 'map'])->middleware('tperm:dashboard.read');
    Route::get('missions', [Ops::class, 'missions'])->middleware('tperm:missions.read');
    Route::get('missions/{id}', [Ops::class, 'show'])->middleware('tperm:missions.read');
    Route::get('missions/{id}/proofs/{proof}', [Ops::class, 'proof'])->middleware('tperm:missions.read');
    Route::post('missions/{id}/actions', [Ops::class, 'action'])->middleware('tperm:missions.read');
    Route::get('missions/{id}/candidates', [Ops::class, 'candidates'])->middleware('tperm:missions.assign');
    Route::post('missions/{id}/assign', [Ops::class, 'assign'])->middleware('tperm:missions.assign');
    Route::get('incidents', [Ops::class, 'incidents'])->middleware('tperm:incidents.read');
    Route::get('incidents/{id}', [Ops::class, 'incident'])->middleware('tperm:incidents.read');
    Route::post('incidents/{id}/actions', [Ops::class, 'incidentAction'])->middleware('tperm:incidents.read');
    Route::get('returns', [Ops::class, 'returns'])->middleware('tperm:missions.read');
    Route::get('tours', [Ops::class, 'tours'])->middleware('tperm:tours.read');
    Route::post('tours', [Ops::class, 'saveTour'])->middleware('tperm:tours.manage');
    Route::put('tours/{id}', [Ops::class, 'saveTour'])->middleware('tperm:tours.manage');
    Route::post('tours/{id}/assign', [Ops::class, 'assignTour'])->middleware(['tperm:tours.manage', 'tperm:missions.assign']);

    // Flotte
    Route::get('couriers', [Flt::class, 'couriers'])->middleware('tperm:couriers.read');
    Route::post('couriers/invitations', [Flt::class, 'inviteCourier'])->middleware('tperm:couriers.invite');
    Route::get('couriers/{id}', [Flt::class, 'courierShow'])->middleware('tperm:couriers.read');
    Route::post('couriers/{id}/suspension', [Flt::class, 'suspendCourier'])->middleware('tperm:couriers.suspend');
    Route::post('couriers/{id}/documents', [Flt::class, 'uploadDocument'])->middleware('tperm:couriers.verify');
    Route::get('couriers/{id}/documents/{doc}', [Flt::class, 'downloadDocument'])->middleware('tperm:couriers.verify');
    Route::post('couriers/{id}/documents/{doc}/review', [Flt::class, 'reviewDocument'])->middleware('tperm:couriers.verify');
    Route::post('couriers/{id}/decision', [Flt::class, 'decideCourier'])->middleware('tperm:couriers.verify');
    Route::post('couriers/{id}/marketplace', [Flt::class, 'marketplace'])->middleware('tperm:couriers.verify');
    Route::get('areas', [Flt::class, 'areas'])->middleware('tperm:pricing.read');
    Route::post('areas', [Flt::class, 'saveArea'])->middleware('tperm:pricing.update');
    Route::put('areas/{id}', [Flt::class, 'saveArea'])->middleware('tperm:pricing.update');
    Route::post('areas/{id}/coverage', [Flt::class, 'toggleArea'])->middleware('tperm:pricing.update');
    Route::get('tariffs', [Flt::class, 'tariff'])->middleware('tperm:pricing.read');
    Route::post('tariffs/simulate', [Flt::class, 'simulate'])->middleware('tperm:pricing.read');
    Route::post('tariffs', [Flt::class, 'publishTariff'])->middleware('tperm:pricing.update');
    Route::get('services', [Flt::class, 'services'])->middleware('tperm:pricing.read');
    Route::post('services', [Flt::class, 'saveService'])->middleware('tperm:pricing.update');
    Route::put('services/{id}', [Flt::class, 'saveService'])->middleware('tperm:pricing.update');
    Route::post('services/{id}/toggle', [Flt::class, 'toggleService'])->middleware('tperm:pricing.update');

    // Clients
    Route::get('merchants', [Cli::class, 'merchants'])->middleware('tperm:merchants.read');
    Route::post('merchants', [Cli::class, 'saveMerchant'])->middleware('tperm:merchants.manage');
    Route::get('merchants/{id}', [Cli::class, 'merchant'])->middleware('tperm:merchants.read');
    Route::put('merchants/{id}', [Cli::class, 'saveMerchant'])->middleware('tperm:merchants.manage');
    Route::post('merchants/{id}/submit', [Cli::class, 'submitMerchant'])->middleware('tperm:merchants.manage');
    Route::post('merchants/{id}/decision', [Cli::class, 'decideMerchant'])->middleware('tperm:merchants.approve');
    Route::post('merchants/{id}/contract', [Cli::class, 'uploadContract'])->middleware('tperm:merchants.manage');
    Route::get('merchants/{id}/contract/{version}', [Cli::class, 'contract'])->whereNumber('version')->middleware('tperm:merchants.read');
    Route::post('merchants/{id}/invite', [Cli::class, 'inviteMerchant'])->middleware('tperm:merchants.manage');
    Route::get('merchants/{id}/documents/{doc}', [Cli::class, 'merchantDocument'])->middleware('tperm:merchants.read');
    Route::get('merchants/{id}/invoices/{inv}/pdf', [Cli::class, 'merchantInvoicePdf'])->middleware('tperm:payouts.read');
    Route::post('merchants/{id}/invoices/{inv}/payment', [Cli::class, 'recordInvoicePayment'])->middleware('tperm:payouts.confirm');
    Route::post('merchants/{id}/payout-account/verify', [Cli::class, 'verifyPayoutAccount'])->middleware('tperm:merchants.approve');
    Route::get('shippers', [Cli::class, 'shippers'])->middleware('tperm:shippers.read');
    Route::get('shippers/{id}', [Cli::class, 'shipper'])->middleware('tperm:shippers.read');
    Route::post('shippers/{id}/restriction', [Cli::class, 'restrictShipper'])->middleware('tperm:shippers.restrict');
    Route::get('claims', [Cli::class, 'claims'])->middleware('tperm:claims.read');
    Route::get('claims/{id}', [Cli::class, 'claim'])->middleware('tperm:claims.read');
    Route::get('claims/{id}/attachments/{index}', [Cli::class, 'claimAttachment'])->whereNumber('index')->middleware('tperm:claims.read');
    Route::post('claims/{id}/actions', [Cli::class, 'claimAction'])->middleware('tperm:claims.decide');
    Route::get('reviews', [Cli::class, 'reviews'])->middleware('tperm:reviews.read');
    Route::post('reviews/{id}/moderation', [Cli::class, 'moderateReview'])->middleware('tperm:reviews.moderate');
    Route::get('tickets', [Cli::class, 'tickets'])->middleware('tperm:tickets.read');
    Route::get('tickets/{id}', [Cli::class, 'ticketShow'])->middleware('tperm:tickets.read');
    Route::post('tickets/{id}/messages', [Cli::class, 'ticketReply'])->middleware('tperm:tickets.reply');
    Route::get('tickets/{id}/messages/{message}/attachments/{index}', [Cli::class, 'ticketAttachment'])->whereNumber(['message', 'index'])->middleware('tperm:tickets.read');
    Route::post('tickets/{id}/actions', [Cli::class, 'ticketAction'])->middleware('tperm:tickets.reply');

    // Gestion / finance
    Route::get('refunds', [Fin::class, 'refunds'])->middleware('tperm:refunds.read');
    Route::get('refunds/context', [Fin::class, 'refundContext'])->middleware('tperm:refunds.prepare');
    Route::post('refunds', [Fin::class, 'createRefund'])->middleware('tperm:refunds.prepare');
    Route::get('refunds/{id}', [Fin::class, 'refund'])->middleware('tperm:refunds.read');
    Route::get('refunds/{id}/proof', [Fin::class, 'refundProof'])->middleware('tperm:refunds.read');
    Route::post('refunds/{id}/actions', [Fin::class, 'refundAction'])->middleware('tperm:refunds.read');
    Route::get('payouts/couriers', [Fin::class, 'courierPayouts'])->middleware('tperm:payouts.read');
    Route::post('payouts/couriers', [Fin::class, 'prepareCourierPayout'])->middleware('tperm:payouts.prepare');
    Route::get('payouts/merchants', [Fin::class, 'merchantPayouts'])->middleware('tperm:payouts.read');
    Route::post('payouts/merchants', [Fin::class, 'prepareMerchantPayout'])->middleware('tperm:payouts.prepare');
    Route::get('payouts/{id}', [Fin::class, 'payout'])->middleware('tperm:payouts.read');
    Route::post('payouts/{id}/actions', [Fin::class, 'payoutAction'])->middleware('tperm:payouts.read');
    Route::get('cod', [Fin::class, 'cod'])->middleware('tperm:cod.read');
    Route::get('cod/{id}', [Fin::class, 'codShow'])->middleware('tperm:cod.read');
    Route::get('cod/{id}/receipt', [Fin::class, 'codReceipt'])->middleware('tperm:cod.read');
    Route::post('cod/{id}/actions', [Fin::class, 'codAction'])->middleware('tperm:cod.read');
    Route::get('promotions', [Fin::class, 'promotions'])->middleware('tperm:promotions.read');
    Route::post('promotions', [Fin::class, 'savePromotion'])->middleware('tperm:promotions.update');
    Route::put('promotions/{id}', [Fin::class, 'savePromotion'])->middleware('tperm:promotions.update');
    Route::post('promotions/{id}/toggle', [Fin::class, 'togglePromotion'])->middleware('tperm:promotions.update');
    Route::get('reports', [Fin::class, 'reports'])->middleware('tperm:reports.read');

    // Configuration
    Route::get('templates', [Tm::class, 'templates'])->middleware('tperm:templates.read');
    Route::post('templates', [Tm::class, 'saveTemplate'])->middleware('tperm:templates.update');
    Route::post('templates/preview', [Tm::class, 'previewTemplate'])->middleware('tperm:templates.read');
    Route::put('templates/{id}', [Tm::class, 'saveTemplate'])->middleware('tperm:templates.update');
    Route::post('templates/{id}/toggle', [Tm::class, 'toggleTemplate'])->middleware('tperm:templates.update');
    Route::post('templates/{id}/test', [Tm::class, 'testTemplate'])->middleware('tperm:templates.update');
    Route::get('team', [Tm::class, 'team'])->middleware('tperm:team.read');
    Route::post('team/invitations', [Tm::class, 'invite'])->middleware('tperm:team.manage');
    Route::delete('team/invitations/{id}', [Tm::class, 'revokeInvitation'])->middleware('tperm:team.manage');
    Route::put('team/members/{id}', [Tm::class, 'updateMember'])->whereNumber('id')->middleware('tperm:team.manage');
    Route::post('team/roles', [Tm::class, 'saveRole'])->middleware('tperm:team.manage');
    Route::put('team/roles/{id}', [Tm::class, 'saveRole'])->whereNumber('id')->middleware('tperm:team.manage');
    Route::get('audit', [Tm::class, 'audit'])->middleware('tperm:audit.read');
    Route::get('settings', [Tm::class, 'settings'])->middleware('tperm:settings.read');
    Route::put('settings/{section}', [Tm::class, 'updateSettings'])->middleware('tperm:settings.update');
});
