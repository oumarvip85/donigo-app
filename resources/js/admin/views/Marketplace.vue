<template>
  <div class="page-head"><div><h1>Place de marché</h1><p class="muted" style="margin:4px 0 0">Demandes ouvertes des particuliers et commerçants, proposées aux livreurs les plus proches.</p></div>
    <Btn kind="o" sm @click="load">Actualiser</Btn></div>
  <p v-if="error" class="alert error">{{ error }} <Btn kind="t" sm @click="load">Réessayer</Btn></p>
  <div v-else-if="!d" class="card muted">Chargement…</div>
  <template v-else>
    <div class="grid g3" style="margin-bottom:16px">
      <Kpi label="État" :value="d.settings.enabled ? 'Ouverte' : 'Fermée'" :hint="d.settings.enabled ? 'Commission ' + pct(d.settings.commission_bps) : 'Aucune demande acceptée'" />
      <Kpi label="Livreurs disponibles" :value="d.online" hint="Autorisés et en ligne" />
      <Kpi label="Demandes aujourd’hui" :value="todayTotal" :hint="Object.entries(d.today).map(([k, n]) => statusLabel(k) + ' ' + n).join(' · ') || '—'" />
    </div>

    <section class="card stack" style="margin-bottom:16px" aria-label="Réseau plateforme">
      <h2 style="margin:0;font-size:17px">Réseau plateforme (livreurs indépendants)</h2>
      <template v-if="d.network">
        <p class="small" style="margin:0"><strong>{{ d.network.name }}</strong> · <Badge :s="d.network.status" /> · Livreurs : {{ Object.entries(d.network.couriers).map(([k, n]) => statusLabel(k) + ' ' + n).join(' · ') || 'aucun' }}</p>
        <p class="small muted" style="margin:0">Les dossiers des indépendants (pièces, selfie, véhicule) se vérifient dans la console entreprise, rubrique Livreurs<template v-if="d.can_manage_network"> : <a href="/pro/livreurs">ouvrir la console</a></template><template v-else> (réservé aux administrateurs du réseau)</template>.</p>
      </template>
      <template v-else>
        <p class="small" style="margin:0">Aucun réseau : les livreurs indépendants ne peuvent pas s’inscrire. Créez-le ; vous en deviendrez administrateur et validerez les dossiers depuis la console entreprise.</p>
        <div v-if="can('partners.approve')"><Btn kind="p" sm @click="openNet">Créer le réseau plateforme</Btn></div>
      </template>
    </section>

    <section class="card stack" style="margin-bottom:16px" aria-label="Réglages">
      <div class="row between"><h2 style="margin:0;font-size:17px">Réglages</h2><span class="small muted">Version {{ d.version }}</span></div>
      <fieldset :disabled="!can('settings.update')" class="stack" style="border:0;padding:0;margin:0;min-width:0">
        <Switch v-model="v.enabled" label="Place de marché ouverte" />
        <div class="grid g3">
          <Field v-model="commissionPct" label="Commission plateforme (%)" type="number" min="0" max="50" step="0.1" :required="v.enabled" help="Prélevée sur le prix convenu, due par le livreur." :error="errors.commission_bps" />
          <Field v-model="v.min_price_xof" label="Prix minimum proposé (FCFA)" type="number" min="0" help="Vide = aucun minimum." :error="errors.min_price_xof" />
          <Field v-model="v.max_active_missions" label="Missions simultanées par livreur" type="number" min="1" max="10" :error="errors.max_active_missions" />
          <Field v-model="v.wave_seconds" label="Rediffusion aux nouveaux livreurs disponibles (s)" type="number" min="10" max="600" :error="errors.wave_seconds" />
          <Field v-model="v.offer_ttl_seconds" label="Durée d’une offre (s)" type="number" min="15" max="900" :error="errors.offer_ttl_seconds" />
          <Field v-model="v.max_radius_km" label="Rayon de diffusion (km)" help="Tous les livreurs disponibles du rayon reçoivent la demande, du plus proche au plus éloigné." type="number" min="1" max="200" :error="errors.max_radius_km" />
          <Field v-model="v.gps_stale_minutes" label="Position GPS valable (min)" type="number" min="1" max="60" :error="errors.gps_stale_minutes" />
          <Field v-model="v.search_minutes" label="Durée de recherche immédiate (min)" type="number" min="2" max="240" :error="errors.search_minutes" />
          <Field v-model="v.booking_min_minutes" label="Délai minimum d’une réservation (min)" type="number" min="15" max="10080" :error="errors.booking_min_minutes" />
          <Field v-model="remindersText" label="Rappels avant réservation (min, séparés par des virgules)" placeholder="60, 15" :error="errors.reminder_minutes || errors['reminder_minutes.0']" />
        </div>
        <h3 style="margin:8px 0 0;font-size:15px">Diffusion par distance (demandes immédiates)</h3>
        <Switch v-model="v.ring_enabled" label="Proposer d’abord aux livreurs les plus proches, puis élargir" />
        <div v-if="v.ring_enabled" class="grid g3">
          <Field v-model="v.ring_start_km" label="Premier cercle (km)" type="number" min="0.2" max="50" step="0.1" help="Seuls les livreurs disponibles à cette distance du point de collecte sonnent d’abord." :error="errors.ring_start_km" />
          <Field v-model="v.ring_step_km" label="Élargissement à chaque étape (km)" type="number" min="0.2" max="50" step="0.1" :error="errors.ring_step_km" />
          <Field v-model="v.ring_seconds" label="Durée de chaque étape (s)" type="number" min="10" max="300" help="Sans réponse pendant ce temps, le cercle s’élargit. Les livreurs déjà sollicités gardent la demande." :error="errors.ring_seconds" />
        </div>
        <p v-if="v.ring_enabled" class="small muted" style="margin:0">{{ ringText }}</p>
        <h3 style="margin:8px 0 0;font-size:15px">Article payé à la livraison</h3>
        <div class="grid g3">
          <Field v-model="v.article_remit_hours" label="Délai de remise au vendeur (heures)" type="number" min="0" max="720" help="Après ce délai, un livreur qui n’a pas remis la somme d’un article ne peut plus prendre de course. 0 = pas de blocage." :error="errors.article_remit_hours" />
        </div>
        <h3 style="margin:8px 0 0;font-size:15px">Envoi groupé (plusieurs colis, un seul livreur)</h3>
        <div class="grid g3">
          <Field v-model="v.group_max_stops" label="Nombre maximum de colis par envoi" type="number" min="2" max="30" :error="errors.group_max_stops" />
        </div>
        <div class="stack" style="gap:4px">
          <span class="small"><strong>Véhicules autorisés</strong> <span class="muted">(aucun coché = tous)</span></span>
          <div class="row" style="gap:16px;flex-wrap:wrap">
            <label v-for="(label, code) in d.vehicles || {}" :key="code" class="check small"><input v-model="v.group_vehicles" type="checkbox" :value="code" />{{ label }}</label>
          </div>
          <p v-if="errors.group_vehicles" class="small" style="color:var(--error);margin:0">{{ errors.group_vehicles }}</p>
        </div>
        <div v-if="can('settings.update')"><Btn kind="p" @click="confirmSave = true">Enregistrer…</Btn></div>
      </fieldset>
    </section>

    <section class="card" style="margin-bottom:16px" aria-label="Sommes d’articles à remettre">
      <h2 style="margin:0 0 4px;font-size:17px">Sommes d’articles à remettre aux vendeurs</h2>
      <p class="small muted" style="margin:0 0 12px">Encaissées par les livreurs auprès des destinataires, pas encore confirmées par les vendeurs.<template v-if="(d.articles || []).length"> Total : <strong>{{ fmt.xof(articlesTotal) }}</strong></template></p>
      <DataTable :cols="artCols" :rows="d.articles || []" empty-text="Aucune somme en attente.">
        <template #c-status="{ row }">{{ row.status === 'handed' ? 'Remise déclarée par le livreur' : (row.disputed_at ? 'Non reçue selon le vendeur' : 'À remettre') }}</template>
      </DataTable>
    </section>

    <section class="card" aria-label="Dernières demandes">
      <h2 style="margin:0 0 12px;font-size:17px">Dernières demandes</h2>
      <DataTable :cols="cols" :rows="d.requests" empty-text="Aucune demande pour le moment.">
        <template #c-status="{ row }"><Badge :s="row.status" /></template>
        <template #c-shipment_status="{ row }"><Badge v-if="row.shipment_status" :s="row.shipment_status" /><span v-else>—</span></template>
        <template #c-diag="{ row }"><Btn kind="t" sm :aria-label="'Diagnostic de diffusion ' + row.reference" @click="openDiag(row)">Diagnostic</Btn></template>
      </DataTable>
    </section>
  </template>

  <Confirm v-if="confirmSave" title="Changement sensible" :danger="false" confirm-label="Confirmer et enregistrer" :busy="busy" @close="confirmSave = false" @confirm="save">
    <p>Ces réglages s’appliquent immédiatement à toutes les demandes ouvertes et aux gains des livreurs. Le changement est journalisé.</p>
  </Confirm>

  <Modal v-if="diag" :title="'Diffusion ' + (diag.reference || '')" @close="diag = null">
    <p v-if="diagError" class="alert error">{{ diagError }}</p>
    <div v-else-if="!diag.offers" class="muted">Chargement…</div>
    <div v-else class="stack">
      <p class="small" style="margin:0">{{ diag.route }} · <Badge :s="diag.status" /> · Push {{ diag.push_enabled ? 'configuré' : 'non configuré' }}</p>
      <p class="small" style="margin:0">Éligibles maintenant (non encore sollicités) : <strong>{{ diag.eligible_now }}</strong><template v-if="diag.eligible_now"> ({{ basisText(diag.eligible_by_basis) }})</template> · Offres envoyées : <strong>{{ diag.offers_count }}</strong> · Push : {{ basisText(diag.push_by_status, PUSH) || 'aucun' }}</p>
      <p v-if="diag.ring" class="small" style="margin:0">Cercle actuel : <strong>{{ (diag.ring.radius_m / 1000).toLocaleString('fr-FR') }} km</strong> (étape {{ diag.ring.wave }}){{ diag.ring.final ? ' · rayon maximum atteint' : '' }}</p>
      <p class="small muted" style="margin:0">« Accepté par FCM » signifie transmis à Google, pas affiché sur le téléphone. « Zone » : position non récente, proximité non vérifiée.</p>
      <DataTable :cols="diagCols" :rows="diag.offers" empty-text="Aucune offre envoyée.">
        <template #c-status="{ row }"><Badge :s="row.status" /></template>
        <template #c-pushes="{ row }"><span v-if="!row.pushes.length" class="muted">Aucun téléphone inscrit</span>
          <span v-for="(p, i) in row.pushes" :key="i" class="small" style="display:block">{{ PUSH[p.status] || p.status }}<template v-if="p.error_code"> · {{ p.error_code }}</template><template v-if="p.retry_count"> · {{ p.retry_count }} reprise(s)</template><template v-if="p.opened_at"> · ouverte {{ fmt.dt(p.opened_at) }}</template><template v-if="p.device"> · app {{ p.device.app_version || '?' }}<template v-if="p.device.notifications_allowed === false"> · notifications refusées</template></template></span></template>
      </DataTable>
    </div>
    <template #foot><Btn kind="o" @click="diag = null">Fermer</Btn><Btn kind="p" @click="openDiag(diag)">Actualiser</Btn></template>
  </Modal>

  <Modal v-if="net" title="Créer le réseau plateforme" @close="net = null">
    <form class="stack" @submit.prevent="createNet">
      <Field v-model="net.trade_name" label="Nom commercial" required :error="errors.trade_name" />
      <Field v-model="net.legal_name" label="Raison sociale" required :error="errors.legal_name" />
      <Field v-model="net.city" label="Ville" required :error="errors.city" />
      <Field v-model="net.contact_email" label="E-mail de contact" type="email" required :error="errors.contact_email" />
      <Field v-model="net.contact_phone" label="Téléphone" placeholder="+225XXXXXXXXXX" required :error="errors.contact_phone" />
    </form>
    <template #foot><Btn kind="o" @click="net = null">Annuler</Btn><Btn kind="p" :loading="busy" @click="createNet">Créer</Btn></template>
  </Modal>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { get, post, put, fmt } from '../api.js';
