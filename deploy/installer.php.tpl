<?php
// Installateur à usage unique (jeton requis). Supprimé à l'étape finish.
$hash = '__HASH__';
if (!hash_equals($hash, hash('sha256', $_SERVER['HTTP_X_INSTALL_TOKEN'] ?? ''))) { http_response_code(404); exit; }
@set_time_limit(900);
header('Content-Type: application/json');
$home = '/home/u662889375';
$app = $home.'/donigo_app';
$stage = __DIR__.'/__STAGE__';
$step = $_GET['step'] ?? 'check';
function rrmdir($d) { if (!is_dir($d) || is_link($d)) { @unlink($d); return; } foreach (array_diff(scandir($d), ['.', '..']) as $f) rrmdir("$d/$f"); @rmdir($d); }
function pub($app) { foreach (['.htaccess', 'favicon.ico', 'robots.txt', 'favicon.svg', 'favicon-16.png', 'favicon-32.png', 'favicon-48.png', 'apple-touch-icon.png', 'icon-192.png', 'icon-512.png', 'maskable-512.png', 'site.webmanifest', 'suivi.js'] as $f) if (is_file($app.'/public/'.$f)) copy($app.'/public/'.$f, __DIR__.'/'.$f); foreach (['build', 'expediteur', 'livreur', 'entreprise', 'logo'] as $d) { rrmdir(__DIR__.'/'.$d); if (is_dir($app.'/public/'.$d)) rcopy($app.'/public/'.$d, __DIR__.'/'.$d); } }
function rcopy($s, $t) { if (is_dir($s)) { @mkdir($t, 0755, true); foreach (array_diff(scandir($s), ['.', '..']) as $f) rcopy("$s/$f", "$t/$f"); } else { copy($s, $t); } }
$out = ['step' => $step];
if ($step === 'check') {
  $out += ['php' => PHP_VERSION, 'open_basedir' => ini_get('open_basedir'), 'home_writable' => is_writable($home), 'app_exists' => is_dir($app), 'zip' => class_exists('ZipArchive'), 'dir' => __DIR__, 'stage_files' => is_dir($stage) ? array_values(array_diff(scandir($stage), ['.', '..'])) : null];
} elseif ($step === 'extract') {
  $new = $app.'_new';
  rrmdir($new);
  $z = new ZipArchive();
  if ($z->open($stage.'/app.zip') !== true) { http_response_code(500); echo json_encode(['error' => 'zip_open']); exit; }
  $z->extractTo($new); $z->close();
  // .env : nouveau fichier transmis, sinon celui de la version en place (jamais dans le dépôt)
  if (file_exists($stage.'/env.prod')) copy($stage.'/env.prod', $new.'/.env'); elseif (file_exists($app.'/.env')) copy($app.'/.env', $new.'/.env');
  else { http_response_code(409); echo json_encode(['error' => 'no_env']); exit; }
  @chmod($new.'/.env', 0600);
  foreach (['storage/app/private', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'bootstrap/cache'] as $p) @mkdir($new.'/'.$p, 0755, true);
  $prev = null;
  if (is_dir($app)) {
    // mise à jour : conserver stockage privé et journaux de la version en place
    rrmdir($new.'/storage'); rcopy($app.'/storage', $new.'/storage');
    $prev = $app.'_prev_'.date('YmdHis');
    rename($app, $prev);
  }
  rename($new, $app);
  // fichiers publics vers la racine web
  pub($app);
  file_put_contents(__DIR__.'/index.php', "<?php\nuse Illuminate\\Http\\Request;\ndefine('LARAVEL_START', microtime(true));\n\$base = '$app';\nif (file_exists(\$m = \$base.'/storage/framework/maintenance.php')) { require \$m; }\nrequire \$base.'/vendor/autoload.php';\n\$app = require_once \$base.'/bootstrap/app.php';\n\$app->usePublicPath(__DIR__);\n\$app->handleRequest(Request::capture());\n");
  $out += ['ok' => true, 'previous' => $prev];
} elseif ($step === 'public') {
  pub($app); $out += ['ok' => true];
} elseif ($step === 'log') {
  $fs = glob($app.'/storage/logs/*.log'); rsort($fs);
  $out += ['files' => $fs, 'errors' => $fs ? array_slice(array_map(fn($l) => mb_substr($l, 0, 700), preg_grep('/\.(ERROR|CRITICAL|ALERT|EMERGENCY):/', file($fs[0]))), -6) : null, 'perms' => substr(sprintf('%o', fileperms($app.'/storage')), -4)];
} elseif ($step === 'env') {
  // remplace le .env de la version en place (secrets serveur), puis reconstruit le cache de configuration
  if (!file_exists($stage.'/env.prod')) { http_response_code(409); echo json_encode(['error' => 'no_env']); exit; }
  copy($app.'/.env', $app.'/.env.bak'); @chmod($app.'/.env.bak', 0600);
  copy($stage.'/env.prod', $app.'/.env'); @chmod($app.'/.env', 0600);
  @unlink($stage.'/env.prod');
  $out += ['ok' => true];
} elseif ($step === 'smtp') {
  // vérifie connexion + authentification SMTP sans envoyer de message
  require $app.'/vendor/autoload.php';
  $a = require $app.'/bootstrap/app.php';
  $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
  try { $t = Illuminate\Support\Facades\Mail::mailer()->getSymfonyTransport(); $t->start(); $t->stop(); $out += ['ok' => true, 'mailer' => config('mail.default')]; }
  catch (Throwable $e) { $out += ['ok' => false, 'error' => mb_substr(preg_replace('/\S+@\S+/', '***', $e->getMessage()), 0, 300)]; }
} elseif ($step === 'artisan') {
  $cmd = ['migrate' => ['migrate', ['--force' => true]], 'seed' => ['db:seed', ['--force' => true]], 'optimize' => ['optimize', []], 'clear' => ['optimize:clear', []], 'status' => ['migrate:status', []], 'diag' => ['push:diagnose', []], 'rtdb' => ['tracking:rtdb-setup', []], 'crash' => ['diagnostics:recent', []], 'track' => ['tracking:recent', []], 'sms' => ['sms:diagnose', []]][$_GET['cmd'] ?? ''] ?? null;
  if (!$cmd) { http_response_code(400); exit; }
  require $app.'/vendor/autoload.php';
  $a = require $app.'/bootstrap/app.php';
  $k = $a->make(Illuminate\Contracts\Console\Kernel::class);
  $code = $k->call($cmd[0], $cmd[1]);
  $out += ['code' => $code, 'output' => $k->output()];
} elseif ($step === 'rollback') {
  // retour à la version précédente (code + fichiers publics), stockage conservé
  $prevs = glob($app.'_prev_*'); rsort($prevs);
  if (!$prevs) { http_response_code(409); echo json_encode(['error' => 'no_previous']); exit; }
  rrmdir($prevs[0].'/storage'); rcopy($app.'/storage', $prevs[0].'/storage');
  rename($app, $app.'_failed_'.date('YmdHis'));
  rename($prevs[0], $app);
  pub($app);
  $out += ['ok' => true, 'restored' => $prevs[0]];
} elseif ($step === 'finish') {
  rrmdir($stage);
  $prevs = glob($app.'_prev_*'); rsort($prevs); foreach (array_slice($prevs, 1) as $old) rrmdir($old); // garde une version de retour
  foreach (glob($app.'_failed_*') as $old) rrmdir($old);
  @unlink(__DIR__.'/default.php');
  @unlink(__FILE__);
  $out += ['ok' => true];
}
echo json_encode($out);
