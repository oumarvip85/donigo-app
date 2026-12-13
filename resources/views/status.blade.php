<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title>{{ \App\Support\Settings::get('identity')['brand_name'] }}</title>
<style>body{margin:0;font-family:Inter,system-ui,sans-serif;background:#F5F6FA;color:#191B26;display:grid;place-items:center;min-height:100vh}main{background:#fff;border:1px solid #E1E4EC;border-radius:12px;padding:32px;max-width:440px;text-align:center}p{color:#626777}</style>
@include('partials.icons')
</head><body><main><h1><img src="/logo/donigo-horizontal-couleur.svg" alt="{{ \App\Support\Settings::get('identity')['brand_name'] }}" width="220" height="60"></h1><p>Le site public sera publié après la mise en service des applications. Les espaces professionnels sont accessibles par leurs adresses dédiées.</p></main></body></html>
