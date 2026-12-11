<template>
  <div class="head-row">
    <p class="muted small" style="margin:0">« Approuvé » n'est pas « versé » : un remboursement n'est versé qu'avec la référence du fournisseur et une preuve.</p>
    <div class="page-actions"><Btn v-if="can('exports.create')" kind="o" @click="download('/tenant/refunds', filters)">Exporter</Btn><Btn v-if="can('refunds.prepare')" kind="p" to="/pro/remboursements/nouveau">Nouveau remboursement</Btn></div>
  </div>
  <div class="grid g3">
    <Kpi label="Total demandé (en attente)" :value="fmt.xof(res?.kpis.requested_xof)" :loading="!res" />
    <Kpi label="Approuvé, à verser" :value="fmt.xof(res?.kpis.approved_xof)" :loading="!res" />
    <Kpi label="Versé" :value="fmt.xof(res?.kpis.paid_xof)" :loading="!res" />
  </div>
  <section class="card stack">
    <div class="filters">
      <Field v-model="filters.method" label="Moyen" :options="opts(METHODS)" placeholder="Tous" />
      <Field v-model="filters.from" label="Du" type="date" /><Field v-model="filters.to" label="Au" type="date" />
    </div>
    <Chips v-model="filters.status" multi label="État" :options="opts(RS)" />
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" clickable empty-text="Aucun remboursement." @retry="load" @reset="reset" @row="(r) => router.push('/pro/remboursements/' + r.id)">
      <template #c-reason="{ row }">{{ REASONS[row.reason] }}</template>
      <template #c-status="{ row }"><Badge :s="row.status" :label="RS[row.status]" /></template>
      <template #c-created_at="{ row }">{{ fmt.dt(row.created_at) }}</template>
      <template #c-actions="{ row }"><Btn kind="t" sm :to="'/pro/remboursements/' + row.id">Détails</Btn></template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
</template>

<script setup>
import { useRouter } from 'vue-router';
import { fmt, download } from '../../admin/api.js';
import { can, Btn, Kpi, Badge, Field, Chips, DataTable, Pager, useList } from '../../admin/ui.js';
import { REASONS, METHODS, RS, opts } from '../refund.js';

const router = useRouter();
const { filters, res, loading, error, load, filtered, reset, go } = useList('/tenant/refunds', { method: '', from: '', to: '', status: [] });
const cols = [{ key: 'reference', label: 'Référence' }, { key: 'customer', label: 'Client' }, { key: 'shipment', label: 'Commande' }, { key: 'amount_xof', label: 'Montant', right: true, fmt: fmt.xof }, { key: 'reason', label: 'Raison' }, { key: 'status', label: 'État' }, { key: 'created_at', label: 'Date' }, { key: 'actions', label: '' }];
</script>
