<template>
  <div class="head-row">
    <p class="muted" style="margin:0">Frais de transport, commissions, fonds de tiers et contre-remboursements, rapprochés avec les relevés des fournisseurs.</p>
    <div class="page-actions"><Btn v-if="can('exports.create')" kind="o" @click="download('/platform/reconciliation', filters)">Exporter CSV</Btn></div>
  </div>
  <div class="grid g4">
    <Kpi label="Frais de transport encaissés" :value="fmt.xof(res?.kpis.transport_fees_xof)" :loading="!res" />
    <Kpi label="Commissions plateforme" :value="fmt.xof(res?.kpis.commissions_xof)" :loading="!res" />
    <Kpi label="Fonds dus aux partenaires" :value="fmt.xof(res?.kpis.third_party_funds_xof)" :loading="!res" />
    <Kpi label="Écarts ouverts" :value="fmt.int(res?.kpis.discrepancies)" :loading="!res" />
  </div>
  <section class="card stack">
    <Tabs v-model="filters.tab" label="Vues" :tabs="[{ value: 'transactions', label: 'Transactions' }, { value: 'commissions', label: 'Commissions' }, { value: 'cod', label: 'Contre-remboursement' }, { value: 'reconciliation', label: 'À rapprocher' }]" />
    <div class="filters">
      <Field v-model="filters.status" label="Statut" :options="[{ value: 'pending', label: 'En attente' }, { value: 'reconciled', label: 'Rapproché' }, { value: 'discrepancy', label: 'Écart' }]" placeholder="Tous" />
      <Field v-model="filters.from" label="Du" type="date" /><Field v-model="filters.to" label="Au" type="date" />
    </div>
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="!!(filters.status || filters.from || filters.to)" clickable empty-text="Aucune opération sur cette vue. Les opérations apparaissent avec les paiements et reversements réels." @retry="load" @reset="filters.status = ''; filters.from = ''; filters.to = ''" @row="open">
      <template #c-diff_xof="{ row }"><span :style="row.diff_xof ? 'color:var(--error);font-weight:600' : ''">{{ row.diff_xof === null ? '—' : fmt.xof(row.diff_xof) }}</span></template>
      <template #c-status="{ row }"><Badge :s="row.status" /></template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
  <Modal v-if="sel" drawer :title="'Opération ' + sel.reference" @close="sel = null">
    <div class="row"><Badge :s="sel.status" /> <span class="muted">{{ KIND[sel.kind] || sel.kind }}</span></div>
    <dl class="dl"><dt>Partenaire</dt><dd>{{ sel.company || '—' }}</dd><dt>Bénéficiaire</dt><dd>{{ sel.beneficiary_masked || '—' }}</dd><dt>Brut</dt><dd>{{ fmt.xof(sel.gross_xof) }}</dd>
      <dt>Frais</dt><dd>{{ fmt.xof(sel.fee_xof) }}</dd><dt>Net attendu</dt><dd>{{ fmt.xof(sel.net_xof) }}</dd><dt>Reçu</dt><dd>{{ fmt.xof(sel.received_xof) }}</dd><dt>Réf. fournisseur</dt><dd>{{ sel.provider_reference || '—' }}</dd></dl>
    <pre v-if="sel.note" class="json">{{ sel.note }}</pre>
    <template v-if="sel.status !== 'reconciled' && can('reconciliation.reconcile')">
      <h3>Rapprocher</h3>
      <Field v-model="rc.received_xof" label="Montant reçu sur le relevé (F CFA)" type="number" min="0" required :error="errors.received_xof" />
      <Field v-model="rc.provider_reference" label="Référence du relevé" required :error="errors.provider_reference" />
      <div class="row"><Btn kind="g" :loading="busy" :disabled="rc.received_xof === null || !rc.provider_reference" @click="reconcile">Rapprocher</Btn></div>
      <Field v-model="note" label="Signaler un écart (note)" type="textarea" :rows="2" :error="errors.note" />
      <div class="row"><Btn kind="r" :disabled="note.length < 5" :loading="busy" @click="flag">Signaler l'écart</Btn></div>
    </template>
    <h3>Écritures</h3>
    <div v-for="(e, i) in sel.entries || []" :key="i" class="small"><strong>{{ e.memo }}</strong><div v-for="(pp, j) in e.postings" :key="j">{{ pp.account }} : {{ fmt.xof(pp.amount) }}</div></div>
  </Modal>
</template>

<script setup>
import { ref, reactive } from 'vue';
import { get, post, fmt, download } from '../api.js';
import { can, notify, Btn, Kpi, Badge, Field, Tabs, Modal, DataTable, Pager, useList, useAction } from '../ui.js';

const KIND = { transport_fee: 'Frais de transport', payout: 'Reversement partenaire', commission: 'Commission', cod: 'Contre-remboursement' };
const { filters, res, loading, error, load, go } = useList('/platform/reconciliation', { tab: 'transactions', status: '', from: '', to: '' });
const cols = [{ key: 'reference', label: 'Référence' }, { key: 'kind', label: 'Type', fmt: (k) => KIND[k] || k }, { key: 'company', label: 'Partenaire' }, { key: 'net_xof', label: 'Net', right: true, fmt: fmt.xof },
  { key: 'received_xof', label: 'Reçu', right: true, fmt: fmt.xof }, { key: 'diff_xof', label: 'Écart', right: true }, { key: 'status', label: 'Statut' }, { key: 'created_at', label: 'Date', fmt: fmt.dt }];
const sel = ref(null), note = ref('');
const rc = reactive({ received_xof: null, provider_reference: '' });
const { busy, errors, run } = useAction();
async function open(r) {
  sel.value = r; note.value = ''; Object.assign(rc, { received_xof: r.received_xof ?? r.net_xof, provider_reference: r.provider_reference || '' });
  try { sel.value = (await get('/platform/reconciliation/' + r.id)).data; } catch (e) { notify(e.message, true); }
}
async function reconcile() {
  try { const r = await run(() => post('/platform/reconciliation/' + sel.value.id + '/reconcile', rc)); notify(r.data.status === 'reconciled' ? 'Opération rapprochée.' : 'Écart constaté : ' + fmt.xof(r.data.diff_xof) + '. Les reversements de ce partenaire sont bloqués.', r.data.status !== 'reconciled'); sel.value = null; load(); } catch {}
}
async function flag() { try { await run(() => post('/platform/reconciliation/' + sel.value.id + '/flag', { note: note.value }), { success: 'Écart signalé.' }); sel.value = null; load(); } catch {} }
</script>
