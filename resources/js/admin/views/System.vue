<template>
  <div class="head-row">
    <p class="muted" style="margin:0">Mesures réelles toutes les 5 minutes par le planificateur. Un service non configuré est affiché « Inconnu », jamais « Opérationnel ».</p>
    <div class="page-actions">
      <Field v-model="period" label="Période" :options="[{ value: '24h', label: '24 heures' }, { value: '7d', label: '7 jours' }]" />
      <Btn v-if="can('system.run')" kind="p" :loading="busy" @click="run_">Lancer un contrôle</Btn>
    </div>
  </div>
  <div v-if="error" class="card"><DataTable :error="error" @retry="load" /></div>
  <template v-else-if="d">
    <div :class="['alert', d.overall === 'ok' ? 'alert-success' : d.overall === 'down' ? 'alert-error' : 'alert-warn']">
      <strong>État global : {{ statusLabel(d.overall) }}</strong> — dernier contrôle {{ d.last_check ? fmt.dt(d.last_check) : 'jamais (le planificateur n\'a pas encore tourné)' }}
    </div>
    <div class="grid g3">
      <article v-for="s in d.services" :key="s.key" class="card stack">
        <div class="row between"><h3 style="margin:0">{{ s.label }}</h3><Badge :s="s.status" /></div>
        <div class="small muted">{{ s.detail }}</div>
        <div class="small">Latence : {{ s.latency_ms === null ? '—' : s.latency_ms + ' ms' }} · Disponibilité : {{ d.history[s.key] ? fmt.pct(d.history[s.key].availability) : '—' }}</div>
        <svg v-if="d.history[s.key]?.points.length > 1" viewBox="0 0 100 24" preserveAspectRatio="none" style="width:100%;height:32px" role="img" :aria-label="'Latence ' + s.label">
          <polyline fill="none" stroke="var(--primary)" stroke-width="1.5" vector-effect="non-scaling-stroke" :points="spark(d.history[s.key].points)" />
        </svg>
      </article>
    </div>
    <section class="card">
      <h2>Incidents</h2>
      <DataTable :cols="icols" :rows="d.incidents" empty-text="Aucun incident enregistré.">
        <template #c-severity="{ row }"><span :class="['badge', row.severity === 'critical' ? 'b-error' : 'b-warn']">{{ row.severity === 'critical' ? 'Critique' : 'Avertissement' }}</span></template>
        <template #c-resolved_at="{ row }">{{ row.resolved_at ? fmt.dt(row.resolved_at) : 'En cours' }}</template>
      </DataTable>
    </section>
  </template>
  <div v-else class="grid g3"><div v-for="i in 6" :key="i" class="card skel" style="height:140px"></div></div>
</template>

<script setup>
import { ref, watch, onMounted, onBeforeUnmount } from 'vue';
import { get, post, fmt } from '../api.js';
import { can, Btn, Badge, Field, DataTable, statusLabel, useLoad, useAction } from '../ui.js';

const period = ref('24h');
const { data: d, error, load } = useLoad(() => get('/platform/system?period=' + period.value));
watch(period, load);
const icols = [{ key: 'title', label: 'Incident' }, { key: 'severity', label: 'Gravité' }, { key: 'detail', label: 'Détail' }, { key: 'started_at', label: 'Début', fmt: fmt.dt }, { key: 'resolved_at', label: 'Résolu' }];
const { busy, run } = useAction();
async function run_() { try { d.value = await run(() => post('/platform/system/run'), { success: 'Contrôle terminé.' }); } catch {} }
function spark(pts) {
  const v = pts.map((p) => p.ms ?? 0), mx = Math.max(1, ...v);
  return v.map((y, i) => `${(i / (v.length - 1)) * 100},${24 - (y / mx) * 22}`).join(' ');
}
let t;
onMounted(() => { load(); t = setInterval(load, 60000); });
onBeforeUnmount(() => clearInterval(t));
</script>
