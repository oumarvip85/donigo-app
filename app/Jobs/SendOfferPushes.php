<?php

namespace App\Jobs;

use App\Support\OfferPush;
use Illuminate\Foundation\Bus\Dispatchable;

/** Envoi des push d'offres après la réponse HTTP ; attend au plus 20 s les reprises proches (429/5xx). */
class SendOfferPushes
{
    use Dispatchable;

    public function handle(): void
    {
        try {
            OfferPush::drain(app()->runningUnitTests() ? 0 : 20);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
