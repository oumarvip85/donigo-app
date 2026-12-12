<?php

namespace App\Jobs;

use App\Models\InboxNotification;
use App\Support\Push;
use Illuminate\Foundation\Bus\Dispatchable;

/** Envoi push exécuté après la réponse HTTP (ou en fin de tâche planifiée) ; une erreur n'affecte jamais l'action d'origine. */
class SendPush
{
    use Dispatchable;

    public function __construct(public int $notificationId) {}

    public function handle(): void
    {
        try {
            $n = InboxNotification::find($this->notificationId);
            $n && Push::send($n);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
