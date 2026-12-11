<template>
  <section class="card filters">
    <Field v-model="f.from" label="Du" type="date" /><Field v-model="f.to" label="Au" type="date" />
    <Field v-model="f.zone" label="Zone" :options="(d?.zones || []).map(z => ({ value: z, label: z }))" placeholder="Toutes" />
    <Field v-model="f.service" label="Service" :options="(d?.services || []).map(s => ({ value: s, label: SVC[s] || s }))" placeholder="Tous" />
    <div class="row"><Btn kind="p" :loading="loading" @click="load">Appliquer</Btn></div>
  </section>
  <div class="page-actions" v-if="d && can('exports.create')"><Btn kind="o" @click="exp('csv')">Exporter CSV</Btn><Btn kind="o" @click="exp('pdf')">Exporter PDF</Btn></div>
  <div v-if="error" class="card empty" role="alert"><p>{{ error }}</p><Btn kind="o" @click="load">Réessayer</Btn></div>
  <template v-else-if="d">
    <div class="grid g4">
      <Kpi label="Commandes" :value="fmt.int(d.kpis.orders)" :hint="d.definitions.orders" />
      <Kpi label="Revenus transport" :value="fmt.xof(d.kpis.revenue_xof)" :hint="d.definitions.revenue_xof" />
      <Kpi label="Ponctualité" :value="d.kpis.punctuality === null ? '—' : fmt.pct(d.kpis.punctuality)" :hint="d.definitions.punctuality" />
      <Kpi label="Taux d'échec" :value="d.kpis.failure_rate === null ? '—' : fmt.pct(d.kpis.failure_rate)" :hint="d.definitions.failure_rate" />
    </div>
    <div v-if="!d.kpis.orders" class="card empty">Aucune commande sur la période sélectionnée ({{ fmt.date(d.period.from) }} → {{ fmt.date(d.period.to) }}).</div>
    <template v-else>
      <section class="card"><h2>Commandes par jour</h2><LineChart :points="d.daily.map(x => ({ x: x.day.slice(8) + '/' + x.day.slice(5, 7), y: x.orders }))" label="Commandes par jour" :every-label="Math.max(1, Math.ceil(d.daily.length / 10))" /></section>
      <div class="grid g2">
        <section class="card"><h2>Par statut</h2><Bars :items="Object.entries(d.by_status).map(([k, v]) => ({ label: statusLabel(k), value: v })).sort((a, b) => b.value - a.value)" /></section>
        <section class="card"><h2>Par service</h2><Donut :items="Object.entries(d.by_service).map(([k, v]) => ({ label: SVC[k] || k || 'Non précisé', value: v })).sort((a, b) => b.value - a.value)" label="Commandes par service" /></section>
      </div>
      <section class="card"><h2>Tableau agrégé</h2>
        <div class="table-wrap"><table class="t"><thead><tr><th>Jour</th><th class="right">Commandes</th><th class="right">Livrées</th><th class="right">Revenus</th></tr></thead>
          <tbody><tr v-for="x in d.daily" :key="x.day"><td>{{ fmt.date(x.day) }}</td><td class="right num">{{ x.orders }}</td><td class="right num">{{ x.delivered }}</td><td class="right num">{{ fmt.xof(x.revenue_xof) }}</td></tr></tbody></table></div>
        <p class="small muted">Contrôle : {{ d.ledger_check.delivered_count }} envois livrés, {{ fmt.xof(d.ledger_check.delivered_revenue_xof) }} — mêmes envois que la liste Missions filtrée sur la période.</p>
      </section>
    </template>
  </template>
  <div v-else class="skel" style="height:300px"></div>
</template>

<script setup>
import { ref, reactive, onMounted } from 'vue';
import { get, fmt, qs } from '../../admin/api.js';
import { can, Btn, Kpi, Field, statusLabel } from '../../admin/ui.js';
import { LineChart, Bars, Donut } from '../charts.js';

const SVC = { planned: 'Planifiée', standard: 'Standard', express: 'Express' };
const iso = (d) => d.toISOString().slice(0, 10);
const f = reactive({ from: iso(new Date(Date.now() - 29 * 864e5)), to: iso(new Date()), zone: '', service: '' });
const d = ref(null), loading = ref(false), error = ref('');
async function load() { loading.value = true; error.value = ''; try { d.value = await get('/tenant/reports' + qs(f)); } catch (e) { if (e.status !== 401) error.value = e.message; } finally { loading.value = false; } }
function exp(format) { window.location.href = '/api/v1/tenant/reports' + qs({ ...f, format }); }
onMounted(load);
</script>
