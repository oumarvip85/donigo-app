<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<meta name="referrer" content="no-referrer">
<meta name="theme-color" content="#4A1640">
<title>Suivi de colis – DoniGo</title>
<style>
*{box-sizing:border-box}body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#F5F6FA;color:#1B1B22;line-height:1.45}
header{background:#4A1640;color:#fff;padding:18px 16px 56px;text-align:center}header img{height:40px;width:auto}
main{max-width:520px;margin:-40px auto 32px;padding:0 14px}
.card{background:#fff;border-radius:16px;padding:18px;margin-bottom:14px;box-shadow:0 2px 10px rgba(20,10,30,.06)}
.ref{font-size:13px;color:#5B5B66}.state{font-size:21px;font-weight:700;margin:4px 0 2px;color:#4A1640}
.muted{color:#5B5B66;font-size:14px}.eta{display:flex;gap:12px;margin-top:12px}.eta div{flex:1;background:#F1EBF0;border-radius:12px;padding:10px;text-align:center}
.eta b{display:block;font-size:22px;color:#4A1640}.code{text-align:center}.pay{text-align:center}.pay .amount{font-size:30px;font-weight:800;color:#4A1640;margin:6px 0;font-variant-numeric:tabular-nums}.code .digits{font-size:38px;letter-spacing:8px;font-weight:800;color:#4A1640;margin:6px 0;font-variant-numeric:tabular-nums}
ol{list-style:none;margin:0;padding:0}ol li{display:flex;gap:12px;padding:7px 0;align-items:flex-start}
.dot{width:18px;height:18px;border-radius:50%;border:2px solid #C9C3CC;flex:none;margin-top:2px}.done .dot{background:#4A1640;border-color:#4A1640}
.done .t{font-weight:600}.at{font-size:13px;color:#5B5B66}h2{font-size:15px;margin:0 0 10px}
.err{text-align:center;padding:28px 18px}footer{text-align:center;font-size:12px;color:#5B5B66;margin:0 auto 24px;padding:0 16px;max-width:520px}
</style>
</head>
<body>
<header><img src="/logo/donigo-horizontal-inverse.svg" alt="DoniGo" width="147" height="40"></header>
<main id="app" data-token="{{ $token }}">
<div class="card err" id="loading">Chargement du suivi…</div>
</main>
<footer>Suivi partagé par l’expéditeur · la position exacte du livreur n’est pas affichée</footer>
<script src="/suivi.js?v=2" defer></script>
</body>
</html>
