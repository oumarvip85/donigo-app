<template>
  <div class="head-row">
    <p class="muted small" style="margin:0">Un encaissement par le livreur n'est pas une remise au commerçant : remise d'espèces → rapprochement → reversement.</p>
    <div class="page-actions"><Btn v-if="can('exports.create')" kind="o" @click="download('/tenant/cod', filters)">Exporter</Btn></div>
  </div>
  <div class="grid g4">
    <Kpi label="Attendus (non encaissés)" :value="fmt.xof(res?.kpis.expected_xof)" :loading="!res" />
    <Kpi label="Encaissés par les livreurs" :value="fmt.xof(res?.kpis.collected_xof)" :loading="!res" />
    <Kpi label="Remis par les livreurs" :value="fmt.xof(res?.kpis.remitted_xof)" :loading="!res" />
    <Kpi label="Non rapprochés" :value="fmt.int(res?.kpis.unreconciled)" :loading="!res" />
  </div>
  <section class="card stack">
    <div class="filters">
      <Field v-model="filters.from" label="Du" type="date" /><Field v-model="filters.to" label="Au" type="date" />
      <Field v-model="filters.courier" label="Livreur" :options="res?.couriers || []" placeholder="Tous" />
      <Field v-model="filters.merchant" label="Commerce" :options="res?.merchants || []" placeholder="Tous" />
      <Field v-model="filters.method" label="Mode" :options="[{ value: 'cash', label: 'Espèces' }, { value: 'mobile_money', label: 'Mobile Money' }]" placeholder="Tous" />
      <Field v-model="filters.status" label="Statut" :options="Object.entries(CS).map(([value, label]) => ({ value, label }))" placeholder="Tous" />
    </div>
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" clickable empty-text="Aucun encaissement à la livraison." @retry="load" @reset="reset" @row="openDrawer">
      <template #c-shipment="{ row }"><strong>{{ row.shipment }}</strong><div class="small muted">{{ row.merchant }}</div></template>
      <template #c-transport="{ row }">{{ fmt.xof(row.transport_xof) }}<div class="small muted">{{ row.transport_status || '' }}</div></template>
      <template #c-method="{ row }">{{ MT[row.method] || '—' }}</template>
      <template #c-received="{ row }">{{ row.remitted_xof !== null ? fmt.xof(row.remitted_xof) : row.collected_xof !== null ? fmt.xof(row.collected_xof) + ' (encaissé)' : '—' }}</template>
      <template #c-gap="{ row }"><span :style="row.gap_xof ? 'color:var(--error);font-weight:600' : ''">{{ row.gap_xof === null ? '—' : fmt.xof(row.gap_xof) }}</span></template>
      <template #c-status="{ row }"><Badge :s="row.status === 'reconciled' && !row.debt ? 'reconciled' : row.status" :label="CS[row.status]" /> <span v-if="row.debt" class="badge b-warn">Dette non apurée</span></template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
  <Modal v-if="cur" drawer :title="'COD ' + cur.shipment" @close="cur = null">
    <div v-if="!det" class="skel" style="height:200px"></div>
    <div v-else class="stack">
      <dl class="dl" style="grid-template-columns:140px 1fr"><dt>Commerce</dt><dd>{{ det.merchant }}</dd><dt>Livreur</dt><dd>{{ det.courier || '—' }}</dd><dt>Marchandise</dt><dd>{{ fmt.xof(det.goods_xof) }}</dd><dt>Transport (séparé)</dt><dd>{{ fmt.xof(det.transport_xof) }}</dd>
        <dt>Encaissé</dt><dd>{{ det.collected_xof !== null ? fmt.xof(det.collected_xof) + ' · ' + (MT[det.method] || '') + ' · ' + fmt.dt(det.collected_at) : '—' }}</dd>
        <dt>Remis</dt><dd>{{ det.remitted_xof !== null ? fmt.xof(det.remitted_xof) + ' · réf. ' + det.remit_reference + ' · ' + fmt.dt(det.remitted_at) : '—' }}</dd>
        <dt>Rapproché</dt><dd>{{ fmt.dt(det.reconciled_at) }}</dd><dt>Écart</dt><dd>{{ det.gap_xof === null ? '—' : fmt.xof(det.gap_xof) }}</dd><template v-if="det.discrepancy_note"><dt>Motif d'écart</dt><dd>{{ det.discrepancy_note }}</dd></template></dl>
      <a v-if="det.has_receipt" class="btn btn-o sm" :href="'/api/v1/tenant/cod/' + det.id + '/receipt'">Reçu de remise</a>
      <div><strong>Preuves</strong><div v-for="p in det.proofs" :key="p.id" class="small"><a v-if="p.has_file" :href="'/api/v1/tenant/missions/' + det.shipment_id + '/proofs/' + p.id">{{ p.stage }} · {{ p.type }}</a><span v-else>{{ p.stage }} · {{ p.type }}</span></div><div v-if="!det.proofs.length" class="small muted">Aucune.</div></div>
      <div><strong>Chronologie</strong><ul class="timeline"><li v-for="(e, i) in det.timeline" :key="i" class="small">{{ e.label }} · {{ fmt.dt(e.at) }}<span v-if="e.note"> — {{ e.note }}</span></li></ul></div>
      <div class="row">
        <Btn v-if="det.status === 'collected' && can('cod.record')" kind="p" @click="open('remit')">Enregistrer remise d'espèces</Btn>
        <Btn v-if="['remitted', 'discrepancy'].includes(det.status) && can('cod.reconcile')" kind="g" @click="open('reconcile')">Rapprocher</Btn>
        <Btn v-if="['collected', 'remitted'].includes(det.status) && can('cod.reconcile')" kind="o" @click="open('flag')">Signaler un écart</Btn>
        <Btn kind="t" :to="'/pro/missions/' + det.shipment_id">Voir la mission</Btn>
      </div>
    </div>
  </Modal>
  <Modal v-if="act" :title="{ remit: 'Remise d’espèces du livreur', reconcile: 'Rapprocher', flag: 'Signaler un écart' }[act]" @close="act = ''">
    <template v-if="act === 'remit'">
      <p class="small">Encaissé par {{ det.courier }} : {{ fmt.xof(det.collected_xof) }}.</p>
      <Field v-model="amount" label="Montant réellement remis (F CFA)" type="number" min="0" :max="det.collected_xof" required :error="errors.amount_xof" />
      <Field v-model="reference" label="Référence de remise (unique)" required :error="errors.reference" />
      <div class="field"><label for="rc">Reçu (facultatif)</label><input id="rc" type="file" accept=".pdf,.jpg,.jpeg,.png" @change="file = $event.target.files[0]" /></div>
    </template>
    <p v-if="act === 'reconcile'" class="small">Attendu {{ fmt.xof(det.expected_xof) }}, remis {{ fmt.xof(det.remitted_xof) }}. {{ det.gap_xof ? 'Écart de ' + fmt.xof(det.gap_xof) + ' : justification obligatoire.' : 'Aucun écart.' }}</p>
    <Field v-if="act !== 'remit'" v-model="note" label="Justification" type="textarea" :required="act === 'flag' || !!det.gap_xof" :error="errors.note" />
    <label class="row small" style="gap:8px"><input v-model="ok" type="checkbox" /> Je confirme ces informations.</label>
    <template #foot><Btn kind="o" @click="act = ''">Annuler</Btn><Btn :kind="act === 'flag' ? 'o' : act === 'reconcile' ? 'g' : 'p'" :loading="busy" :disabled="!ok" @click="doAct">Confirmer</Btn></template>
  </Modal>
