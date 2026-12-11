<template>
  <div class="head-row">
    <div><p style="margin:0;font-weight:600">Bonjour {{ session.user.name.split(' ')[0] }}</p><p class="muted small" style="margin:0">Périmètre : {{ session.user.company.name }} · {{ session.user.role }}</p></div>
    <div class="page-actions">
      <Btn v-if="can('exports.create') && can('missions.read')" kind="o" @click="download('/tenant/missions', {})">Exporter</Btn>
      <Btn kind="p" to="/pro/carte">Carte en direct</Btn>
    </div>
  </div>
  <div v-if="error" class="card empty" role="alert"><p>{{ error }}</p><Btn kind="o" @click="load">Réessayer</Btn></div>
  <template v-else>
    <div class="grid g4">
      <Kpi label="Missions du jour" :value="fmt.int(d?.kpis.missions_today)" :hint="d ? variation : ''" :loading="!d" />
      <Kpi label="Ponctualité (livrées aujourd'hui)" :value="d?.kpis.punctuality === null ? '—' : fmt.pct(d?.kpis.punctuality)" :hint="d ? (d.kpis.punctuality_base ? 'Base : ' + d.kpis.punctuality_base + ' livraison(s) avec échéance' : 'Aucune livraison avec échéance aujourd’hui') : ''" :loading="!d" />
      <Kpi label="Livreurs en ligne" :value="d ? d.kpis.couriers_online + ' / ' + d.kpis.couriers_total : null" hint="Disponibles avec position GPS récente" :loading="!d" />
      <Kpi label="Réclamations ouvertes" :value="fmt.int(d?.kpis.claims_open)" :loading="!d" />
    </div>
    <div class="split">
      <section class="card"><h2>Missions créées par heure (aujourd'hui)</h2><LineChart v-if="d" :points="hourly" label="Missions créées par heure aujourd'hui" :every-label="3" /><div v-else class="skel" style="height:200px"></div></section>
      <section class="card"><h2>Répartition par service (30 jours)</h2><Donut v-if="d" :items="services" label="Missions par service sur 30 jours" /><div v-else class="skel" style="height:160px"></div></section>
    </div>
    <div class="split">
      <section class="card stack">
        <div class="row between"><h2 style="margin:0">Missions actives</h2><Btn kind="t" sm to="/pro/missions?tab=in_progress">Tout voir</Btn></div>
        <DataTable :cols="cols" :rows="d?.active || []" :loading="!d" clickable empty-text="Aucune mission active." @row="(r) => router.push('/pro/missions/' + r.id)">
          <template #c-status="{ row }"><Badge :s="row.status" :label="row.status_label" /> <span v-if="row.late" class="badge b-error">En retard</span></template>
          <template #c-due_at="{ row }">{{ fmt.dt(row.due_at) }}</template>
          <template #c-courier="{ row }">{{ row.courier || '—' }}</template>
        </DataTable>
      </section>
      <section class="card stack">
        <h2 style="margin:0">À traiter</h2>
        <div v-for="t in todoItems" :key="t.key" class="row between">
          <span>{{ t.label }} <strong class="num">{{ d ? d.todo[t.key] : '…' }}</strong></span>
          <Btn v-if="can(t.perm)" kind="o" sm :to="t.to">{{ t.action }}</Btn>
        </div>
      </section>
    </div>
  </template>
</template>

<script setup>
import { computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { get, fmt, download } from '../../admin/api.js';
import { session, can, Btn, Kpi, Badge, DataTable, useLoad } from '../../admin/ui.js';
import { LineChart, Donut } from '../charts.js';

const router = useRouter();
const { data: d, error, load } = useLoad(() => get('/tenant/dashboard'));
const SVC = { planned: 'Planifiée', standard: 'Standard', express: 'Express' };
const hourly = computed(() => (d.value?.hourly || []).map((y, i) => ({ x: i + ' h', y })));
const services = computed(() => Object.entries(d.value?.services || {}).map(([k, v]) => ({ label: SVC[k] || k || 'Non précisé', value: v })).sort((a, b) => b.value - a.value));
const variation = computed(() => { const k = d.value.kpis, diff = k.missions_today - k.yesterday; return diff === 0 ? 'Identique à hier (' + k.yesterday + ')' : (diff > 0 ? '+' : '') + diff + ' par rapport à hier (' + k.yesterday + ')'; });
const cols = [{ key: 'reference', label: 'Réf.' }, { key: 'sender', label: 'Expéditeur' }, { key: 'courier', label: 'Livreur' }, { key: 'status', label: 'Statut' }, { key: 'due_at', label: 'Échéance' }];
const todoItems = [
  { key: 'unassigned', label: 'Missions non attribuées', to: '/pro/missions?tab=unassigned', action: 'Attribuer', perm: 'missions.assign' },
  { key: 'incidents', label: 'Incidents ouverts', to: '/pro/incidents', action: 'Ouvrir', perm: 'incidents.read' },
  { key: 'validations', label: 'Dossiers livreurs à valider', to: '/pro/livreurs?status=pending', action: 'Ouvrir', perm: 'couriers.read' },
  { key: 'claims', label: 'Réclamations nouvelles', to: '/pro/reclamations', action: 'Ouvrir', perm: 'claims.read' },
  { key: 'merchants', label: 'Commerçants à approuver', to: '/pro/commercants', action: 'Ouvrir', perm: 'merchants.read' },
];
onMounted(load);
</script>
