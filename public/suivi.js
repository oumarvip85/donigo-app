/* Page de suivi du destinataire DoniGo (lien secret). Aucune position GPS. */
(function(){
var app=document.getElementById('app'),token=app.dataset.token,timer=null,last=null;
function esc(s){return String(s==null?'':s).replace(/[&<>"']/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]})}
function hm(iso){if(!iso)return'';var d=new Date(iso);return d.toLocaleString('fr-FR',{day:'2-digit',month:'short',hour:'2-digit',minute:'2-digit'})}
function hour(iso){return new Date(iso).toLocaleTimeString('fr-FR',{hour:'2-digit',minute:'2-digit'})}
function render(d){
 var h='<div class="card"><div class="ref">Envoi '+esc(d.reference)+(d.sender?' · de '+esc(d.sender):'')+'</div><div class="state" id="state">'+esc(d.label)+'</div>';
 if(d.recipient)h+='<div class="muted">Pour '+esc(d.recipient)+'</div>';
 if(d.station)h+='<div class="muted">Retrait en gare'+(d.station.company?' : '+esc(d.station.company):'')+(d.station.city?' ('+esc(d.station.city)+')':'')+'</div>';
 else if(d.dropoff&&(d.dropoff.label||d.dropoff.commune))h+='<div class="muted">'+esc(d.dropoff.label||d.dropoff.commune)+'</div>';
 if(d.eta)h+='<div class="eta"><div><b>'+d.eta.minutes+' min</b>restantes</div>'+(d.eta.distance_km!=null?'<div><b>'+String(d.eta.distance_km).replace('.',',')+' km</b>restants</div>':'')+'<div><b>'+hour(d.eta.arrive_at)+'</b>arrivée estimée</div></div>';
 if(d.courier)h+='<p class="muted" style="margin:12px 0 0">Livreur : '+esc(d.courier.name)+(d.courier.vehicle?' · '+esc(d.courier.vehicle):'')+'</p>';
 h+='</div>';
 if(d.to_pay){var f=function(x){return Number(x).toLocaleString('fr-FR').replace(/\u202f|\u00a0/g,' ')+' F CFA'};h+='<div class="card pay" id="pay"><h2>À remettre au livreur</h2><div class="amount">'+f(d.to_pay.total_xof)+'</div>'+(d.to_pay.article_xof&&d.to_pay.delivery_xof?'<div class="muted">Article '+f(d.to_pay.article_xof)+' + livraison '+f(d.to_pay.delivery_xof)+'</div>':(d.to_pay.article_xof?'<div class="muted">Prix de l’article, payé à la livraison</div>':'<div class="muted">Frais de livraison, payés à la livraison</div>'))+'<div class="muted">À payer au livreur à la réception du colis.</div></div>'}
 if(d.delivery_code)h+='<div class="card code" id="code"><h2>Code de remise</h2><div class="digits">'+esc(d.delivery_code)+'</div><div class="muted">Donnez ce code au livreur seulement quand vous avez le colis en main.</div></div>';
 h+='<div class="card"><h2>Étapes</h2><ol>';
 d.steps.forEach(function(s){h+='<li class="'+(s.done?'done':'')+'"><span class="dot"></span><span><span class="t">'+esc(s.label)+'</span>'+(s.done&&s.at?'<br><span class="at">'+hm(s.at)+'</span>':'')+'</span></li>'});
 h+='</ol></div>';
 if(!d.finished)h+='<p class="muted" style="text-align:center">Mis à jour automatiquement · '+hour(d.updated_at)+'</p>';
 app.innerHTML=h;
}
function fail(msg){app.innerHTML='<div class="card err" id="error"><div class="state">Suivi indisponible</div><p class="muted">'+esc(msg)+'</p></div>'}
function load(){
 clearTimeout(timer);
 fetch('/api/v1/suivi/'+encodeURIComponent(token),{headers:{Accept:'application/json'},cache:'no-store'}).then(function(r){return r.json().then(function(j){return{ok:r.ok,status:r.status,j:j}})}).then(function(x){
  if(!x.ok){if(x.status===404){fail((x.j.error&&x.j.error.message)||'Lien de suivi invalide ou expiré.');return}throw 0}
  last=x.j.data;render(last);if(last.refresh_s>0)timer=setTimeout(load,last.refresh_s*1000);
 }).catch(function(){if(!last)fail('Connexion impossible. Vérifiez votre réseau.');timer=setTimeout(load,30000)});
}
document.addEventListener('visibilitychange',function(){if(document.hidden)clearTimeout(timer);else if(!last||last.refresh_s>0)load()});
load();
})();