</template>

<script setup>
import { ref } from 'vue';
import { get, post, fmt, download } from '../../admin/api.js';
import { can, Btn, Kpi, Badge, Field, Modal, DataTable, Pager, useList, useAction } from '../../admin/ui.js';

const CS = { expected: 'Attendu', collected: 'Encaissé, non remis', remitted: 'Remis, à rapprocher', discrepancy: 'Écart signalé', reconciled: 'Rapproché', settled: 'Reversé au commerçant', cancelled: 'Annulé' };
const MT = { cash: 'Espèces', mobile_money: 'Mobile Money' };
const { filters, res, loading, error, load, filtered, reset, go } = useList('/tenant/cod', { from: '', to: '', courier: '', merchant: '', method: '', status: '' });
const cols = [{ key: 'shipment', label: 'Envoi' }, { key: 'goods_xof', label: 'Marchandise', right: true, fmt: fmt.xof }, { key: 'transport', label: 'Transport dû' }, { key: 'method', label: 'Mode' }, { key: 'expected_xof', label: 'Attendu', right: true, fmt: fmt.xof }, { key: 'received', label: 'Reçu' }, { key: 'gap', label: 'Écart', right: true }, { key: 'status', label: 'Statut' }];
const cur = ref(null), det = ref(null), act = ref(''), amount = ref(null), reference = ref(''), note = ref(''), file = ref(null), ok = ref(false);
const { busy, errors, run } = useAction();
async function openDrawer(r) { cur.value = r; det.value = null; try { det.value = (await get('/tenant/cod/' + r.id)).data; } catch { cur.value = null; } }
function open(a) { act.value = a; amount.value = det.value.collected_xof; reference.value = ''; note.value = ''; file.value = null; ok.value = false; }
async function doAct() {
  const fd = new FormData(); fd.append('action', act.value); fd.append('confirm', '1');
  if (act.value === 'remit') { fd.append('amount_xof', amount.value ?? ''); fd.append('reference', reference.value); if (file.value) fd.append('receipt', file.value); } else if (note.value) fd.append('note', note.value);
  try { await run(() => post('/tenant/cod/' + det.value.id + '/actions', fd), { success: 'Encaissement mis à jour.' }); act.value = ''; openDrawer(cur.value); load(); } catch {}
}
</script>
