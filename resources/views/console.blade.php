<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>{{ $space === 'pro' ? 'Gestion logistique' : 'Administration' }} — {{ \App\Support\Settings::get('identity')['brand_name'] }}</title>
@vite([$space === 'pro' ? 'resources/js/pro/main.js' : 'resources/js/admin/main.js'])
@include('partials.icons')
</head>
<body>
<div id="app" data-space="{{ $space }}" data-brand="{{ \App\Support\Settings::get('identity')['brand_name'] }}"></div>
<noscript>JavaScript est requis pour cette console.</noscript>
</body>
</html>
