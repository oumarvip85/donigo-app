<template>
  <div class="head-row">
    <p class="muted" style="margin:0">{{ res ? fmt.int(res.kpis.total) + ' mission(s) au total' : '…' }}</p>
    <div class="page-actions"><Btn v-if="can('exports.create')" kind="o" @click="download('/tenant/missions', filters)">Exporter CSV</Btn></div>
  </div>
  <div class="grid g4">
    <Kpi label="Non attribuées" :value="fmt.int(res?.kpis.unassigned)" :loading="!res" />
    <Kpi label="En cours" :value="fmt.int(res?.kpis.in_progress)" :loading="!res" />
    <Kpi label="Livrées aujourd'hui" :value="fmt.int(res?.kpis.delivered_today)" :loading="!res" />
    <Kpi label="Incidents ouverts" :value="fmt.int(res?.kpis.incidents)" :loading="!res" />
  </div>
  <section class="card stack">
    <Tabs v-model="filters.tab" :tabs="tabs" label="Filtrer les missions" />
    <div class="filters">
      <Field v-model="filters.q" label="Rechercher" type="search" placeholder="Référence, expéditeur, destinataire" />
      <Field v-model="filters.from" label="Du" type="date" />
      <Field v-model="filters.to" label="Au" type="date" />
      <Field v-model="filters.zone" label="Zone" :options="(res?.zones || []).map(z => ({ value: z, label: z }))" placeholder="Toutes" />
      <Field v-model="filters.service" label="Service" :options="(res?.services || []).map(s => ({ value: s, label: SVC[s] || s }))" placeholder="Tous" />
      <Field v-model="filters.sort" label="Trier par" :options="sorts" />
      <Field v-model="filters.dir" label="Ordre" :options="[{ value: 'desc', label: 'Décroissant' }, { value: 'asc', label: 'Croissant' }]" />
    </div>
    <div class="row"><Btn v-if="filtered" kind="t" sm @click="reset">Réinitialiser les filtres</Btn></div>
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" clickable empty-text="Aucune mission pour le moment." @retry="load" @reset="reset" @row="(r) => router.push('/pro/missions/' + r.id)">
      <template #c-reference="{ row }"><strong>{{ row.reference }}</strong><div v-if="row.incident_open" class="small" style="color:var(--error)">Incident ouvert</div></template>
      <template #c-route="{ row }">{{ row.origin || '—' }} → {{ row.destination || '—' }}</template>
      <template #c-courier="{ row }">{{ row.courier || '—' }}</template>
      <template #c-status="{ row }"><Badge :s="row.status" :label="row.status_label" /> <span v-if="row.late" class="badge b-error">En retard</span></template>
      <template #c-due_at="{ row }">{{ fmt.dt(row.due_at) }}</template>
      <template #c-actions="{ row }">
        <Btn v-if="['CONFIRMED', 'SEARCHING'].includes(row.status) && can('missions.assign')" kind="t" sm :to="'/pro/missions/' + row.id + '/attribution'">Attribuer</Btn>
        <Btn v-else kind="t" sm :to="'/pro/missions/' + row.id">Ouvrir</Btn>
      </template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
</template>

<script setup>
import { useRoute, useRouter } from 'vue-router';
import { fmt, download } from '../../admin/api.js';
import { can, Btn, Kpi, Badge, Field, Tabs, DataTable, Pager, useList } from '../../admin/ui.js';

const route = useRoute(), router = useRouter();
const SVC = { planned: 'Planifiée', standard: 'Standard', express: 'Express' };
const tabs = [{ value: '', label: 'Toutes' }, { value: 'unassigned', label: 'Non attribuées' }, { value: 'in_progress', label: 'En cours' }, { value: 'delivered', label: 'Livrées' }, { value: 'incidents', label: 'Incidents' }];
const sorts = [{ value: 'created_at', label: 'Date de création' }, { value: 'due_at', label: 'Échéance' }, { value: 'reference', label: 'Référence' }, { value: 'price_xof', label: 'Prix' }, { value: 'status', label: 'Statut' }];
const { filters, res, loading, error, load, filtered, reset, go } = useList('/tenant/missions', { tab: '', q: '', from: '', to: '', zone: '', service: '', sort: 'created_at', dir: 'desc' });
if (route.query.tab) filters.tab = route.query.tab;
const cols = [
  { key: 'reference', label: 'Référence' }, { key: 'sender', label: 'Expéditeur' }, { key: 'recipient', label: 'Destinataire' }, { key: 'courier', label: 'Livreur' },
  { key: 'route', label: 'Trajet' }, { key: 'price_xof', label: 'Prix', right: true, fmt: fmt.xof }, { key: 'status', label: 'Statut' }, { key: 'due_at', label: 'Échéance' }, { key: 'actions', label: 'Actions' },
];
</script>
