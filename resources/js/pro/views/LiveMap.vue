<template>
  <div class="head-row">
    <p class="muted small" style="margin:0">Dernière synchronisation : {{ d ? fmt.dt(d.synced_at) : '…' }} · actualisation automatique toutes les 10 s · position considérée obsolète après {{ d?.stale_minutes ?? '…' }} min</p>
    <div class="page-actions"><Btn kind="o" :loading="loading" @click="load">Actualiser</Btn></div>
  </div>
  <div v-if="d && !d.maps_configured" class="alert alert-info">Fond de carte et itinéraires : fournisseur cartographique BLOQUÉ (non configuré). Les positions GPS réelles sont affichées sur un plan schématique sans fond.</div>
  <div class="filters card">
    <Field v-model="f.zone" label="Zone" :options="(d?.zones || []).map(z => ({ value: z, label: z }))" placeholder="Toutes" />
    <Field v-model="f.status" label="Statut" :options="statusOpts" placeholder="Tous" />
    <Field v-model="f.vehicle" label="Véhicule" :options="vehicles" placeholder="Tous" />
    <Field v-model="f.service" label="Service" :options="[{ value: 'planned', label: 'Planifiée' }, { value: 'standard', label: 'Standard' }, { value: 'express', label: 'Express' }]" placeholder="Tous" />
  </div>
  <div v-if="error" class="card empty" role="alert"><p>{{ error }}</p><Btn kind="o" @click="load">Réessayer</Btn></div>
  <div v-else class="split">
    <div class="mapbox" aria-label="Plan schématique des positions">
      <svg :viewBox="vb" role="img" aria-label="Positions des livreurs et missions" @wheel.prevent="wheel">
        <rect x="-10" y="-10" width="1020" height="1020" fill="#EEF0F5" />
        <g stroke="#DDE0E8"><line v-for="i in 9" :key="'v' + i" :x1="i * 100" :x2="i * 100" y1="0" y2="1000" /><line v-for="i in 9" :key="'h' + i" :y1="i * 100" :y2="i * 100" x1="0" x2="1000" /></g>
        <g v-for="m in missionsShown" :key="m.id" :opacity="sel && sel !== m.id ? .35 : 1" style="cursor:pointer" @click="sel = m.id">
          <line v-if="m.o && m.d" :x1="px(m.o)[0]" :y1="px(m.o)[1]" :x2="px(m.d)[0]" :y2="px(m.d)[1]" stroke="#626777" stroke-dasharray="6 6" :stroke-width="2 * k" />
          <circle v-if="m.o" :cx="px(m.o)[0]" :cy="px(m.o)[1]" :r="7 * k" fill="#fff" :stroke="m.incident_open ? '#B42336' : '#2458A6'" :stroke-width="3 * k"><title>Collecte {{ m.reference }}</title></circle>
          <rect v-if="m.d" :x="px(m.d)[0] - 7 * k" :y="px(m.d)[1] - 7 * k" :width="14 * k" :height="14 * k" :fill="m.incident_open ? '#B42336' : m.late ? '#805500' : '#2458A6'"><title>Destination {{ m.reference }}</title></rect>
        </g>
        <g v-for="m in tracked" :key="'g' + m.id" :opacity="sel && sel !== m.id ? .35 : 1" style="cursor:pointer" @click="sel = m.id" :transform="`translate(${px([m.gps.lat, m.gps.lng]).join(',')}) rotate(${m.gps.bearing_deg || 0})`">
          <circle :r="12 * k" :fill="FCOL[m.gps.freshness]" stroke="#fff" :stroke-width="3 * k" /><path :d="`M0,${-8 * k} L${6 * k},${6 * k} L0,${3 * k} L${-6 * k},${6 * k} Z`" fill="#fff" />
          <title>{{ m.reference }} · {{ m.courier }} · {{ FTXT[m.gps.freshness] }}</title>
        </g>
        <g v-for="c in d?.couriers || []" :key="c.id" style="cursor:pointer" :opacity="sel && sel !== c.id ? .4 : 1" @click="sel = c.id">
          <circle :cx="px([c.lat, c.lng])[0]" :cy="px([c.lat, c.lng])[1]" :r="11 * k" :fill="c.stale ? '#8A8F9C' : '#4A1640'" stroke="#fff" :stroke-width="3 * k" />
          <text :x="px([c.lat, c.lng])[0] + 14 * k" :y="px([c.lat, c.lng])[1] + 4 * k" :font-size="13 * k" fill="#191B26">{{ c.name }}</text>
        </g>
      </svg>
      <div class="tools"><button aria-label="Zoomer" @click="zoom(0.7)">+</button><button aria-label="Dézoomer" @click="zoom(1 / 0.7)">−</button><button aria-label="Recentrer" @click="view = { x: 0, y: 0, s: 1000 }">⌖</button></div>
      <div class="legend card" style="position:absolute;left:10px;bottom:10px;padding:8px 12px">
        <span><i style="background:#087D5D;border-radius:50%"></i>Mission : GPS en direct</span><span><i style="background:#B86E00;border-radius:50%"></i>Position retardée</span><span><i style="background:#B42336;border-radius:50%"></i>Suivi perdu</span><span><i style="background:#4A1640;border-radius:50%"></i>Livreur (GPS récent)</span><span><i style="background:#8A8F9C;border-radius:50%"></i>GPS obsolète</span>
        <span><i style="background:#fff;border:2px solid #2458A6;border-radius:50%"></i>Collecte</span><span><i style="background:#2458A6"></i>Destination</span><span><i style="background:#805500"></i>En retard</span><span><i style="background:#B42336"></i>Incident</span>
      </div>
      <div v-if="d && !d.couriers.length && !located.length" class="card" style="position:absolute;left:50%;top:40%;transform:translate(-50%,-50%);text-align:center">Aucun livreur en service ni mission géolocalisée.</div>
    </div>
    <section class="card stack">
      <Field v-model="q" label="Rechercher" type="search" placeholder="Référence ou livreur" />
      <Tabs v-model="tab" :tabs="[{ value: 'missions', label: 'Missions (' + missionsList.length + ')' }, { value: 'couriers', label: 'Livreurs (' + couriersList.length + ')' }]" label="Liste" />
      <div class="list-scroll">
        <template v-if="tab === 'missions'">
          <div v-if="!missionsList.length" class="empty small">Aucune mission active.</div>
          <div v-for="m in missionsList" :key="m.id" :class="['pick', { sel: sel === m.id }]" @click="sel = m.id">
            <div class="row between"><strong>{{ m.reference }}</strong><Badge :s="m.status" :label="m.status_label" /></div>
            <div class="small">{{ m.origin }} → {{ m.destination }}</div>
            <div class="small muted">{{ m.courier || 'Non attribuée' }} · échéance {{ fmt.dt(m.due_at) }} <span v-if="!m.o && !m.d">· non géolocalisée</span></div>
            <div v-if="m.gps" class="small" :style="{ color: FCOL[m.gps.freshness] }">{{ FTXT[m.gps.freshness] }}<template v-if="m.gps.age_s != null"> · il y a {{ m.gps.age_s < 60 ? m.gps.age_s + ' s' : Math.floor(m.gps.age_s / 60) + ' min' }}</template><template v-if="m.gps.remaining_s != null"> · reste ~{{ Math.max(1, Math.ceil(m.gps.remaining_s / 60)) }} min ({{ m.gps.remaining_m < 1000 ? Math.round(m.gps.remaining_m) + ' m' : (m.gps.remaining_m / 1000).toLocaleString('fr-FR', { maximumFractionDigits: 1 }) + ' km' }}, estimation)</template><strong v-if="m.gps.off_route"> · hors itinéraire</strong></div>
            <div v-if="sel === m.id" class="row" style="margin-top:8px"><Btn kind="p" sm :to="'/pro/missions/' + m.id">Voir mission</Btn><Btn v-if="!m.courier && can('missions.assign')" kind="o" sm :to="'/pro/missions/' + m.id + '/attribution'">Attribuer</Btn></div>
          </div>
        </template>
        <template v-else>
          <div v-if="!couriersList.length" class="empty small">Aucun livreur en service.</div>
          <div v-for="c in couriersList" :key="c.id" :class="['pick', { sel: sel === c.id }]" @click="sel = c.id">
            <div class="row between"><strong>{{ c.name }}</strong><span :class="['badge', c.stale ? 'b-warn' : 'b-success']">{{ c.stale ? 'GPS obsolète' : 'GPS récent' }}</span></div>
            <div class="small muted">{{ VEH[c.vehicle] || '—' }} · {{ c.active_missions }} mission(s) · position {{ fmt.dt(c.at) }} (± {{ c.accuracy_m ?? '?' }} m)</div>
            <div v-if="sel === c.id" style="margin-top:8px"><Btn kind="o" sm :to="'/pro/livreurs/' + c.id">Fiche livreur</Btn></div>
          </div>
        </template>
      </div>
    </section>
  </div>
