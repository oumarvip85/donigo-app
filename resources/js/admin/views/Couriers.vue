<template>
  <div class="head-row">
    <p class="muted" style="margin:0">Tous les livreurs inscrits sur la plateforme. Seule la plateforme vérifie les pièces, approuve, suspend ou restreint ; une entreprise ajoute ensuite un livreur approuvé à sa flotte, avec son accord.</p>
    <div class="page-actions"><Btn v-if="can('exports.create')" kind="o" @click="download('/platform/couriers', filters)">Exporter CSV</Btn></div>
  </div>
  <div class="grid g4">
    <Kpi label="Livreurs" :value="fmt.int(res?.kpis.total)" :loading="!res" />
    <Kpi label="Vérifiés" :value="fmt.int(res?.kpis.approved)" :loading="!res" />
    <Kpi label="À vérifier" :value="fmt.int(res?.kpis.pending)" :loading="!res" />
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
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" clickable empty-text="Aucun livreur inscrit. Les livreurs s'inscrivent depuis l'application Donigo Livreur." @retry="load" @reset="reset" @row="(r) => router.push('/admin/livreurs/' + r.id)">
      <template #c-vehicle="{ row }">{{ VEH[row.vehicle] || '—' }}</template>
      <template #c-status="{ row }"><Badge :s="row.status" /> <span v-if="row.restricted" class="badge b-error">Restreint</span></template>
      <template #c-available="{ row }">{{ row.available ? 'Oui' : 'Non' }}</template>
      <template #c-actions="{ row }"><Btn v-if="row.status === 'pending' && can('couriers.verify')" kind="p" sm :to="'/admin/livreurs/' + row.id">Vérifier</Btn> <Btn v-if="can('couriers.restrict') && (row.status === 'approved' || row.restricted)" :kind="row.restricted ? 'g' : 'r'" sm @click.stop="target = row; reason = ''">{{ row.restricted ? 'Lever' : 'Restreindre' }}</Btn></template>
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
import { useRouter } from 'vue-router';
import { post, fmt, download } from '../api.js';
import { can, Btn, Kpi, Badge, Field, Confirm, DataTable, Pager, useList, useAction } from '../ui.js';

const router = useRouter();
const { filters, res, loading, error, load, filtered, reset, go } = useList('/platform/couriers', { q: '', zone: '', vehicle: '', verification: '', available: '' });
const VEH = { foot: 'À pied', bike: 'Vélo', moto: 'Moto', car: 'Voiture', van: 'Camionnette' };
const vehicles = Object.entries(VEH).map(([value, label]) => ({ value, label }));
const cols = [
  { key: 'name', label: 'Livreur' }, { key: 'company', label: 'Entreprise' }, { key: 'zone', label: 'Zone' }, { key: 'vehicle', label: 'Véhicule' }, { key: 'status', label: 'Vérification' },
  { key: 'available', label: 'Disponible' }, { key: 'missions', label: 'Missions', right: true }, { key: 'rating', label: 'Note', right: true }, { key: 'actions', label: 'Actions' },
];
const target = ref(null), reason = ref('');
const { busy, errors, run } = useAction();
async function restrict() {
  try { await run(() => post('/platform/couriers/' + target.value.id + '/restriction', { restrict: !target.value.restricted, reason: reason.value }), { success: 'Statut du livreur mis à jour.' }); target.value = null; load(); } catch {}
}
</script>
