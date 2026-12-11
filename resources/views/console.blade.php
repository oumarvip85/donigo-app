<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Administration — {{ \App\Support\Settings::get('identity')['brand_name'] }}</title>
@vite(['resources/js/admin/main.js'])
</head>
<body>
<div id="app" data-space="{{ $space }}" data-brand="{{ \App\Support\Settings::get('identity')['brand_name'] }}"></div>
<noscript>JavaScript est requis pour l'administration.</noscript>
</body>
</html>
