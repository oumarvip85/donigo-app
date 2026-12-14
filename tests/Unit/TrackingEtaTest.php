<?php

namespace Tests\Unit;

use App\Models\TrackingState;
use App\Support\Tracking;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Temps d'arrivée vivant : la vitesse réelle du livreur (bouchon, accélération) corrige la durée prévue. */
class TrackingEtaTest extends TestCase
{
    /** Tracé nord-sud de ~2 km, prévu en 200 s (10 m/s). */
    private function state(): TrackingState
    {
        $t = new TrackingState;
        $t->forceFill(['route_polyline' => Tracking::encode([[5.30, -4.00], [5.318, -4.00]]), 'route_duration_s' => 200, 'leg_version' => 1, 'route_leg_version' => 1,
            'route_index' => 0, 'off_route' => 0, 'lat' => 5.30, 'lng' => -4.00, 'remaining_m' => null, 'progress_at' => null, 'eta_speed_mps' => null, 'eta_obs_s' => 0]);

        return $t;
    }

    /** Avance de $mps pendant $secs, fix toutes les 5 s ; renvoie le temps restant affiché. */
    private function drive(TrackingState $t, float $mps, int $secs, Carbon &$clock): int
    {
        for ($i = 0; $i < $secs; $i += 5) {
            $clock = $clock->copy()->addSeconds(5);
            Carbon::setTestNow($clock);
            $t->lat += $mps * 5 / 110540;
            Tracking::progress($t);
        }

        return $t->remaining_s;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_eta_follows_planned_pace_when_courier_drives_as_planned(): void
    {
        $clock = Carbon::parse('2026-12-14 10:00:00');
        Carbon::setTestNow($clock);
        $t = $this->state();
        Tracking::progress($t);
        $this->assertEqualsWithDelta(200, $t->remaining_s, 2);
        $eta = $this->drive($t, 10, 60, $clock);
        $this->assertEqualsWithDelta($t->remaining_m / 10, $eta, 5);
    }

    public function test_traffic_jam_lengthens_eta_and_acceleration_shortens_it(): void
    {
        $clock = Carbon::parse('2026-12-14 10:00:00');
        Carbon::setTestNow($clock);
        $t = $this->state();
        Tracking::progress($t);
        // bouchon : 1 m/s pendant 2 min → temps restant nettement au-dessus du rythme prévu
        $jam = $this->drive($t, 1, 120, $clock);
        $planned = $t->remaining_m / 10;
        $this->assertGreaterThan($planned * 1.8, $jam);
        $this->assertLessThanOrEqual($planned * 4 + 1, $jam); // borné : jamais plus de 4× le prévu
        // circulation fluide et rapide (15 m/s) : l'estimation redescend sous le rythme prévu
        $fast = $this->drive($t, 15, 60, $clock);
        $this->assertLessThan($t->remaining_m / 10, $fast);
    }

    public function test_tracking_gap_falls_back_to_planned_duration(): void
    {
        $clock = Carbon::parse('2026-12-14 10:00:00');
        Carbon::setTestNow($clock);
        $t = $this->state();
        Tracking::progress($t);
        $this->drive($t, 1, 120, $clock);
        $clock = $clock->copy()->addMinutes(5); // plus de fix pendant 5 min
        Carbon::setTestNow($clock);
        $t->lat += 0.0005;
        Tracking::progress($t);
        $this->assertNull($t->eta_speed_mps);
        $this->assertEqualsWithDelta($t->remaining_m / 10, $t->remaining_s, 2);
    }
}
