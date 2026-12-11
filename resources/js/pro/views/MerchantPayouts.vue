<template>
  <div class="head-row">
    <p class="muted small" style="margin:0">Seuls les encaissements rapprochés peuvent être reversés ; les frais COD contractuels sont déduits selon les conditions approuvées.</p>
    <div class="page-actions"><Btn v-if="can('exports.create')" kind="o" @click="download('/tenant/payouts/merchants', filters)">Exporter</Btn></div>
  </div>
  <div class="grid g4">
    <Kpi label="Solde dû" :value="fmt.xof(res?.kpis.due_xof)" :loading="!res" />
    <Kpi label="Disponible (rapproché)" :value="fmt.xof(res?.kpis.available_xof)" :loading="!res" />
    <Kpi label="Réservé (lots en cours)" :value="fmt.xof(res?.kpis.reserved_xof)" :loading="!res" />
    <Kpi label="Versé" :value="fmt.xof(res?.kpis.paid_xof)" :loading="!res" />
  </div>
  <section class="card stack"><h2 style="margin:0">Soldes par commerçant</h2>
    <div v-if="!res" class="skel" style="height:120px"></div>
    <div v-else-if="!res.merchants.length" class="empty small">Aucun commerçant.</div>
    <div v-for="m in res?.merchants || []" :key="m.id" class="card" style="padding:12px">
      <div class="row between"><span><RouterLink :to="'/pro/commercants/' + m.relation"><strong>{{ m.name }}</strong></RouterLink> · dû {{ fmt.xof(m.due_xof) }} · disponible {{ fmt.xof(m.available_xof) }} · réservé {{ fmt.xof(m.reserved_xof) }}</span>
        <span class="small">{{ m.account || 'Aucun compte' }} <Badge v-if="m.account" :s="m.account_verified ? 'approved' : 'pending'" :label="m.account_verified ? 'Vérifié' : 'Non vérifié'" /></span></div>
      <div v-if="m.reconciled.length" class="stack" style="margin-top:8px;gap:4px">
        <label v-for="c in m.reconciled" :key="c.id" class="row small" style="gap:8px"><input v-model="sel[m.id]" type="checkbox" :value="c.id" :disabled="!m.account_verified || !can('payouts.prepare')" /> {{ c.shipment }} · {{ fmt.xof(c.amount_xof) }} · rapproché le {{ fmt.dt(c.reconciled_at) }}</label>
        <div v-if="can('payouts.prepare')"><Btn kind="p" sm :disabled="!(sel[m.id] || []).length" @click="prep = m">Préparer un lot</Btn></div>
      </div>
      <p v-else class="small muted" style="margin:4px 0 0">Aucun encaissement rapproché non reversé.</p>
    </div>
  </section>
  <section class="card stack"><h2 style="margin:0">Lots</h2>
    <div class="filters"><Field v-model="filters.status" label="Statut" :options="[{ value: 'prepared', label: 'Préparé' }, { value: 'approved', label: 'Approuvé' }, { value: 'paid', label: 'Versé' }, { value: 'rejected', label: 'Refusé' }]" placeholder="Tous" /><Field v-model="filters.from" label="Du" type="date" /><Field v-model="filters.to" label="Au" type="date" /></div>
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" clickable empty-text="Aucun lot." @retry="load" @reset="reset" @row="(r) => (cur = r)">
      <template #c-merchant="{ row }">{{ row.lines[0]?.beneficiary }}<div class="small muted">{{ row.lines[0]?.masked }}<span v-if="row.by_merchant"> · demandé par le commerçant</span></div></template>
      <template #c-status="{ row }"><Badge :s="row.status" /></template>
      <template #c-actions="{ row }"><Btn kind="t" sm @click.stop="cur = row">Détail</Btn></template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
  <PayoutDrawer v-if="cur" :p="cur" kind="merchant" @close="cur = null" @changed="(p) => { cur = p; load(); }" />
  <Confirm v-if="prep" :title="'Lot de reversement — ' + prep.name" :danger="false" confirm-label="Préparer" :busy="busy" @close="prep = null" @confirm="prepare">
    <p>{{ sel[prep.id].length }} encaissement(s) rapproché(s), brut {{ fmt.xof(prep.reconciled.filter(c => sel[prep.id].includes(c.id)).reduce((a, c) => a + c.amount_xof, 0)) }}, vers {{ prep.account }}. Les frais contractuels sont calculés par le serveur ; les fonds sont réservés jusqu'à approbation par une autre personne.</p>
  </Confirm>
</template>

<script setup>
import { ref, reactive, watch } from 'vue';
import { post, fmt, download } from '../../admin/api.js';
import { can, Btn, Kpi, Badge, Field, Confirm, DataTable, Pager, useList, useAction } from '../../admin/ui.js';
import PayoutDrawer from '../PayoutDrawer.vue';

const { filters, res, loading, error, load, filtered, reset, go } = useList('/tenant/payouts/merchants', { status: '', from: '', to: '' });
const cols = [{ key: 'reference', label: 'Lot' }, { key: 'merchant', label: 'Commerce' }, { key: 'gross_xof', label: 'COD rapprochés', right: true, fmt: fmt.xof }, { key: 'fees_xof', label: 'Frais', right: true, fmt: fmt.xof }, { key: 'net_xof', label: 'Net', right: true, fmt: fmt.xof }, { key: 'status', label: 'État' }, { key: 'actions', label: '' }];
const sel = reactive({}), prep = ref(null), cur = ref(null);
const { busy, run } = useAction();
watch(res, (v) => (v?.merchants || []).forEach((m) => { if (!Array.isArray(sel[m.id])) sel[m.id] = []; }), { immediate: true });
async function prepare() {
  try { const r = await run(() => post('/tenant/payouts/merchants', { merchant: prep.value.id, cods: sel[prep.value.id], confirm: true }), { success: 'Lot préparé.', reload: load }); sel[prep.value.id] = []; prep.value = null; cur.value = r.data; load(); } catch { prep.value = null; }
}
</script>
