@php($brand = \App\Support\Settings::get('identity')['brand_name'])
@php($dl = ['sender' => \App\Support\Downloads::android('sender'), 'courier' => \App\Support\Downloads::android('courier'), 'company' => \App\Support\Downloads::android('company')])
@php($dl32 = ['sender' => \App\Support\Downloads::android('sender', true), 'courier' => \App\Support\Downloads::android('courier', true), 'company' => \App\Support\Downloads::android('company', true)])
<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>{{ $brand }} — Livraison de colis en Côte d'Ivoire</title>
<meta name="description" content="Envoyez un colis avec un livreur proche, devenez livreur ou gérez votre entreprise de livraison.">
@include('partials.icons')
<style>
*{box-sizing:border-box}body{margin:0;font-family:Inter,system-ui,-apple-system,sans-serif;background:#F5F6FA;color:#191B26}
header{background:#4A1640;color:#fff;padding:40px 20px 72px;text-align:center}header .logo{display:block;height:64px;width:auto;margin:0 auto 18px}
header h1{margin:0 0 8px;font-size:30px}header p{margin:0 auto;max-width:560px;opacity:.92;line-height:1.5}
main{max-width:1040px;margin:-48px auto 40px;padding:0 16px;display:grid;gap:16px;grid-template-columns:repeat(auto-fit,minmax(280px,1fr))}
section{background:#fff;border:1px solid #E1E4EC;border-radius:14px;padding:24px;display:flex;flex-direction:column}
.ico{width:56px;height:56px;border-radius:14px;margin-bottom:12px}
h2{margin:0 0 6px;font-size:19px}p.d{color:#626777;margin:0 0 16px;line-height:1.5;flex:1}ul{margin:0 0 18px;padding-left:18px;color:#3b3f4d;line-height:1.6}
a.b{display:block;text-align:center;text-decoration:none;font-weight:700;border-radius:10px;padding:12px;margin-top:8px}
a.p{background:#4A1640;color:#fff}a.o{border:1.5px solid #4A1640;color:#4A1640}a.b:focus-visible{outline:3px solid #191B26;outline-offset:2px}
a.b small{display:block;font-weight:400;font-size:12px;opacity:.85;margin-top:2px}.soon{margin-top:8px;padding:10px;border-radius:10px;background:#F5F6FA;color:#626777;font-size:13px;text-align:center}
.note{max-width:1040px;margin:0 auto 24px;padding:0 16px;color:#626777;font-size:13px;line-height:1.6}code{font-size:11px;word-break:break-all}
footer{text-align:center;color:#626777;font-size:13px;padding:0 16px 32px}
</style></head><body>
<header><h1><img class="logo" src="/logo/donigo-horizontal-inverse.svg" alt="{{ $brand }}" width="235" height="64"></h1><p>Livraison de colis à la demande en Côte d'Ivoire. Choisissez votre espace&nbsp;: particuliers, commerçants et livreurs utilisent l'application mobile, les entreprises de livraison l'application ou l'espace web.</p></header>
<main id="applications">
<section aria-labelledby="exp">
<img class="ico" src="/logo/app-expediteur.png" alt="" width="56" height="56">
<h2 id="exp">Particuliers et petits commerçants</h2>
<p class="d">Envoyez un colis quand vous en avez besoin&nbsp;: proposez votre prix, un livreur proche accepte et vous suivez la course.</p>
<ul><li>Inscription simple&nbsp;: nom, téléphone, e-mail</li><li>Aucun document demandé</li><li>Vous proposez le prix et choisissez le mode de paiement</li></ul>
@if($dl['sender'])
<a class="b p" href="{{ $dl['sender']['url'] }}" download>Télécharger pour Android<small>DoniGo Expéditeur · {{ $dl['sender']['size_mb'] }} Mo · mise à jour du {{ $dl['sender']['updated'] }}</small></a>
@if($dl32['sender'])<p class="soon"><a href="{{ $dl32['sender']['url'] }}" download>Ancien téléphone (Android 32 bits)&nbsp;: version adaptée, {{ $dl32['sender']['size_mb'] }} Mo</a></p>@endif
@else
<p class="soon">Application Android en cours de publication.</p>
@endif
<p class="soon">iPhone&nbsp;: application en préparation (publication App Store à venir).</p>
<p class="soon">Inscription et connexion dans l'application.</p>
</section>
<section aria-labelledby="liv">
<img class="ico" src="/logo/app-livreur.png" alt="" width="56" height="56">
<h2 id="liv">Livreurs</h2>
<p class="d">Livreur indépendant&nbsp;: recevez les courses proches de vous, acceptez ou proposez votre prix. Livreur salarié&nbsp;: connectez-vous avec l'invitation de votre entreprise.</p>
<ul><li>Pièces d'identité et du véhicule vérifiées</li><li>Vous choisissez quand être disponible</li><li>Suivi de vos gains</li></ul>
@if($dl['courier'])
<a class="b p" href="{{ $dl['courier']['url'] }}" download>Télécharger pour Android<small>DoniGo Livreur · {{ $dl['courier']['size_mb'] }} Mo · mise à jour du {{ $dl['courier']['updated'] }}</small></a>
@if($dl32['courier'])<p class="soon"><a href="{{ $dl32['courier']['url'] }}" download>Ancien téléphone (Android 32 bits)&nbsp;: version adaptée, {{ $dl32['courier']['size_mb'] }} Mo</a></p>@endif
@else
<p class="soon">Application Android en cours de publication.</p>
@endif
<p class="soon">iPhone&nbsp;: application en préparation (publication App Store à venir).</p>
<p class="soon">Inscription et connexion dans l'application.</p>
</section>
<section aria-labelledby="pro">
<img class="ico" src="/logo/app-entreprise.png" alt="" width="56" height="56">
<h2 id="pro">Entreprises de livraison</h2>
<p class="d">Gérez votre flotte&nbsp;: missions, livreurs, zones et tarifs, réclamations et encaissements. Candidature en ligne examinée par la plateforme.</p>
<ul><li>Dossier société examiné avant activation</li><li>Console web pour votre équipe</li><li>Vos livreurs dans l'application Livreur</li></ul>
<a class="b p" href="/pro/inscription">Inscrire mon entreprise</a>
<a class="b o" href="/pro/connexion">Se connecter à l'espace web</a>
@if($dl['company'])
<a class="b o" href="{{ $dl['company']['url'] }}" download>Application Android (terrain)<small>DoniGo Entreprise · {{ $dl['company']['size_mb'] }} Mo</small></a>
@if($dl32['company'])<p class="soon"><a href="{{ $dl32['company']['url'] }}" download>Ancien téléphone (Android 32 bits)&nbsp;: {{ $dl32['company']['size_mb'] }} Mo</a></p>@endif
@endif
</section>
</main>
@if($dl['sender'] || $dl['courier'] || $dl['company'])
<div class="note"><strong>Installer l'application Android&nbsp;:</strong> ouvrez le fichier téléchargé sur votre téléphone ; si Android le demande, autorisez l'installation depuis votre navigateur. Empreintes SHA-256 pour vérifier les fichiers&nbsp;:
@foreach(array_merge(array_values($dl), array_values($dl32)) as $d) @if($d && $d['sha256'])<br>{{ $d['file'] }}&nbsp;: <code>{{ $d['sha256'] }}</code>@endif @endforeach
<br>Android affiche «&nbsp;application non installée&nbsp;»&nbsp;? Votre téléphone est peut-être en 32 bits&nbsp;: prenez la version «&nbsp;Ancien téléphone&nbsp;».
</div>
@endif
<footer>{{ $brand }} · Côte d'Ivoire</footer>
</body></html>
