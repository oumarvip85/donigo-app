<?php

use App\Http\Controllers\Api\Platform\SupportController;
use App\Models\DeliveryCompany;
use App\Models\OutboxEvent;
use App\Support\Health;
use App\Support\Platform;
use App\Domain\MerchantBilling;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn () => Cache::forever('scheduler:heartbeat', now()->timestamp))->name('heartbeat')->everyMinute();
Schedule::call(fn () => Health::runAll())->name('health')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::call(fn () => SupportController::dispatchDue())->name('broadcasts')->everyMinute()->withoutOverlapping(10);

// Suspensions planifiées (S24) et fin de suspension à durée déterminée.
Schedule::call(function () {
    DeliveryCompany::where('status', 'approved')->whereNotNull('suspension')->get()->each(function ($c) {
        $s = $c->suspension;
        if (($s['scheduled'] ?? false) && now()->gte($s['effective_at'])) {
            unset($s['scheduled']);
            $c->update(['status' => 'suspended', 'suspended_at' => now(), 'suspension' => $s, 'version' => $c->version + 1]);
            $c->decisions()->create(['decision' => 'suspended', 'reason' => $s['reason']]);
            Platform::audit(null, 'partner.suspended', 'delivery_company', $c->public_id, ['status' => 'approved'], ['status' => 'suspended'], $s['reason'], $c->id);
            Platform::emit('company.suspended', 'delivery_company', $c->public_id, $c->id);
        }
    });
})->name('suspensions')->everyMinute()->withoutOverlapping(10);

// Outbox : marquage idempotent des événements consommés (consommateurs ajoutés par phase).
Schedule::call(function () {
    OutboxEvent::whereNull('dispatched_at')->orderBy('id')->limit(500)->get()->each(fn ($e) => $e->update(['dispatched_at' => now(), 'attempts' => $e->attempts + 1]));
})->name('outbox')->everyMinute()->withoutOverlapping(10);

Schedule::command('queue:work --stop-when-empty --max-time=50')->everyMinute()->withoutOverlapping(10);

// Factures commerçants (B13) : émission le 1er du mois pour le mois écoulé ; idempotente (une facture par relation et période).
Artisan::command('merchants:invoice {--month= : AAAA-MM, mois écoulé par défaut}', function () {
    $m = $this->option('month') ? Carbon::createFromFormat('Y-m-d', $this->option('month').'-01') : now()->subMonthNoOverflow();
    $this->info(MerchantBilling::issueMonth($m).' facture(s) émise(s) pour '.$m->format('m/Y'));
})->purpose('Émettre les factures commerçants du mois');
Schedule::command('merchants:invoice')->monthlyOn(1, '02:13')->name('merchant-invoices')->withoutOverlapping(60);

// Place de marché (D26) : vagues d'offres, expirations, rappels des livraisons programmées.
// Diffusion par cercles : l'élargissement suit son rythme (ex. 30 s) même application expéditeur fermée → passage toutes les 5 s pendant la minute s'il reste des recherches.
Schedule::call(function () {
    $end = microtime(true) + 50;
    do {
        \App\Domain\Marketplace::tick(true);
        \App\Support\OfferPush::drain(0);
        $busy = \App\Models\DeliveryRequest::where('status', 'searching')->where('mode', 'now')->exists();
        $busy && microtime(true) + 5 < $end && sleep(5);
    } while ($busy && microtime(true) < $end);
})->name('marketplace')->everyMinute()->withoutOverlapping(5);

// D52 — push des offres : reprises (429/5xx), envois restés en file, expirations ; pas de processus permanent sur l'hébergement mutualisé.
Schedule::call(fn () => \App\Support\OfferPush::drain(40))->name('offer-push')->everyMinute()->withoutOverlapping(2);