import { can, Btn, Badge, Field, Switch, Kpi, Modal, Confirm, DataTable, statusLabel, useAction } from '../ui.js';

const d = ref(null), error = ref(''), v = reactive({}), commissionPct = ref(null), remindersText = ref(''), confirmSave = ref(false), net = ref(null);
const { busy, errors, run } = useAction();
const pct = (bps) => (bps === null || bps === undefined ? '—' : (bps / 100).toLocaleString('fr-FR') + ' %');
const MODES = { cash_pickup: 'Payé à la collecte', cash_delivery: 'Payé à la livraison', prepaid: 'Prépayé' };
const cols = [
  { key: 'reference', label: 'Réf.' }, { key: 'created_at', label: 'Créée', fmt: (x) => fmt.dt(x) }, { key: 'mode', label: 'Type', fmt: (x) => (x === 'scheduled' ? 'Réservation' : 'Immédiate') },
  { key: 'route', label: 'Trajet' }, { key: 'proposed_price_xof', label: 'Proposé', right: true, fmt: (x) => fmt.xof(x) }, { key: 'agreed_price_xof', label: 'Convenu', right: true, fmt: (x) => (x ? fmt.xof(x) : '—') },
  { key: 'payment_mode', label: 'Paiement', fmt: (x) => MODES[x] || x }, { key: 'offers', label: 'Offres', right: true }, { key: 'status', label: 'Demande' }, { key: 'shipment_status', label: 'Livraison' },
  { key: 'article_xof', label: 'Article', right: true, fmt: (x) => (x ? fmt.xof(x) : '—') }, { key: 'article_status', label: 'Somme article', fmt: (x) => (x ? ART[x] || x : '—') },
  { key: 'diag', label: '' },
];
const ART = { expected: 'À encaisser', collected: 'À remettre', handed: 'Remise déclarée', remitted: 'Reçue par le vendeur', cancelled: 'Sans objet' };
const artCols = [
  { key: 'reference', label: 'Course' }, { key: 'delivered_at', label: 'Livrée', fmt: (x) => fmt.dt(x) }, { key: 'amount_xof', label: 'Montant', right: true, fmt: (x) => fmt.xof(x) },
  { key: 'courier', label: 'Livreur' }, { key: 'courier_phone', label: 'Tél. livreur' }, { key: 'seller', label: 'Vendeur' }, { key: 'seller_phone', label: 'Tél. vendeur' }, { key: 'status', label: 'État' },
];
const ringText = computed(() => {
  const a = Number(v.ring_start_km) || 0, b = Number(v.ring_step_km) || 0, t = Number(v.ring_seconds) || 0, max = Number(v.max_radius_km) || 0;
  if (!a || !b || !t || !max) return '';
  const steps = [];
  for (let r = a, i = 0; i < 6 && r < max; r += b, i++) steps.push(r.toLocaleString('fr-FR') + ' km à ' + (i * t) + ' s');
  const n = Math.max(0, Math.ceil((max - a) / b));
  return 'Exemple : ' + steps.join(', ') + (steps.length ? ', … ' : '') + 'rayon maximum ' + max.toLocaleString('fr-FR') + ' km atteint après ' + Math.round((n * t) / 60 * 10) / 10 + ' min. Les livreurs sans position récente (ciblés par zone) sont sollicités au rayon maximum.';
});
const articlesTotal = computed(() => (d.value?.articles || []).reduce((a, x) => a + Number(x.amount_xof), 0));
const PUSH = { queued: 'En file', sending: 'Envoi', fcm_accepted: 'Accepté par FCM', retry_wait: 'Nouvel essai prévu', failed_permanent: 'Échec', expired: 'Expiré', gps: 'GPS', zone: 'Zone' };
const diagCols = [
  { key: 'courier', label: 'Livreur' }, { key: 'basis', label: 'Base', fmt: (x) => PUSH[x] || '—' }, { key: 'distance_m', label: 'Distance', right: true, fmt: (x) => (x === null ? 'non vérifiée' : (x / 1000).toLocaleString('fr-FR', { maximumFractionDigits: 1 }) + ' km') },
  { key: 'created_at', label: 'Envoyée', fmt: (x) => fmt.dt(x) }, { key: 'status', label: 'Offre' }, { key: 'pushes', label: 'Push par téléphone' },
];
const diag = ref(null), diagError = ref('');
const basisText = (o, labels = PUSH) => Object.entries(o || {}).map(([k, n]) => (labels[k] || k) + ' ' + n).join(' · ');
async function openDiag(row) {
  diagError.value = '';
  diag.value = { reference: row.reference, id: row.id };
  try { diag.value = (await get('/platform/marketplace/requests/' + row.id + '/dispatch')).data; } catch (e) { diagError.value = e.message; }
}
const todayTotal = computed(() => Object.values(d.value?.today || {}).reduce((a, n) => a + Number(n), 0));
function apply(x) {
  d.value = x;
  Object.assign(v, JSON.parse(JSON.stringify(x.settings)));
  if (!Array.isArray(v.group_vehicles)) v.group_vehicles = [];
  commissionPct.value = x.settings.commission_bps === null ? null : x.settings.commission_bps / 100;
  remindersText.value = (x.settings.reminder_minutes || []).join(', ');
}
async function load() { error.value = ''; try { apply((await get('/platform/marketplace')).data); } catch (e) { error.value = e.message; } }
async function save() {
  const body = { ...v, version: d.value.version, confirm_sensitive: true,
    commission_bps: commissionPct.value === null || commissionPct.value === '' ? null : Math.round(commissionPct.value * 100),
    reminder_minutes: remindersText.value.split(',').map((x) => x.trim()).filter(Boolean).map(Number) };
  try { await run(() => put('/platform/settings/marketplace', body), { success: 'Réglages enregistrés.' }); await load(); } catch {} finally { confirmSave.value = false; }
}
function openNet() { errors.value = {}; net.value = { trade_name: '', legal_name: '', city: 'Abidjan', contact_email: '', contact_phone: '+225' }; }
async function createNet() { try { await run(() => post('/platform/marketplace/network', net.value), { success: 'Réseau plateforme créé.' }); net.value = null; await load(); } catch {} }
onMounted(load);
</script>
