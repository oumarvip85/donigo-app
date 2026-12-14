<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Derniers rapports d'erreur des applications mobiles (lecture seule). */
class DiagnosticsRecent extends Command
{
    protected $signature = 'diagnostics:recent {--limit=5}';

    protected $description = 'Affiche les derniers rapports d\'erreur des applications';

    public function handle(): int
    {
        foreach (DB::table('client_diagnostics')->orderByDesc('id')->limit((int) $this->option('limit'))->get() as $d) {
            $this->line("#{$d->id} {$d->created_at} {$d->app} v{$d->app_version} {$d->kind} [{$d->device}]");
            $this->line(mb_substr($d->message, 0, 3000));
            $this->line('---');
        }

        return self::SUCCESS;
    }
}
