@php($brand = \App\Support\Settings::get('identity')['brand_name'])
<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>{{ $brand }} — Livraison de colis en Côte d'Ivoire</title>
<meta name="description" content="Envoyez un colis avec un livreur proche, devenez livreur ou gérez votre entreprise de livraison.">
<style>
*{box-sizing:border-box}body{margin:0;font-family:Inter,system-ui,-apple-system,sans-serif;background:#F5F6FA;color:#191B26}
header{background:linear-gradient(120deg,#4A1640,#7A1F5C);color:#fff;padding:40px 20px 72px;text-align:center}
header h1{margin:0 0 8px;font-size:30px}header p{margin:0 auto;max-width:560px;opacity:.92;line-height:1.5}
main{max-width:1040px;margin:-48px auto 40px;padding:0 16px;display:grid;gap:16px;grid-template-columns:repeat(auto-fit,minmax(280px,1fr))}
section{background:#fff;border:1px solid #E1E4EC;border-radius:14px;padding:24px;display:flex;flex-direction:column}
.ico{width:52px;height:52px;border-radius:12px;background:#FBE8F6;display:grid;place-items:center;font-size:26px;margin-bottom:12px}
h2{margin:0 0 6px;font-size:19px}p.d{color:#626777;margin:0 0 16px;line-height:1.5;flex:1}ul{margin:0 0 18px;padding-left:18px;color:#3b3f4d;line-height:1.6}
a.b{display:block;text-align:center;text-decoration:none;font-weight:700;border-radius:10px;padding:12px;margin-top:8px}
a.p{background:#D10AA4;color:#fff}a.o{border:1.5px solid #D10AA4;color:#A1087F}a.b:focus-visible{outline:3px solid #191B26;outline-offset:2px}
footer{text-align:center;color:#626777;font-size:13px;padding:0 16px 32px}
</style></head><body>
<header><h1>{{ $brand }}</h1><p>Livraison de colis à la demande en Côte d'Ivoire. Choisissez votre espace&nbsp;: chacun a sa propre inscription et sa propre connexion.</p></header>
<main>
<section aria-labelledby="exp">
<div class="ico" aria-hidden="true">📦</div>
<h2 id="exp">Particuliers et petits commerçants</h2>
<p class="d">Envoyez un colis quand vous en avez besoin&nbsp;: proposez votre prix, un livreur proche accepte et vous suivez la course.</p>
<ul><li>Inscription simple&nbsp;: nom, téléphone, e-mail</li><li>Aucun document demandé</li><li>Vous proposez le prix et choisissez le mode de paiement</li></ul>
<a class="b p" href="/expediteur/inscription">Créer un compte expéditeur</a>
<a class="b o" href="/expediteur/connexion">Se connecter</a>
</section>
<section aria-labelledby="liv">
<div class="ico" aria-hidden="true">🛵</div>
<h2 id="liv">Livreurs</h2>
<p class="d">Livreur indépendant&nbsp;: recevez les courses proches de vous, acceptez ou proposez votre prix. Livreur salarié&nbsp;: connectez-vous avec l'invitation de votre entreprise.</p>
<ul><li>Pièces d'identité et du véhicule vérifiées</li><li>Vous choisissez quand être disponible</li><li>Suivi de vos gains</li></ul>
<a class="b p" href="/livreur/inscription">Devenir livreur</a>
<a class="b o" href="/livreur/connexion">Se connecter</a>
</section>
<section aria-labelledby="pro">
<div class="ico" aria-hidden="true">🏢</div>
<h2 id="pro">Entreprises de livraison</h2>
<p class="d">Gérez votre flotte&nbsp;: missions, livreurs, zones et tarifs, réclamations et encaissements. Candidature en ligne examinée par la plateforme.</p>
<ul><li>Dossier société examiné avant activation</li><li>Console web pour votre équipe</li><li>Vos livreurs dans l'application Livreur</li></ul>
<a class="b p" href="/pro/inscription">Inscrire mon entreprise</a>
<a class="b o" href="/pro/connexion">Se connecter</a>
</section>
</main>
<footer>{{ $brand }} · Côte d'Ivoire</footer>
</body></html>
