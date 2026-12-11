<?php

use App\Http\Controllers\Api\Merchant\AuthController as MAuth;
use App\Http\Controllers\Api\Merchant\FinanceController as MFin;
use App\Http\Controllers\Api\Merchant\ShipController as MShip;
use App\Http\Controllers\Api\Merchant\TeamController as MTeam;
use Illuminate\Support\Facades\Route;

// Préfixe /api/v1 — application commerçant (B). Jeton porteur ; organisation dérivée du jeton uniquement.

Route::prefix('merchant')->group(function () {
    Route::post('auth/login', [MAuth::class, 'login'])->middleware('throttle:20,1,merchant:auth-login');
    Route::post('auth/forgot', [MAuth::class, 'forgot'])->middleware('throttle:5,1,merchant:auth-forgot');
    Route::post('register', [MAuth::class, 'register'])->middleware('throttle:5,1,merchant:register');

    // Inscription (B19) : jeton « onboarding » ou jeton organisation.
    Route::middleware('merchant:onboarding')->prefix('onboarding')->group(function () {
        Route::post('resend', [MAuth::class, 'resend'])->middleware('throttle:6,1,merchant:resend');
        Route::post('verify', [MAuth::class, 'verify'])->middleware('throttle:10,1,merchant:verify');
        Route::get('carriers', [MAuth::class, 'carriers']);
        Route::post('organization', [MAuth::class, 'saveOrganization']);
        Route::get('status', [MAuth::class, 'onboarding']);
        Route::post('documents', [MAuth::class, 'uploadDocument'])->middleware('throttle:20,1,merchant:documents');
        Route::delete('documents/{id}', [MAuth::class, 'deleteDocument']);
        Route::post('submit', [MAuth::class, 'submit']);
    });
    Route::post('auth/select', [MAuth::class, 'select'])->middleware(['merchant:onboarding', 'throttle:30,1,merchant:auth-select']);

    Route::middleware('merchant')->group(function () {
        Route::get('me', [MAuth::class, 'show']);
        Route::post('auth/refresh', [MAuth::class, 'refresh'])->middleware('throttle:30,1,merchant:auth-refresh');
        Route::post('logout', [MAuth::class, 'logout']);
        Route::put('profile', [MAuth::class, 'updateProfile']);
        Route::put('preferences', [MAuth::class, 'updatePreferences']);
        Route::get('notifications', [MAuth::class, 'notifications']);
        Route::post('notifications/read', [MAuth::class, 'readNotifications']);

        // Expéditions
        Route::get('dashboard', [MShip::class, 'dashboard'])->middleware('mperm:dashboard.read');
        Route::get('options', [MShip::class, 'options'])->middleware('mperm:shipments.read');
        Route::get('batches/template', [MShip::class, 'csvTemplate'])->middleware('mperm:shipments.create');
        Route::get('batches', [MShip::class, 'batches'])->middleware('mperm:shipments.read');
        Route::post('batches', [MShip::class, 'createBatch'])->middleware('mperm:shipments.create');
        Route::get('batches/{id}', [MShip::class, 'showBatch'])->middleware('mperm:shipments.read');
        Route::put('batches/{id}', [MShip::class, 'updateBatch'])->middleware('mperm:shipments.create');
        Route::post('batches/{id}/cancel', [MShip::class, 'cancelBatch'])->middleware('mperm:shipments.create');
        Route::post('batches/{id}/lines', [MShip::class, 'addLines'])->middleware('mperm:shipments.create');
        Route::post('batches/{id}/import', [MShip::class, 'import'])->middleware(['mperm:shipments.create', 'throttle:20,1,merchant:batches-id-import']);
        Route::put('batches/{id}/lines/{no}', [MShip::class, 'updateLine'])->whereNumber('no')->middleware('mperm:shipments.create');
        Route::delete('batches/{id}/lines/{no}', [MShip::class, 'deleteLine'])->whereNumber('no')->middleware('mperm:shipments.create');
        Route::post('batches/{id}/quote', [MShip::class, 'quoteBatch'])->middleware('mperm:shipments.create');
        Route::get('slots', [MShip::class, 'slots'])->middleware('mperm:shipments.create');
        Route::post('batches/{id}/confirm', [MShip::class, 'confirmBatch'])->middleware('mperm:shipments.create');
        Route::get('shipments', [MShip::class, 'shipments'])->middleware('mperm:shipments.read');
        Route::post('shipments/quote', [MShip::class, 'quoteSingle'])->middleware('mperm:shipments.create');
        Route::post('shipments', [MShip::class, 'createSingle'])->middleware('mperm:shipments.create');
        Route::get('shipments/{id}', [MShip::class, 'show'])->middleware('mperm:shipments.read');
        Route::get('shipments/{id}/proofs/{proof}', [MShip::class, 'proof'])->middleware('mperm:shipments.read');
        Route::post('labels', [MShip::class, 'labels'])->middleware('mperm:labels.print');
        Route::get('drafts', [MShip::class, 'drafts'])->middleware('mperm:shipments.create');
        Route::post('drafts', [MShip::class, 'saveDraft'])->middleware('mperm:shipments.create');
        Route::put('drafts/{id}', [MShip::class, 'saveDraft'])->middleware('mperm:shipments.create');
        Route::delete('drafts/{id}', [MShip::class, 'deleteDraft'])->middleware('mperm:shipments.create');

        // Finances
        Route::get('invoices', [MFin::class, 'invoices'])->middleware('mperm:invoices.read');
        Route::get('invoices/export', [MFin::class, 'exportInvoices'])->middleware('mperm:invoices.read');
        Route::get('invoices/{id}', [MFin::class, 'showInvoice'])->middleware('mperm:invoices.read');
        Route::get('invoices/{id}/pdf', [MFin::class, 'invoicePdf'])->middleware('mperm:invoices.read');
        Route::get('invoices/{id}/receipt', [MFin::class, 'invoiceReceipt'])->middleware('mperm:invoices.read');
        Route::post('invoices/{id}/pay', [MFin::class, 'payInvoice'])->middleware('mperm:billing.manage');
        Route::get('expenses', [MFin::class, 'expenses'])->middleware('mperm:invoices.read');
        Route::get('expenses/export', [MFin::class, 'exportExpenses'])->middleware('mperm:invoices.read');
        Route::get('billing', [MFin::class, 'billing'])->middleware('mperm:invoices.read');
        Route::put('billing', [MFin::class, 'updateBilling'])->middleware('mperm:billing.manage');
        Route::get('cod', [MFin::class, 'cod'])->middleware('mperm:cod.read');
        Route::get('cod/export', [MFin::class, 'exportCod'])->middleware('mperm:cod.read');
        Route::get('cod/{id}', [MFin::class, 'codShow'])->middleware('mperm:cod.read');
        Route::get('payouts', [MFin::class, 'payouts'])->middleware('mperm:payouts.read');
        Route::post('payouts', [MFin::class, 'requestPayout'])->middleware(['mperm:payouts.request', 'throttle:10,1,merchant:payouts']);
        Route::get('payouts/{id}/receipt', [MFin::class, 'payoutReceipt'])->middleware('mperm:payouts.read');
        Route::post('payout-account/code', [MFin::class, 'accountCode'])->middleware(['mperm:payout_account.manage', 'throttle:5,1,merchant:payout-account-code']);
        Route::put('payout-account', [MFin::class, 'saveAccount'])->middleware(['mperm:payout_account.manage', 'throttle:10,1,merchant:payout-account']);

        // Équipe
        Route::get('team', [MTeam::class, 'team'])->middleware('mperm:team.read');
        Route::post('team/invitations', [MTeam::class, 'invite'])->middleware(['mperm:team.manage', 'throttle:20,1,merchant:team-invitations']);
        Route::delete('team/invitations/{id}', [MTeam::class, 'revokeInvitation'])->middleware('mperm:team.manage');
        Route::put('team/members/{id}', [MTeam::class, 'updateMember'])->middleware('mperm:team.manage');
        Route::delete('team/members/{id}', [MTeam::class, 'revokeMember'])->middleware('mperm:team.manage');

        // Assistance
        Route::get('tickets', [MTeam::class, 'supportIndex'])->middleware('mperm:support.use');
        Route::post('tickets', [MTeam::class, 'supportCreate'])->middleware(['mperm:support.use', 'throttle:20,1,merchant:tickets']);
        Route::get('tickets/{id}', [MTeam::class, 'supportShow'])->middleware('mperm:support.use');
        Route::post('tickets/{id}/messages', [MTeam::class, 'supportReply'])->middleware(['mperm:support.use', 'throttle:30,1,merchant:tickets-id-messages']);
        Route::post('tickets/{id}/close', [MTeam::class, 'supportClose'])->middleware('mperm:support.use');
        Route::get('tickets/{id}/messages/{message}/attachments/{index}', [MTeam::class, 'supportAttachment'])->whereNumber(['message', 'index'])->middleware('mperm:support.use');
    });
});
