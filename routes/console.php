<?php

use App\Http\Controllers\Api\Platform\SupportController;
use App\Models\DeliveryCompany;
use App\Models\OutboxEvent;
use App\Support\Health;
use App\Support\Platform;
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
