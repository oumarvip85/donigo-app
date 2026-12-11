<template>
  <div class="head-row">
    <p class="muted" style="margin:0">{{ approvals ? 'Dossiers soumis ou en attente de compléments, à examiner selon la checklist.' : 'Entreprises de livraison partenaires : dossiers, état et performance.' }}</p>
    <div class="page-actions">
      <Btn v-if="can('exports.create')" kind="o" @click="download('/platform/partners', filters)">Exporter CSV</Btn>
      <Btn v-if="can('partners.create')" kind="p" to="/admin/partenaires/nouveau">Nouveau dossier</Btn>
    </div>
  </div>
  <div class="grid g4">
    <Kpi label="Partenaires actifs" :value="fmt.int(res?.kpis.approved)" :loading="!res" />
    <Kpi label="Dossiers à examiner" :value="fmt.int(res?.kpis.pending)" :loading="!res" />
    <Kpi label="Suspendus" :value="fmt.int(res?.kpis.suspended)" :loading="!res" />
    <Kpi label="Brouillons" :value="fmt.int(res?.kpis.draft)" :loading="!res" />
  </div>
  <section class="card stack">
    <div class="filters">
      <Field v-model="filters.q" label="Rechercher" type="search" placeholder="Nom, raison sociale, RCCM" />
      <Field v-model="filters.zone" label="Ville" :options="(res?.cities || []).map((c) => ({ value: c, label: c }))" placeholder="Toutes" />
      <Field v-if="plans.length" v-model="filters.plan" label="Offre" :options="plans" placeholder="Toutes" />
    </div>
    <Chips v-model="filters.status" multi label="Filtrer par état" :options="statusOpts" />
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" clickable
      :empty-text="approvals ? 'Aucun dossier en attente.' : 'Aucun partenaire. Créez un premier dossier.'" @retry="load" @reset="reset" @row="open">
      <template #c-trade_name="{ row }"><strong>{{ row.trade_name }}</strong><div class="small muted">{{ row.legal_name }}<span v-if="row.source === 'self'"> · Candidature en ligne</span></div></template>
      <template #c-status="{ row }"><Badge :s="row.status" /> <span v-if="row.scheduled_suspension" class="badge b-warn">Suspension programmée</span></template>
      <template #c-actions="{ row }">
        <Btn v-if="row.status === 'pending' && can('partners.approve')" kind="p" sm :to="'/admin/partenaires/' + row.id + '/approbation'" @click.stop>Examiner</Btn>
        <Btn v-else kind="t" sm :to="'/admin/partenaires/' + row.id" @click.stop>Ouvrir</Btn>
      </template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
</template>

<script setup>
import { ref, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { get, fmt, download } from '../api.js';
import { can, Btn, Kpi, Badge, Field, Chips, DataTable, Pager, useList } from '../ui.js';

const props = defineProps({ approvals: Boolean });
const router = useRouter();
const { filters, res, loading, error, load, filtered, reset, go } = useList('/platform/partners', { q: '', zone: '', plan: '', status: props.approvals ? ['pending', 'needs_info'] : [] });
const statusOpts = [
  { value: 'draft', label: 'Brouillon' }, { value: 'pending', label: 'En attente' }, { value: 'needs_info', label: 'Compléments demandés' },
  { value: 'approved', label: 'Actif' }, { value: 'suspended', label: 'Suspendu' }, { value: 'rejected', label: 'Refusé' },
];
const cols = [
  { key: 'trade_name', label: 'Société' }, { key: 'city', label: 'Ville' }, { key: 'couriers', label: 'Livreurs', right: true }, { key: 'volume', label: 'Livraisons', right: true, fmt: fmt.int },
  { key: 'plan', label: 'Offre' }, { key: 'commission_pct', label: 'Commission', right: true, fmt: fmt.pct }, { key: 'status', label: 'État' }, { key: 'actions', label: 'Actions' },
];
const plans = ref([]);
function open(r) { router.push('/admin/partenaires/' + r.id); }
onMounted(async () => { if (can('plans.read')) try { plans.value = (await get('/platform/plans')).data.map((p) => ({ value: p.id, label: p.name })); } catch {} });
</script>
