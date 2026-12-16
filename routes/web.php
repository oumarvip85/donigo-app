<?php

use App\Support\Settings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::get('/', fn () => response()->view('portal'));

Route::view('/admin/{any?}', 'console', ['space' => 'admin'])->where('any', '.*');
Route::view('/pro/{any?}', 'console', ['space' => 'pro'])->where('any', '.*');
// Particuliers/commerçants et livreurs : applications mobiles Android et iOS uniquement (plus d'accès web).
// Les anciennes adresses web renvoient vers la page de téléchargement.
Route::get('/{space}/{any?}', fn () => redirect('/#applications', 302))->where('space', 'expediteur|livreur|entreprise')->where('any', '.*');
Route::view('/invitation/{token}', 'console', ['space' => 'public'])->where('token', '[A-Za-z0-9]{20,80}');
Route::view('/installation', 'console', ['space' => 'public']);
// page de suivi du destinataire (lien secret envoyé par l'expéditeur) ; non indexée
Route::get('/suivi/{token}', fn (string $token) => response()->view('suivi', ['token' => $token])->header('X-Robots-Tag', 'noindex, nofollow')->header('Referrer-Policy', 'no-referrer'))->where('token', '[A-Za-z0-9]{32}');
Route::view('/reinitialisation/{token}', 'console', ['space' => 'public'])->name('password.reset');

Route::get('/media/logo', function () {
    $p = Settings::get('identity')['logo_path'];
    abort_unless($p && Storage::disk('local')->exists($p), 404);

    return Storage::disk('local')->response($p, null, ['Cache-Control' => 'public, max-age=3600']);
});

// Maintenance déclenchée par le script de déploiement (jeton serveur obligatoire).
Route::post('/_ops/{task}', function (string $task) {
    $token = (string) config('donigo.deploy_token');
    abort_unless($token !== '' && hash_equals($token, (string) request()->header('X-Deploy-Token')), 404);
    $out = match ($task) {
        'migrate' => Artisan::call('migrate', ['--force' => true]) === 0 ? Artisan::output() : abort(500, Artisan::output()),
        'seed' => Artisan::call('db:seed', ['--force' => true]) === 0 ? Artisan::output() : abort(500),
        'optimize' => Artisan::call('optimize') === 0 ? Artisan::output() : abort(500),
        'clear' => Artisan::call('optimize:clear') === 0 ? Artisan::output() : abort(500),
        'status' => Artisan::call('migrate:status') === 0 ? Artisan::output() : abort(500),
        'health' => (function () { \App\Support\Health::runAll(); return 'ok'; })(),
        default => abort(404),
    };

    return response($out, 200)->header('Content-Type', 'text/plain');
})->withoutMiddleware([
    \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
])->middleware('throttle:20,1');
