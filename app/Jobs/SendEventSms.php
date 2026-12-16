<?php

namespace App\Jobs;

use App\Support\SmsEvents;
use Illuminate\Foundation\Bus\Dispatchable;

/** SMS automatique envoyé après la réponse HTTP ; une erreur n'affecte jamais l'action d'origine. */
class SendEventSms
{
    use Dispatchable;

    public function __construct(public int $shipmentId, public string $status) {}

    public function handle(): void
    {
        SmsEvents::handle($this->shipmentId, $this->status);
    }
}
