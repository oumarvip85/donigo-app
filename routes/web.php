<?php

use App\Support\Settings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::get('/', fn () => response()->view('portal'));

Route::view('/admin/{any?}', 'console', ['space' => 'admin'])->where('any', '.*');
Route::view('/pro/{any?}', 'console', ['space' => 'pro'])->where('any', '.*');
// Ancienne adresse de l'application Expéditeur : redirection permanente.
Route::get('/entreprise/{any?}', fn (?string $any = null) => redirect('/expediteur/'.($any ?? ''), 301))->where('any', '.*');
// Applications Flutter web : Expéditeur (particuliers et commerçants) dans public/expediteur, Livreur dans public/livreur ; les fichiers existants sont servis directement, le reste retombe sur index.html.
foreach (['expediteur', 'livreur'] as $app) {
    Route::get('/'.$app.'/{any?}', function () use ($app) {
        $f = public_path($app.'/index.html');
        abort_unless(is_file($f), 404);

        return response()->file($f, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-cache', 'X-Frame-Options' => 'DENY', 'Referrer-Policy' => 'same-origin',
            'Permissions-Policy' => $app === 'livreur' ? 'geolocation=(self), camera=(self), microphone=()' : 'geolocation=(self), camera=(), microphone=()',
            'Content-Security-Policy' => "default-src 'self'; script-src 'self' 'wasm-unsafe-eval'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'".($app === 'livreur' ? ' blob:' : '')."; worker-src 'self' blob:; frame-ancestors 'none'; base-uri 'self'; form-action 'self'"]);
    })->where('any', '.*');
}
Route::view('/invitation/{token}', 'console', ['space' => 'public'])->where('token', '[A-Za-z0-9]{20,80}');
Route::view('/installation', 'console', ['space' => 'public']);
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
