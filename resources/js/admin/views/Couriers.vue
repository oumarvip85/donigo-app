<template>
  <div class="head-row">
    <p class="muted" style="margin:0">Livreurs de toutes les flottes. La vérification des pièces relève de chaque partenaire ; la plateforme peut restreindre un compte.</p>
    <div class="page-actions"><Btn v-if="can('exports.create')" kind="o" @click="download('/platform/couriers', filters)">Exporter CSV</Btn></div>
  </div>
  <div class="grid g4">
    <Kpi label="Livreurs" :value="fmt.int(res?.kpis.total)" :loading="!res" />
    <Kpi label="Vérifiés" :value="fmt.int(res?.kpis.approved)" :loading="!res" />
    <Kpi label="En vérification" :value="fmt.int(res?.kpis.pending)" :loading="!res" />
    <Kpi label="Restreints" :value="fmt.int(res?.kpis.restricted)" :hint="res ? fmt.int(res.kpis.online) + ' disponibles' : ''" :loading="!res" />
  </div>
  <section class="card stack">
    <div class="filters">
      <Field v-model="filters.q" label="Rechercher" type="search" placeholder="Nom du livreur" />
      <Field v-model="filters.zone" label="Zone" :options="(res?.zones || []).map((z) => ({ value: z, label: z }))" placeholder="Toutes" />
      <Field v-model="filters.vehicle" label="Véhicule" :options="vehicles" placeholder="Tous" />
      <Field v-model="filters.verification" label="Vérification" :options="[{ value: 'approved', label: 'Vérifié' }, { value: 'pending', label: 'En attente' }, { value: 'rejected', label: 'Refusé' }, { value: 'suspended', label: 'Suspendu' }]" placeholder="Toutes" />
      <Field v-model="filters.available" label="Disponibilité" :options="[{ value: '1', label: 'Disponible' }, { value: '0', label: 'Indisponible' }]" placeholder="Toutes" />
    </div>
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" empty-text="Aucun livreur inscrit. Les livreurs s'inscrivent depuis l'application livreur et sont vérifiés par leur partenaire." @retry="load" @reset="reset">
      <template #c-status="{ row }"><Badge :s="row.status" /> <span v-if="row.restricted" class="badge b-error">Restreint</span></template>
      <template #c-available="{ row }">{{ row.available ? 'Oui' : 'Non' }}</template>
      <template #c-actions="{ row }"><Btn v-if="can('couriers.restrict')" :kind="row.restricted ? 'g' : 'r'" sm @click="target = row; reason = ''">{{ row.restricted ? 'Lever' : 'Restreindre' }}</Btn></template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
  <Confirm v-if="target" :title="(target.restricted ? 'Lever la restriction de ' : 'Restreindre ') + target.name" :danger="!target.restricted" :busy="busy" :disabled="reason.trim().length < 5" @close="target = null" @confirm="restrict">
    <p v-if="!target.restricted" class="muted">Le livreur devient indisponible et ne reçoit plus de missions. Son partenaire est informé.</p>
    <Field v-model="reason" label="Motif" type="textarea" required :error="errors.reason" />
  </Confirm>
</template>

<script setup>
import { ref } from 'vue';
import { post, fmt, download } from '../api.js';
import { can, Btn, Kpi, Badge, Field, Confirm, DataTable, Pager, useList, useAction } from '../ui.js';

const { filters, res, loading, error, load, filtered, reset, go } = useList('/platform/couriers', { q: '', zone: '', vehicle: '', verification: '', available: '' });
const vehicles = [{ value: 'moto', label: 'Moto' }, { value: 'velo', label: 'Vélo' }, { value: 'voiture', label: 'Voiture' }, { value: 'tricycle', label: 'Tricycle' }, { value: 'pied', label: 'À pied' }];
const cols = [
  { key: 'name', label: 'Livreur' }, { key: 'company', label: 'Partenaire' }, { key: 'zone', label: 'Zone' }, { key: 'vehicle', label: 'Véhicule' }, { key: 'status', label: 'Vérification' },
  { key: 'available', label: 'Disponible' }, { key: 'missions', label: 'Missions', right: true }, { key: 'rating', label: 'Note', right: true }, { key: 'actions', label: 'Actions' },
];
const target = ref(null), reason = ref('');
const { busy, errors, run } = useAction();
async function restrict() {
  try { await run(() => post('/platform/couriers/' + target.value.id + '/restriction', { restrict: !target.value.restricted, reason: reason.value }), { success: 'Statut du livreur mis à jour.' }); target.value = null; load(); } catch {}
}
</script>
