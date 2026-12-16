<?php

namespace App\Console\Commands;

use App\Support\Sms;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Diagnostic SMS en lecture seule (aucun envoi) : étapes, verdict, derniers envois avec numéros masqués, jamais le texte ni les clés. */
class SmsDiagnose extends Command
{
    protected $signature = 'sms:diagnose {--limit=15}';

    protected $description = 'Diagnostic SMS Orange sans envoi';

    public function handle(): int
    {
        $d = Sms::diagnose();
        foreach ($d['checks'] as $c) {
            $this->line("[{$c['state']}] {$c['label']} : {$c['detail']}");
        }
        $this->line("VERDICT [{$d['verdict']['state']}] {$d['verdict']['title']}");
        foreach ($d['verdict']['actions'] as $a) {
            $this->line(" - $a");
        }
        $this->line('--- derniers envois');
        foreach (DB::table('sms_messages')->orderByDesc('id')->limit((int) $this->option('limit'))->get() as $m) {
            $this->line("{$m->created_at} {$m->purpose} {$m->to_masked} {$m->status} livraison=".($m->delivery_status ?? '—').($m->error ? " erreur={$m->error}" : ''));
        }

        return self::SUCCESS;
    }
}
