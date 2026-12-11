<template>
  <div v-if="error" class="card empty" role="alert"><p>{{ error }}</p><Btn kind="o" @click="load">Réessayer</Btn></div>
  <div v-else-if="!f" class="skel" style="height:300px"></div>
  <template v-else>
    <div class="head-row">
      <div class="row"><h2 style="margin:0">{{ f.reference }}</h2><Badge :s="f.status" :label="RS[f.status]" /><strong>{{ fmt.xof(f.amount_xof) }}</strong></div>
      <div class="page-actions">
        <template v-if="f.status === 'requested' && can('refunds.approve')">
          <Btn kind="g" :disabled="f.mine" @click="act = 'approve'">Approuver</Btn><Btn kind="r" :disabled="f.mine" @click="act = 'reject'">Refuser</Btn>
        </template>
        <Btn v-if="f.status === 'approved' && can('refunds.confirm')" kind="o" @click="act = 'confirm'">Marquer comme traité</Btn>
        <Btn kind="o" to="/pro/remboursements">Retour</Btn>
      </div>
    </div>
    <div v-if="f.mine && f.status === 'requested'" class="alert alert-info">Vous avez préparé cette demande : une autre personne doit l'approuver.</div>
    <div class="split">
      <section class="card"><h2>Demande</h2>
        <dl class="dl"><dt>Raison</dt><dd>{{ REASONS[f.reason] }}</dd><dt>Moyen</dt><dd>{{ METHODS[f.method] }}</dd><dt>Justification</dt><dd>{{ f.note || '—' }}</dd><dt>Réclamation</dt><dd>{{ f.claim || '—' }}</dd>
          <dt>Référence fournisseur</dt><dd>{{ f.provider_reference || '—' }}</dd><dt>Preuve</dt><dd><a v-if="f.has_proof" :href="'/api/v1/tenant/refunds/' + f.id + '/proof'">Télécharger</a><span v-else>—</span></dd>
          <template v-if="f.reject_reason"><dt>Motif de refus</dt><dd>{{ f.reject_reason }}</dd></template></dl>
        <h3 style="margin-top:16px">Chronologie</h3>
        <ul class="timeline"><li>Demandé par {{ f.prepared_by }} · {{ fmt.dt(f.created_at) }}</li><li v-if="f.approved_by">{{ f.status === 'rejected' ? 'Refusé' : 'Approuvé' }} par {{ f.approved_by }} · {{ fmt.dt(f.approved_at) }}</li><li v-if="f.paid_at">Versé, confirmé par {{ f.processed_by }} · {{ fmt.dt(f.paid_at) }}</li></ul>
      </section>
      <section class="card"><h2>Commande</h2>
        <dl class="dl" style="grid-template-columns:120px 1fr"><dt>Commande</dt><dd><RouterLink :to="'/pro/missions/' + f.shipment_detail.id">{{ f.shipment }}</RouterLink></dd><dt>Client</dt><dd>{{ f.customer }}</dd><dt>Payé</dt><dd>{{ fmt.xof(f.shipment_detail.paid_xof) }}</dd><dt>Reste remboursable</dt><dd>{{ fmt.xof(f.shipment_detail.refundable_xof) }}</dd></dl>
      </section>
    </div>
    <Modal v-if="act" :title="{ approve: 'Approuver le remboursement', reject: 'Refuser le remboursement', confirm: 'Marquer comme traité' }[act]" @close="act = ''">
      <template v-if="act === 'confirm'">
        <p class="small">Exécution via le fournisseur de paiement : BLOQUÉ (non configuré). Confirmez uniquement un remboursement réellement effectué hors plateforme, avec sa référence et sa preuve.</p>
        <Field v-model="reference" label="Référence de l'opération (fournisseur / banque)" required :error="errors.reference" />
        <div class="field"><label for="pf">Preuve (PDF ou image) *</label><input id="pf" type="file" accept=".pdf,.jpg,.jpeg,.png" @change="file = $event.target.files[0]" /></div>
      </template>
      <Field v-else v-model="reason" :label="act === 'reject' ? 'Motif (10 caractères minimum)' : 'Commentaire'" type="textarea" :required="act === 'reject'" :error="errors.reason" />
      <template #foot><Btn kind="o" @click="act = ''">Annuler</Btn><Btn :kind="act === 'reject' ? 'r' : 'g'" :loading="busy" :disabled="act === 'confirm' && (!reference || !file)" @click="doAct">Confirmer</Btn></template>
    </Modal>
  </template>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { get, post, fmt } from '../../admin/api.js';
import { can, Btn, Badge, Field, Modal, useLoad, useAction } from '../../admin/ui.js';
import { REASONS, METHODS, RS } from '../refund.js';

const route = useRoute();
const { data, error, load } = useLoad(() => get('/tenant/refunds/' + route.params.id));
const f = computed(() => data.value?.data);
const act = ref(''), reason = ref(''), reference = ref(''), file = ref(null);
const { busy, errors, run } = useAction();
async function doAct() {
  let body = { action: act.value, reason: reason.value || null };
  if (act.value === 'confirm') { body = new FormData(); body.append('action', 'confirm'); body.append('reference', reference.value); body.append('proof', file.value); }
  try { await run(() => post('/tenant/refunds/' + f.value.id + '/actions', body), { success: 'Remboursement mis à jour.', reload: load }); act.value = ''; load(); } catch {}
}
onMounted(load);
</script>
