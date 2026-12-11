<template>
  <div class="head-row">
    <p class="muted" style="margin:0">Réclamations ouvertes par clients, expéditeurs, livreurs ou partenaires. Tri par priorité puis ancienneté.</p>
    <div class="page-actions"><Btn v-if="can('exports.create')" kind="o" @click="download('/platform/disputes', filters)">Exporter CSV</Btn></div>
  </div>
  <div class="grid g3">
    <Kpi label="Litiges ouverts" :value="fmt.int(res?.kpis.open)" :loading="!res" />
    <Kpi label="Priorité haute / urgente" :value="fmt.int(res?.kpis.priority)" :loading="!res" />
    <Kpi label="Clos" :value="fmt.int(res?.kpis.resolved)" :loading="!res" />
  </div>
  <section class="card stack">
    <div class="filters">
      <Field v-model="filters.q" label="Rechercher" type="search" placeholder="Référence litige ou livraison" />
      <Field v-model="filters.priority" label="Priorité" :options="[{ value: 'urgent', label: 'Urgente' }, { value: 'high', label: 'Haute' }, { value: 'normal', label: 'Normale' }, { value: 'low', label: 'Basse' }]" placeholder="Toutes" />
      <Field v-model="filters.reason" label="Motif" :options="(res?.reasons || []).map((r) => ({ value: r, label: r }))" placeholder="Tous" />
      <Field v-model="filters.actor" label="Ouvert par" :options="ROLES" placeholder="Tous" />
    </div>
    <Chips v-model="filters.status" multi label="Statut" :options="[{ value: 'open', label: 'Ouvert' }, { value: 'awaiting_info', label: 'Éléments demandés' }, { value: 'resolved', label: 'Résolu' }, { value: 'rejected', label: 'Rejeté' }]" />
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" clickable empty-text="Aucun litige." @retry="load" @reset="reset" @row="(r) => $router.push('/admin/litiges/' + r.id)">
      <template #c-priority="{ row }"><Badge :s="row.priority" /></template>
      <template #c-status="{ row }"><Badge :s="row.status" :label="row.status === 'rejected' ? 'Rejeté' : undefined" /></template>
      <template #c-age_hours="{ row }">{{ row.age_hours < 48 ? row.age_hours + ' h' : Math.floor(row.age_hours / 24) + ' j' }}</template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
</template>

<script setup>
import { fmt, download } from '../api.js';
import { can, Btn, Kpi, Badge, Field, Chips, DataTable, Pager, useList } from '../ui.js';

const ROLES = [{ value: 'customer', label: 'Client' }, { value: 'merchant', label: 'Expéditeur' }, { value: 'courier', label: 'Livreur' }, { value: 'partner', label: 'Partenaire' }];
const { filters, res, loading, error, load, filtered, reset, go } = useList('/platform/disputes', { q: '', priority: '', reason: '', actor: '', status: ['open', 'awaiting_info'] });
const cols = [{ key: 'reference', label: 'Litige' }, { key: 'shipment_reference', label: 'Livraison' }, { key: 'company', label: 'Partenaire' }, { key: 'reason', label: 'Motif' },
  { key: 'amount_xof', label: 'Montant', right: true, fmt: fmt.xof }, { key: 'priority', label: 'Priorité' }, { key: 'status', label: 'Statut' }, { key: 'assignee', label: 'Responsable' }, { key: 'age_hours', label: 'Âge' }];
</script>
