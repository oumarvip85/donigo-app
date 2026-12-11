<template>
  <div v-if="error" class="card"><DataTable :error="error" @retry="load" /></div>
  <div v-else-if="!b" class="card"><div class="skel" style="height:220px"></div></div>
  <template v-else>
    <div class="head-row">
      <div><h2 style="margin:0">Lot {{ b.reference }} <Badge :s="b.status" :label="b.status === 'approved' ? 'Validé' : undefined" /></h2><div class="muted">{{ b.company }} · {{ fmt.date(b.period_start) }} → {{ fmt.date(b.period_end) }}</div></div>
      <div class="page-actions">
        <Btn v-if="can('exports.create')" kind="o" @click="download('/platform/payouts/' + b.id + '/export')">Exporter CSV</Btn>
        <Btn v-if="b.status === 'prepared' && can('payouts.approve')" kind="g" :loading="busy" @click="approve">Valider le lot</Btn>
        <Btn v-if="b.status === 'approved' && can('payouts.confirm')" kind="p" @click="conf = { proof_reference: '', proof_verified: false }">Confirmer le versement</Btn>
        <Btn v-if="['prepared', 'approved'].includes(b.status) && can('payouts.approve')" kind="r" @click="cancel = { reason: '' }">Annuler le lot</Btn>
      </div>
    </div>
    <div v-for="a in b.anomalies" :key="a" class="alert alert-error">{{ a }}</div>
    <div v-if="b.status === 'approved'" class="alert alert-info">Exécutez le virement ou le transfert depuis votre moyen de paiement, puis confirmez ici avec la référence de l'opération. Aucun paiement n'est déclenché automatiquement : le fournisseur de paiement n'est pas configuré.</div>
    <div class="grid g4">
      <Kpi label="Brut" :value="fmt.xof(b.gross_xof)" /><Kpi label="Commission" :value="fmt.xof(b.commission_xof)" /><Kpi label="Net à verser" :value="fmt.xof(b.net_xof)" /><Kpi label="Opérations" :value="fmt.int(b.tx_count)" />
    </div>
    <div class="split">
      <section class="card stack">
        <h2>Écritures comptables</h2>
        <div v-for="(e, i) in b.entries" :key="i" style="border-bottom:1px solid var(--border);padding-bottom:8px">
          <strong>{{ e.memo }}</strong> <span class="muted small">{{ fmt.dt(e.at) }}</span>
          <table class="t"><tr v-for="(pp, j) in e.postings" :key="j"><td>{{ pp.account }}</td><td class="right num">{{ pp.amount > 0 ? 'Débit ' + fmt.xof(pp.amount) : 'Crédit ' + fmt.xof(-pp.amount) }}</td></tr></table>
        </div>
      </section>
      <aside class="card stack">
        <h2>Circuit de validation</h2>
        <dl class="dl"><dt>Bénéficiaire</dt><dd>{{ b.beneficiary_masked }}</dd><dt>Préparé par</dt><dd>{{ b.prepared_by || '—' }}</dd><dt>Validé par</dt><dd>{{ b.approved_by || '—' }}</dd>
          <dt>Confirmé par</dt><dd>{{ b.confirmed_by || '—' }}</dd><dt>Preuve</dt><dd>{{ b.proof_reference || '—' }}</dd><dt>Versé le</dt><dd>{{ fmt.dt(b.paid_at) }}</dd>
          <template v-if="b.cancel_reason"><dt>Annulation</dt><dd>{{ b.cancel_reason }}</dd></template></dl>
        <h3>Journal</h3>
        <ol class="timeline"><li v-for="(j, i) in b.journal" :key="i">{{ j.action }} — {{ j.actor_label }} <span class="muted small">{{ fmt.dt(j.created_at) }}</span><div v-if="j.reason" class="small">{{ j.reason }}</div></li></ol>
      </aside>
    </div>
    <Modal v-if="conf" title="Confirmer le versement" @close="conf = null">
      <p class="muted">Montant : <strong>{{ fmt.xof(b.net_xof) }}</strong> vers {{ b.beneficiary_masked }}.</p>
      <Field v-model="conf.proof_reference" label="Référence de l'opération (preuve)" required :error="errors.proof_reference" />
      <label class="check"><input v-model="conf.proof_verified" type="checkbox" />J'ai vérifié que l'opération a bien été exécutée pour ce montant.</label>
      <template #foot><Btn kind="o" @click="conf = null">Annuler</Btn><Btn kind="p" :loading="busy" :disabled="conf.proof_reference.length < 4 || !conf.proof_verified" @click="confirmPaid">Confirmer</Btn></template>
    </Modal>
    <Confirm v-if="cancel" title="Annuler ce lot ?" confirm-label="Annuler le lot" :busy="busy" :disabled="cancel.reason.length < 5" @close="cancel = null" @confirm="doCancel">
      <p>Le montant réservé redevient disponible pour le partenaire.</p>
      <Field v-model="cancel.reason" label="Motif" type="textarea" required :error="errors.reason" />
    </Confirm>
  </template>
</template>

<script setup>
import { ref, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { get, post, fmt, download } from '../api.js';
import { can, Btn, Badge, Kpi, Field, Modal, Confirm, DataTable, useLoad, useAction } from '../ui.js';

const route = useRoute();
const { data: b, error, load } = useLoad(async () => (await get('/platform/payouts/' + route.params.id)).data);
const conf = ref(null), cancel = ref(null);
const { busy, errors, run } = useAction();
const act = async (path, body, msg) => { try { await run(() => post('/platform/payouts/' + b.value.id + path, body), { success: msg, reload: load }); conf.value = null; cancel.value = null; load(); } catch {} };
const approve = () => act('/approve', {}, 'Lot validé.');
const confirmPaid = () => act('/confirm', conf.value, 'Versement confirmé et inscrit au registre.');
const doCancel = () => act('/cancel', cancel.value, 'Lot annulé, fonds libérés.');
onMounted(load);
</script>
