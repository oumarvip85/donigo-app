<?php

namespace App\Console\Commands;

use App\Models\Shipment;
use App\Models\TrackingState;
use App\Support\Tracking;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * État des derniers suivis en direct (lecture seule, sans coordonnées ni données personnelles) :
 * statut, phase, âge de la dernière position, itinéraire, erreurs, dernières actions du livreur.
 */
class TrackingRecent extends Command
{
    protected $signature = 'tracking:recent {--limit=4}';

    protected $description = 'Diagnostic des derniers suivis en direct (sans coordonnées)';

    public function handle(): int
    {
        foreach (TrackingState::orderByDesc('updated_at')->limit((int) $this->option('limit'))->get() as $t) {
            $s = Shipment::find($t->shipment_id);
            if (! $s) {
                continue;
            }
            $age = fn ($d) => $d ? now()->diffInSeconds($d).' s' : '—';
            $this->line(sprintf('%s statut=%s phase=%s leg=%s/v%s epoch=%s closed=%s', $s->reference, $s->status, Tracking::LIVE[$s->status][1] ?? '—', $t->leg ?? '—', $t->leg_version, $t->epoch, $t->closed_at ? 'oui' : 'non'));
            $this->line(sprintf('  position=%s reçue il y a %s capturée il y a %s qualité=%s précision=%s seq=%s', $t->lat !== null ? 'oui' : 'non', $age($t->received_at), $age($t->captured_at), $t->quality ?? '—', $t->accuracy_m ?? '—', $t->seq ?? '—'));
            $this->line(sprintf('  itinéraire=v%s leg_v=%s calculé il y a %s erreur=%s hors_tracé=%s reste=%s m / %s s', $t->route_version, $t->route_leg_version ?? '—', $age($t->route_computed_at), $t->route_error ?? '—', $t->off_route, $t->remaining_m ?? '—', $t->remaining_s ?? '—'));
            $rej = Tracking::rejections($s);
            $this->line('  points corrigés/refusés : '.($rej ? collect($rej)->map(fn ($n, $r) => "$r=$n")->join(' ') : 'aucun'));
            foreach (DB::table('client_diagnostics')->where('kind', 'tracking')->where('created_at', '>=', $s->created_at)->orderByDesc('id')->limit(2)->get() as $x) {
                $this->line("  relais appli v{$x->app_version} : ".mb_substr($x->message, 0, 200));
            }
            $uid = DB::table('courier_profiles')->where('id', $s->courier_id)->value('user_id');
            $apps = DB::table('device_tokens')->where('user_id', $uid)->where('app', 'courier')->orderByDesc('last_seen_at')->limit(2)->get(['app_version', 'last_seen_at']);
            $pres = DB::table('courier_positions')->where('courier_id', $s->courier_id)->max('recorded_at');
            $this->line('  livreur : appli '.($apps->map(fn ($a) => 'v'.($a->app_version ?? '?').' vue '.($a->last_seen_at ?? '—'))->join(', ') ?: '—').' ; dernière position de présence '.($pres ?? 'aucune'));
            foreach (DB::table('shipment_events')->where('shipment_id', $s->id)->orderByDesc('id')->limit(4)->get() as $e) {
                $this->line('  évènement '.$e->occurred_at.' '.$e->type.' '.($e->from_status ?? '').' → '.($e->to_status ?? '').' ('.($e->actor_type ?? '').')');
            }
        }

        return self::SUCCESS;
    }
}