</template>

<script setup>
import { ref, reactive, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import { get, fmt, qs } from '../../admin/api.js';
import { can, Btn, Field, Badge, Tabs } from '../../admin/ui.js';

import { VEH } from '../../admin/vehicles.js';
const vehicles = computed(() => Object.entries(VEH).map(([value, label]) => ({ value, label })));
const statusOpts = [['ASSIGNED', 'Assigné'], ['EN_ROUTE_PICKUP', 'En collecte'], ['COLLECTED', 'Collecté'], ['EN_ROUTE_DROPOFF', 'En livraison'], ['FAILED_ATTEMPT', 'Tentative échouée'], ['RETURNING', 'Retour en cours']].map(([value, label]) => ({ value, label }));
const f = reactive({ zone: '', status: '', vehicle: '', service: '' });
const d = ref(null), loading = ref(false), error = ref(''), q = ref(''), tab = ref('missions'), sel = ref(null);
const view = ref({ x: 0, y: 0, s: 1000 });
const vb = computed(() => `${view.value.x} ${view.value.y} ${view.value.s} ${view.value.s * 0.52}`);
const k = computed(() => view.value.s / 1000);

async function load() {
  loading.value = true; error.value = '';
  try { d.value = await get('/tenant/map' + qs(f)); } catch (e) { if (e.status !== 401) error.value = e.message; } finally { loading.value = false; }
}
watch(f, load, { deep: true });
const FCOL = { live: '#087D5D', delayed: '#B86E00', last_known: '#805500', lost: '#B42336', none: '#8A8F9C' };
const FTXT = { live: 'GPS en direct', delayed: 'Position retardée', last_known: 'Dernière position connue', lost: 'Suivi GPS perdu', none: 'Aucune position' };
const tracked = computed(() => (d.value?.missions || []).filter((m) => m.gps?.lat != null));
const located = computed(() => (d.value?.missions || []).filter((m) => m.o || m.d));
const missionsShown = located;
const bounds = computed(() => {
  const pts = [...(d.value?.couriers || []).map((c) => [c.lat, c.lng]), ...tracked.value.map((m) => [m.gps.lat, m.gps.lng]), ...located.value.flatMap((m) => [m.o, m.d].filter(Boolean))];
  if (!pts.length) return { la0: 5.2, la1: 5.5, ln0: -4.2, ln1: -3.8 };
  let la0 = Math.min(...pts.map((p) => p[0])), la1 = Math.max(...pts.map((p) => p[0])), ln0 = Math.min(...pts.map((p) => p[1])), ln1 = Math.max(...pts.map((p) => p[1]));
  const pad = Math.max(0.005, (la1 - la0) * 0.15, (ln1 - ln0) * 0.15);
  return { la0: la0 - pad, la1: la1 + pad, ln0: ln0 - pad, ln1: ln1 + pad };
});
function px([lat, lng]) {
  const b = bounds.value, span = Math.max(b.la1 - b.la0, (b.ln1 - b.ln0) * 0.52);
  return [((lng - b.ln0) / (span / 0.52)) * 1000, ((b.la1 - lat) / span) * 520];
}
function zoom(fct) { const v = view.value, c = [v.x + v.s / 2, v.y + (v.s * 0.52) / 2], s = Math.min(1000, Math.max(80, v.s * fct)); view.value = { s, x: c[0] - s / 2, y: c[1] - (s * 0.52) / 2 }; }
function wheel(e) { zoom(e.deltaY < 0 ? 0.85 : 1 / 0.85); }
const match = (t) => !q.value || t.toLowerCase().includes(q.value.toLowerCase());
const missionsList = computed(() => (d.value?.missions || []).filter((m) => match(m.reference + ' ' + (m.courier || ''))));
const couriersList = computed(() => (d.value?.couriers || []).filter((c) => match(c.name || '')));
let t;
onMounted(() => { load(); t = setInterval(load, 10000); });
onBeforeUnmount(() => clearInterval(t));
</script>
