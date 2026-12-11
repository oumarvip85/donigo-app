<template>
  <div class="head-row">
    <p class="muted" style="margin:0">Entreprises expéditrices et clients particuliers. Données personnelles masquées sans droit de gestion.</p>
    <div class="page-actions"><Btn v-if="can('exports.create')" kind="o" @click="download('/platform/shippers', filters)">Exporter CSV</Btn></div>
  </div>
  <div class="grid g3">
    <Kpi label="Entreprises expéditrices" :value="fmt.int(res?.kpis.merchants)" :loading="!res" />
    <Kpi label="Clients particuliers" :value="fmt.int(res?.kpis.customers)" :loading="!res" />
    <Kpi label="Comptes suspendus" :value="fmt.int(res?.kpis.suspended)" :loading="!res" />
  </div>
  <section class="card stack">
    <Tabs v-model="filters.type" label="Type d'expéditeur" :tabs="[{ value: 'merchant', label: 'Entreprises' }, { value: 'customer', label: 'Particuliers' }]" />
    <div class="filters">
      <Field v-model="filters.q" label="Rechercher" type="search" placeholder="Nom" />
      <Field v-model="filters.status" label="État" :options="[{ value: 'active', label: 'Actif' }, { value: 'suspended', label: 'Suspendu' }]" placeholder="Tous" />
    </div>
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered && (filters.q || filters.status)" empty-text="Aucun expéditeur inscrit pour le moment." @retry="load" @reset="reset">
      <template #c-status="{ row }"><Badge :s="row.status" /></template>
      <template #c-actions="{ row }">
        <Btn v-if="can('shipments.read')" kind="t" sm :to="{ path: '/admin/livraisons', query: { owner_type: row.type, owner: row.id } }">Livraisons</Btn>
        <Btn v-if="can('shippers.suspend')" :kind="row.status === 'suspended' ? 'g' : 'r'" sm @click="target = row; reason = ''">{{ row.status === 'suspended' ? 'Réactiver' : 'Suspendre' }}</Btn>
      </template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
  <Confirm v-if="target" :title="(target.status === 'suspended' ? 'Réactiver ' : 'Suspendre ') + target.name" :danger="target.status !== 'suspended'" :busy="busy" :disabled="reason.trim().length < 5" @close="target = null" @confirm="act">
    <p v-if="target.active_shipments" class="alert alert-warn">{{ target.active_shipments }} livraison(s) en cours : elles seront menées à terme.</p>
    <Field v-model="reason" label="Motif" type="textarea" required :error="errors.reason" />
  </Confirm>
</template>

<script setup>
import { ref } from 'vue';
import { post, fmt, download } from '../api.js';
import { can, Btn, Kpi, Badge, Field, Tabs, Confirm, DataTable, Pager, useList, useAction } from '../ui.js';

const { filters, res, loading, error, load, filtered, reset, go } = useList('/platform/shippers', { type: 'merchant', q: '', status: '' });
const cols = [
  { key: 'name', label: 'Nom' }, { key: 'shipments', label: 'Livraisons', right: true }, { key: 'active_shipments', label: 'En cours', right: true },
  { key: 'spent_xof', label: 'Dépenses', right: true, fmt: fmt.xof }, { key: 'created_at', label: 'Inscrit le', fmt: fmt.date }, { key: 'status', label: 'État' }, { key: 'actions', label: 'Actions' },
];
const target = ref(null), reason = ref('');
const { busy, errors, run } = useAction();
async function act() {
  try { await run(() => post(`/platform/shippers/${target.value.type}/${target.value.id}/suspension`, { suspend: target.value.status !== 'suspended', reason: reason.value }), { success: 'Compte mis à jour.', reload: load }); target.value = null; load(); } catch {}
}
</script>
