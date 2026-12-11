<template>
  <div class="head-row">
    <p class="muted" style="margin:0">Commerçants expéditeurs liés à votre entreprise et leurs conditions approuvées.</p>
    <div class="page-actions">
      <Btn v-if="can('exports.create')" kind="o" @click="download('/tenant/merchants', filters)">Exporter</Btn>
      <Btn v-if="can('merchants.manage')" kind="p" to="/pro/commercants/nouveau">Ajouter</Btn>
    </div>
  </div>
  <div class="grid g3">
    <Kpi label="Actifs" :value="fmt.int(res?.kpis.active)" :loading="!res" />
    <Kpi label="En attente / brouillons" :value="fmt.int(res?.kpis.pending)" :loading="!res" />
    <Kpi label="Suspendus" :value="fmt.int(res?.kpis.suspended)" :loading="!res" />
  </div>
  <section class="card stack">
    <div class="filters">
      <Field v-model="filters.q" label="Rechercher" type="search" placeholder="Entreprise" />
      <Field v-model="filters.activity" label="Secteur" :options="(res?.activities || []).map(a => ({ value: a, label: a }))" placeholder="Tous" />
    </div>
    <Chips v-model="filters.status" multi label="Statut" :options="[{ value: 'draft', label: 'Brouillon' }, { value: 'pending', label: 'En attente' }, { value: 'needs_info', label: 'Correction demandée' }, { value: 'approved', label: 'Actif' }, { value: 'suspended', label: 'Suspendu' }, { value: 'rejected', label: 'Refusé' }]" />
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" clickable empty-text="Aucun commerçant." @retry="load" @reset="reset" @row="(r) => router.push('/pro/commercants/' + r.id)">
      <template #c-name="{ row }"><strong>{{ row.name }}</strong><div class="small muted">{{ row.activity || '' }} {{ row.city ? '· ' + row.city : '' }}</div></template>
      <template #c-contact="{ row }">{{ row.contact }}<div class="small muted">{{ row.email }}</div></template>
      <template #c-billing_mode="{ row }">{{ BILL[row.billing_mode] || '—' }}<span v-if="row.cod_enabled" class="badge b-info" style="margin-left:4px">COD</span></template>
      <template #c-status="{ row }"><Badge :s="row.status" /></template>
      <template #c-actions="{ row }"><Btn kind="t" sm :to="'/pro/commercants/' + row.id">Voir le compte</Btn></template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
</template>

<script setup>
import { useRouter } from 'vue-router';
import { fmt, download } from '../../admin/api.js';
import { can, Btn, Kpi, Badge, Field, Chips, DataTable, Pager, useList } from '../../admin/ui.js';

const router = useRouter();
const BILL = { prepaid: 'Prépayé', invoice: 'Sur facture' };
const { filters, res, loading, error, load, filtered, reset, go } = useList('/tenant/merchants', { q: '', activity: '', status: [] });
const cols = [{ key: 'name', label: 'Entreprise' }, { key: 'contact', label: 'Contact' }, { key: 'shipments', label: 'Envois', right: true, fmt: fmt.int }, { key: 'spent_xof', label: 'Dépenses', right: true, fmt: fmt.xof }, { key: 'billing_mode', label: 'Facturation' }, { key: 'status', label: 'Statut' }, { key: 'actions', label: '' }];
</script>
