<template>
  <div class="page-head"><div><h1>Suivi en direct</h1><p class="muted" style="margin:4px 0 0">Missions en cours : dernière position GPS du livreur, fraîcheur, distance et temps restants estimés, écarts d’itinéraire.</p></div>
    <Btn kind="o" sm :loading="loading" @click="load">Actualiser</Btn></div>
  <p v-if="error" class="alert error">{{ error }} <Btn kind="t" sm @click="load">Réessayer</Btn></p>
  <div v-else-if="!d" class="card muted">Chargement…</div>
  <template v-else>
    <div class="grid g3" style="margin-bottom:16px">
      <Kpi label="Missions suivies" :value="d.summary.total" :hint="'Temps réel ' + (d.realtime ? 'actif (Firebase)' : 'non configuré : instantanés') + ' · synchro ' + fmt.dt(d.synced_at)" />
      <Kpi label="GPS en direct (≤ 15 s)" :value="d.summary.live" :hint="'Retardé ' + d.summary.delayed + ' · dernière position connue ' + d.summary.last_known" />
      <Kpi label="À surveiller" :value="d.summary.lost + d.summary.none + d.summary.off_route" :hint="'Suivi perdu (> 60 s) ' + d.summary.lost + ' · sans position ' + d.summary.none + ' · hors itinéraire ' + d.summary.off_route" />
    </div>
    <div class="trk-split">
      <div class="trk-map" aria-label="Plan schématique des missions suivies">
        <svg :viewBox="'0 0 1000 520'" role="img" aria-label="Positions GPS des livreurs en mission">
          <rect width="1000" height="520" fill="#EEF0F5" />
          <g stroke="#DDE0E8"><line v-for="i in 9" :key="'v' + i" :x1="i * 100" :x2="i * 100" y1="0" y2="520" /><line v-for="i in 5" :key="'h' + i" :y1="i * 100" :y2="i * 100" x1="0" x2="1000" /></g>
          <g v-for="m in shown" :key="m.id" :opacity="sel && sel !== m.id ? .3 : 1" style="cursor:pointer" @click="sel = m.id">
            <circle v-if="m.o" :cx="px(m.o)[0]" :cy="px(m.o)[1]" r="6" fill="#fff" stroke="#2458A6" stroke-width="3"><title>Collecte {{ m.reference }}</title></circle>
            <rect v-if="m.d" :x="px(m.d)[0] - 6" :y="px(m.d)[1] - 6" width="12" height="12" fill="#2458A6"><title>Livraison {{ m.reference }}</title></rect>
            <line v-if="m.gps?.lat != null && target(m)" :x1="px([m.gps.lat, m.gps.lng])[0]" :y1="px([m.gps.lat, m.gps.lng])[1]" :x2="px(target(m))[0]" :y2="px(target(m))[1]" stroke="#8A8F9C" stroke-dasharray="4 5" stroke-width="1.5" />
            <g v-if="m.gps?.lat != null" :transform="`translate(${px([m.gps.lat, m.gps.lng]).join(',')}) rotate(${m.gps.bearing_deg || 0})`">
              <circle r="13" :fill="COLOR[m.gps.freshness]" stroke="#fff" stroke-width="3" />
              <path d="M0,-8 L6,6 L0,3 L-6,6 Z" fill="#fff" />
              <title>{{ m.reference }} · {{ m.courier }} · GPS {{ age(m.gps.age_s) }}</title>
            </g>
          </g>
        </svg>
        <div class="trk-legend card">
          <span v-for="(c, k) in COLOR" :key="k"><i :style="{ background: c }"></i>{{ FRESH[k] }}</span>
          <span><i style="background:#fff;border:2px solid #2458A6;border-radius:50%"></i>Collecte</span><span><i style="background:#2458A6"></i>Livraison</span>
        </div>
        <div v-if="!d.data.length" class="card trk-empty">Aucune mission en cours.</div>
      </div>
      <section class="card stack">
        <Field v-model="q" label="Rechercher" type="search" placeholder="Référence, livreur ou partenaire" />
        <div class="trk-list">
          <div v-for="m in list" :key="m.id" :class="['trk-pick', { sel: sel === m.id }]" @click="sel = m.id">
            <div class="row between"><strong>{{ m.reference }}</strong><Badge :s="m.status" /></div>
            <div class="small">{{ m.courier || '—' }}<template v-if="m.company"> · {{ m.company }}</template></div>
            <div class="small" :style="{ color: COLOR[m.gps?.freshness || 'none'] }">{{ FRESH[m.gps?.freshness || 'none'] }}<template v-if="m.gps?.age_s != null"> · {{ age(m.gps.age_s) }}</template><template v-if="m.gps?.quality && m.gps.quality !== 'good'"> · précision {{ m.gps.quality === 'approximate' ? 'approximative' : 'faible' }} (± {{ Math.round(m.gps.accuracy_m || 0) }} m)</template></div>
            <div class="small muted">
              <template v-if="m.gps?.remaining_s != null">Reste ~{{ Math.max(1, Math.ceil(m.gps.remaining_s / 60)) }} min · {{ km(m.gps.remaining_m) }} (estimation sans trafic)</template>
              <template v-else-if="m.gps?.route_error">Itinéraire indisponible ({{ m.gps.route_error }})</template>
              <template v-else>Pas d’estimation (attente sur place ou itinéraire en calcul)</template>
              <strong v-if="m.gps?.off_route" style="color:#B42336"> · hors itinéraire</strong>
            </div>
          </div>
          <div v-if="!list.length" class="empty small">Aucun résultat.</div>
        </div>
      </section>
    </div>
  </template>
