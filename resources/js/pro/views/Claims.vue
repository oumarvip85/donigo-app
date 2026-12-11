<template>
  <div class="head-row"><span></span><div class="page-actions"><Btn v-if="can('exports.create')" kind="o" @click="download('/tenant/claims', filters)">Exporter</Btn></div></div>
  <div class="grid g3">
    <Kpi label="Ouvertes" :value="fmt.int(res?.kpis.open)" :loading="!res" />
    <Kpi label="En examen (éléments demandés)" :value="fmt.int(res?.kpis.review)" :loading="!res" />
    <Kpi label="Approuvées" :value="fmt.int(res?.kpis.approved)" :loading="!res" />
  </div>
  <section class="card stack">
    <div class="filters">
      <Field v-model="filters.q" label="Rechercher" type="search" placeholder="Dossier ou colis" />
      <Field v-model="filters.reason" label="Motif" :options="Object.entries(res?.reasons || {}).map(([value, label]) => ({ value, label }))" placeholder="Tous" />
      <Field v-model="filters.min" label="Montant minimum" type="number" min="0" />
      <Field v-model="filters.from" label="Du" type="date" /><Field v-model="filters.to" label="Au" type="date" />
    </div>
    <Chips v-model="filters.status" multi label="Statut" :options="[{ value: 'open', label: 'Ouverte' }, { value: 'awaiting_info', label: 'Éléments demandés' }, { value: 'approved', label: 'Approuvée' }, { value: 'rejected', label: 'Refusée' }, { value: 'escalated', label: 'Escaladée' }]" />
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" clickable empty-text="Aucune réclamation." @retry="load" @reset="reset" @row="(r) => router.push('/pro/reclamations/' + r.id)">
      <template #c-reference="{ row }"><strong>{{ row.reference }}</strong></template>
      <template #c-status="{ row }"><Badge :s="row.status" :label="CS[row.status]" /></template>
      <template #c-due_at="{ row }"><span :style="row.due_at && new Date(row.due_at) < new Date() && ['open', 'awaiting_info'].includes(row.status) ? 'color:var(--error)' : ''">{{ fmt.dt(row.due_at) }}</span></template>
      <template #c-assignee="{ row }">{{ row.assignee || '—' }}</template>
      <template #c-actions="{ row }"><Btn kind="t" sm :to="'/pro/reclamations/' + row.id">Ouvrir</Btn></template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
</template>

<script setup>
import { useRouter } from 'vue-router';
import { fmt, download } from '../../admin/api.js';
import { can, Btn, Kpi, Badge, Field, Chips, DataTable, Pager, useList } from '../../admin/ui.js';

const router = useRouter();
const CS = { open: 'Ouverte', awaiting_info: 'Éléments demandés', approved: 'Approuvée', rejected: 'Refusée', escalated: 'Escaladée' };
const { filters, res, loading, error, load, filtered, reset, go } = useList('/tenant/claims', { q: '', reason: '', min: '', from: '', to: '', status: [] });
const cols = [{ key: 'reference', label: 'Dossier' }, { key: 'shipment', label: 'Colis' }, { key: 'owner', label: 'Client' }, { key: 'reason_label', label: 'Motif' }, { key: 'amount_requested_xof', label: 'Demandé', right: true, fmt: fmt.xof }, { key: 'assignee', label: 'Responsable' }, { key: 'due_at', label: 'Délai' }, { key: 'status', label: 'État' }, { key: 'actions', label: '' }];
</script>
