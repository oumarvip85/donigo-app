<template>
  <div class="head-row">
    <p class="muted" style="margin:0">Reversements aux partenaires depuis le registre comptable. Préparation, validation et confirmation par des personnes distinctes.</p>
    <div class="page-actions"><Btn v-if="can('exports.create')" kind="o" @click="download('/platform/payouts', filters)">Exporter CSV</Btn></div>
  </div>
  <div class="grid g4">
    <Kpi label="Montant dû aux partenaires" :value="fmt.xof(res?.kpis.due_xof)" :loading="!res" />
    <Kpi label="Lots en cours" :value="fmt.xof(res?.kpis.in_progress_xof)" :loading="!res" />
    <Kpi label="Total versé" :value="fmt.xof(res?.kpis.paid_xof)" :loading="!res" />
    <Kpi label="Commissions plateforme" :value="fmt.xof(res?.kpis.commission_total_xof)" :loading="!res" />
  </div>
  <section class="card stack">
    <h2>Soldes à reverser</h2>
    <DataTable :cols="ecols" :rows="res?.eligible || []" :loading="loading && !res" empty-text="Aucun solde disponible. Les soldes proviennent des livraisons payées et rapprochées.">
      <template #c-state="{ row }"><span v-if="row.blocked_by_discrepancy" class="badge b-error">Bloqué : écart de rapprochement</span><span v-else class="badge b-success">Éligible</span></template>
      <template #c-actions="{ row }"><Btn v-if="can('payouts.prepare')" kind="p" sm :disabled="row.blocked_by_discrepancy" @click="openPrep(row)">Préparer un lot</Btn></template>
    </DataTable>
  </section>
  <section class="card stack">
    <h2>Lots</h2>
    <Chips v-model="filters.status" multi label="État des lots" :options="[{ value: 'prepared', label: 'Préparé' }, { value: 'approved', label: 'Validé' }, { value: 'paid', label: 'Versé' }, { value: 'cancelled', label: 'Annulé' }]" />
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" clickable empty-text="Aucun lot de reversement." @retry="load" @reset="reset" @row="(r) => $router.push('/admin/reversements/' + r.id)">
      <template #c-period="{ row }">{{ fmt.date(row.period_start) }} → {{ fmt.date(row.period_end) }}</template>
      <template #c-status="{ row }"><Badge :s="row.status" :label="row.status === 'approved' ? 'Validé' : undefined" /></template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
  <Modal v-if="prep" :title="'Préparer un lot — ' + prep.name" @close="prep = null">
    <p class="muted">Solde disponible : <strong>{{ fmt.xof(prep.available_xof) }}</strong>. Le montant sera réservé immédiatement.</p>
    <Field v-model="p.amount_xof" label="Montant (F CFA)" type="number" min="1" :max="prep.available_xof" required :error="errors.amount_xof" />
    <div class="grid g2"><Field v-model="p.period_start" label="Période du" type="date" required :error="errors.period_start" /><Field v-model="p.period_end" label="au" type="date" required :error="errors.period_end" /></div>
    <template #foot><Btn kind="o" @click="prep = null">Annuler</Btn><Btn kind="p" :loading="busy" :disabled="!p.amount_xof || p.amount_xof > prep.available_xof" @click="prepare">Préparer</Btn></template>
  </Modal>
</template>

<script setup>
import { ref, reactive } from 'vue';
import { useRouter } from 'vue-router';
import { post, fmt, download } from '../api.js';
import { can, Btn, Kpi, Badge, Field, Chips, Modal, DataTable, Pager, useList, useAction } from '../ui.js';

const router = useRouter();
const { filters, res, loading, error, load, filtered, reset, go } = useList('/platform/payouts', { status: [] });
const ecols = [{ key: 'name', label: 'Partenaire' }, { key: 'available_xof', label: 'Disponible', right: true, fmt: fmt.xof }, { key: 'state', label: 'État' }, { key: 'actions', label: 'Actions' }];
const cols = [{ key: 'reference', label: 'Lot' }, { key: 'company', label: 'Partenaire' }, { key: 'period', label: 'Période' }, { key: 'net_xof', label: 'Net', right: true, fmt: fmt.xof }, { key: 'beneficiary_masked', label: 'Bénéficiaire' }, { key: 'status', label: 'État' }, { key: 'created_at', label: 'Créé le', fmt: fmt.dt }];
const prep = ref(null);
const p = reactive({ amount_xof: null, period_start: '', period_end: '' });
const { busy, errors, run } = useAction();
function openPrep(row) {
  const now = new Date(); const first = new Date(now.getFullYear(), now.getMonth(), 1);
  Object.assign(p, { amount_xof: row.available_xof, period_start: first.toISOString().slice(0, 10), period_end: now.toISOString().slice(0, 10) });
  prep.value = row;
}
async function prepare() {
  try { const r = await run(() => post('/platform/payouts', { company_id: prep.value.id, ...p }), { success: 'Lot préparé. Il doit être validé par une autre personne.', reload: load }); prep.value = null; router.push('/admin/reversements/' + r.data.id); } catch {}
}
</script>