</template>

<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import { get, fmt } from '../api.js';
import { Btn, Badge, Field, Kpi } from '../ui.js';

const COLOR = { live: '#087D5D', delayed: '#B86E00', last_known: '#805500', lost: '#B42336', none: '#8A8F9C' };
const FRESH = { live: 'GPS en direct', delayed: 'Position retardée', last_known: 'Dernière position connue', lost: 'Suivi perdu', none: 'Aucune position' };
const d = ref(null), error = ref(''), loading = ref(false), q = ref(''), sel = ref(null);

async function load() {
  loading.value = true;
  try { d.value = await get('/platform/tracking/live'); error.value = ''; } catch (e) { if (e.status !== 401) error.value = e.message; } finally { loading.value = false; }
}
const age = (s) => (s < 60 ? `il y a ${s} s` : s < 3600 ? `il y a ${Math.floor(s / 60)} min` : `il y a ${Math.floor(s / 3600)} h`);
const km = (m) => (m == null ? '—' : m < 1000 ? `${Math.round(m)} m` : `${(m / 1000).toLocaleString('fr-FR', { maximumFractionDigits: 1 })} km`);
const target = (m) => (m.gps?.leg === 'dropoff' ? m.d : m.gps?.leg === 'pickup' ? m.o : null);
const shown = computed(() => (d.value?.data || []).filter((m) => m.o || m.d || m.gps?.lat != null));
const list = computed(() => (d.value?.data || []).filter((m) => !q.value || `${m.reference} ${m.courier || ''} ${m.company || ''}`.toLowerCase().includes(q.value.toLowerCase())));
const bounds = computed(() => {
  const pts = shown.value.flatMap((m) => [m.o, m.d, m.gps?.lat != null ? [m.gps.lat, m.gps.lng] : null].filter(Boolean));
  if (!pts.length) return { la0: 5.2, la1: 5.5, ln0: -4.2, ln1: -3.8 };
  const la = pts.map((p) => p[0]), ln = pts.map((p) => p[1]);
  const pad = Math.max(0.005, (Math.max(...la) - Math.min(...la)) * 0.15, (Math.max(...ln) - Math.min(...ln)) * 0.15);
  return { la0: Math.min(...la) - pad, la1: Math.max(...la) + pad, ln0: Math.min(...ln) - pad, ln1: Math.max(...ln) + pad };
});
function px([lat, lng]) {
  const b = bounds.value, span = Math.max(b.la1 - b.la0, (b.ln1 - b.ln0) * 0.52);
  return [((lng - b.ln0) / (span / 0.52)) * 1000, ((b.la1 - lat) / span) * 520];
}
let t;
onMounted(() => { load(); t = setInterval(load, 10000); });
onBeforeUnmount(() => clearInterval(t));
</script>

<style scoped>
.trk-split { display: grid; grid-template-columns: minmax(0, 2fr) minmax(280px, 1fr); gap: 16px; align-items: start; }
@media (max-width: 1024px) { .trk-split { grid-template-columns: 1fr; } }
.trk-map { position: relative; background: #EEF0F5; border-radius: 14px; border: 1px solid var(--border); overflow: hidden; }
.trk-map svg { display: block; width: 100%; height: 520px; }
.trk-legend { position: absolute; left: 10px; bottom: 10px; padding: 8px 12px; display: flex; flex-wrap: wrap; gap: 6px 14px; font-size: 12.5px; }
.trk-legend i { display: inline-block; width: 10px; height: 10px; border-radius: 50%; margin-right: 6px; vertical-align: -1px; }
.trk-empty { position: absolute; left: 50%; top: 40%; transform: translate(-50%, -50%); text-align: center; }
.trk-list { max-height: 560px; overflow: auto; display: flex; flex-direction: column; gap: 8px; }
.trk-pick { border: 1px solid var(--border); border-radius: 10px; padding: 12px; background: var(--surface); cursor: pointer; }
.trk-pick.sel { border: 2px solid var(--primary); padding: 11px; }
</style>
