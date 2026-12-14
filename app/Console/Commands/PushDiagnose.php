<?php

namespace App\Console\Commands;

use App\Models\CourierProfile;
use App\Models\DeliveryRequest;
use App\Models\DeviceToken;
use App\Models\PushAttempt;
use App\Models\RequestOffer;
use App\Support\Push;
use Illuminate\Console\Command;

/**
 * Diagnostic des sonneries livreur, lecture seule : pour les dernières demandes, chaque offre envoyée et ses envois push
 * (statut FCM, erreur, délai, version de l'application, autorisation des notifications, état du canal de sonnerie).
 * Aucun jeton, téléphone ni nom complet affiché : livreur désigné par son numéro et ses initiales.
 */
class PushDiagnose extends Command
{
    protected $signature = 'push:diagnose {--requests=6}';

    protected $description = 'Diagnostic lecture seule des notifications d\'offres livreurs';

    public function handle(): int
    {
        $this->line('push_enabled='.(Push::enabled() ? 'oui' : 'non').' maintenant='.now()->toDateTimeString());
        $this->line('statuts 24 h : '.json_encode(PushAttempt::where('created_at', '>=', now()->subDay())->selectRaw('kind, status, count(*) n')->groupBy('kind', 'status')->get()->map(fn ($r) => "$r->kind/$r->status=$r->n")->all()));
        $label = fn (?CourierProfile $c) => $c ? 'L'.$c->id.' '.collect(explode(' ', (string) $c->user?->name))->filter()->map(fn ($w) => mb_substr($w, 0, 1))->join('') : '?';

        foreach (DeliveryRequest::latest('id')->limit((int) $this->option('requests'))->get() as $q) {
            $this->line('');
            $this->line("== $q->reference $q->status $q->mode créée ".$q->created_at?->toDateTimeString()." $q->pickup_commune → $q->dropoff_commune vague=$q->wave");
            foreach (RequestOffer::where('request_id', $q->id)->with('courier.user:id,name')->orderBy('id')->get() as $o) {
                $this->line(sprintf('  offre %s %s base=%s dist=%s statut=%s créée=%s répondu=%s', $o->public_id, $label($o->courier), $o->match_basis, $o->distance_m ?? '-', $o->status,
                    $o->created_at?->format('H:i:s'), $o->responded_at?->format('H:i:s') ?? '-'));
                $pushes = PushAttempt::where('request_offer_id', $o->id)->with('token')->orderBy('id')->get();
                if ($pushes->isEmpty()) {
                    $this->line('    AUCUN ENVOI PUSH (téléphones inscrits : '.DeviceToken::where('user_id', $o->courier?->user_id)->where('app', 'courier')->count().')');
                }
                foreach ($pushes as $a) {
                    $delay = $a->fcm_accepted_at && $o->created_at ? $o->created_at->diffInSeconds($a->fcm_accepted_at, true).'s' : '-';
                    $t = $a->token;
                    $this->line(sprintf('    push #%d tel=%s %s essais=%d err=%s http=%s délai_fcm=%s reçu=%s sonné=%s [%s] ouvert=%s | app=%s sonnerie=%s notif=%s canal=%s vu=%s', $a->id, $a->device_token_id ?? '-', $a->status, $a->retry_count,
                        $a->error_code ?? '-', $a->http_status ?? '-', $delay, $a->received_at?->format('H:i:s') ?? '-', $a->rang_at?->format('H:i:s') ?? '-', $a->ring_state ?? '', $a->opened_at?->format('H:i:s') ?? '-', $t?->app_version ?? '-', $t?->ring ?? 'canal',
                        $t ? var_export($t->notifications_allowed, true) : '-', $t?->channel_state ?? '-', $t?->last_seen_at?->toDateTimeString() ?? '-'));
                }
            }
        }

        $this->line('');
        $this->line('== téléphones livreurs inscrits');
        foreach (DeviceToken::where('app', 'courier')->orderByDesc('last_seen_at')->limit(30)->get() as $t) {
            $c = CourierProfile::where('user_id', $t->user_id)->with('user:id,name')->first();
            $last = PushAttempt::where('device_token_id', $t->id)->latest('id')->first();
            $this->line(sprintf('  tel=%d %s app=%s sonnerie=%s notif=%s canal=%s vu=%s dispo=%s alertes=%s dernier_push=%s/%s', $t->id, $label($c), $t->app_version ?? '-', $t->ring ?? 'canal', var_export($t->notifications_allowed, true),
                $t->channel_state ?? '-', $t->last_seen_at?->toDateTimeString() ?? '-', $c ? var_export((bool) $c->available, true) : '-', $c ? var_export((bool) $c->receives_offers, true) : '-',
                $last?->kind ?? '-', $last ? $last->status.($last->error_code ? ':'.$last->error_code : '').($last->ring_state ? ' ['.$last->ring_state.']' : '') : '-'));
        }

        return self::SUCCESS;
    }
}
