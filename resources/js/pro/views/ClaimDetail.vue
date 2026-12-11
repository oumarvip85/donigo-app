<template>
  <div v-if="error" class="card empty" role="alert"><p>{{ error }}</p><Btn kind="o" @click="load">Réessayer</Btn></div>
  <div v-else-if="!c" class="skel" style="height:300px"></div>
  <template v-else>
    <div class="card row between" style="background:var(--primary-soft)">
      <div class="row"><h2 style="margin:0">{{ c.reference }}</h2><Badge :s="c.status" :label="CS[c.status]" /><span>{{ c.reason_label }}</span></div>
      <div class="row"><span>Demandé <strong>{{ fmt.xof(c.amount_requested_xof) }}</strong></span><span v-if="c.amount_approved_xof">· approuvé <strong>{{ fmt.xof(c.amount_approved_xof) }}</strong></span></div>
    </div>
    <div class="split">
      <div class="stack">
        <section class="card"><h2>Description du client</h2><p style="white-space:pre-wrap;margin:0">{{ c.description }}</p>
          <div v-if="c.attachments.length" class="row" style="margin-top:12px"><a v-for="a in c.attachments" :key="a.index" class="btn btn-o sm" :href="'/api/v1/tenant/claims/' + c.id + '/attachments/' + a.index">{{ a.name }}</a></div>
          <p v-else class="small muted">Aucune pièce jointe.</p></section>
        <section class="card"><h2>Chronologie et échanges</h2>
          <ul class="timeline"><li v-for="(e, i) in c.events" :key="i"><span class="small"><strong>{{ EV[e.type] || e.type }}</strong> · {{ e.actor }} · {{ fmt.dt(e.at) }} <span v-if="!e.visible_to_owner" class="badge b-warn">Interne</span></span><div v-if="e.body" class="small" style="white-space:pre-wrap">{{ e.body }}</div></li></ul>
          <div v-if="can('claims.decide')" class="stack" style="margin-top:12px">
            <Field v-model="body" label="Message, note ou motif de décision" type="textarea" :error="errors.body" />
            <div class="row">
              <Btn kind="o" :loading="busy" @click="act('note')">Note interne</Btn>
              <Btn v-if="!c.assignee" kind="o" :loading="busy" @click="act('take')">Prendre en charge</Btn>
              <template v-if="open">
                <Btn kind="o" :loading="busy" @click="act('request_info')">Demander un justificatif</Btn>
                <Btn kind="g" @click="approve = true; amount = c.amount_requested_xof">Approuver</Btn>
                <Btn kind="r" :loading="busy" @click="act('reject')">Refuser</Btn>
                <Btn v-if="!c.escalated" kind="t" :loading="busy" @click="act('escalate')">Escalader à la plateforme</Btn>
              </template>
            </div>
            <p class="small muted">Les décisions et demandes sont visibles par le client ; les notes internes non.</p>
          </div>
        </section>
      </div>
      <div class="stack">
        <section class="card"><h2>Dossier colis</h2><dl class="dl" style="grid-template-columns:120px 1fr"><dt>Colis</dt><dd><RouterLink :to="'/pro/missions/' + c.shipment_id">{{ c.shipment }}</RouterLink></dd><dt>Statut</dt><dd><Badge :s="c.shipment_detail.status" :label="c.shipment_detail.status_label" /></dd><dt>Client</dt><dd>{{ c.owner }}</dd><dt>Livreur</dt><dd>{{ c.shipment_detail.courier || '—' }}</dd></dl></section>
        <section class="card"><h2>Couverture</h2><dl class="dl" style="grid-template-columns:120px 1fr"><dt>Valeur déclarée</dt><dd>{{ fmt.xof(c.declared_value_xof) }}</dd><dt>Payé</dt><dd>{{ fmt.xof(c.paid_xof) }}</dd><dt>Remboursable</dt><dd>{{ fmt.xof(c.refundable_xof) }}</dd></dl>
          <p class="small muted">Approuver ne rembourse pas : le remboursement est une opération séparée, approuvée puis confirmée avec preuve.</p>
          <div v-for="r in c.refunds" :key="r.public_id" class="small"><RouterLink :to="'/pro/remboursements/' + r.public_id">{{ r.reference }}</RouterLink> · {{ fmt.xof(r.amount_xof) }} · {{ statusLabel(r.status) }}</div>
          <Btn v-if="c.status === 'approved' && can('refunds.prepare') && c.refundable_xof > 0" kind="p" :to="'/pro/remboursements/nouveau?mission=' + c.shipment_id + '&claim=' + c.id">Créer un remboursement</Btn></section>
        <section v-if="c.decision_reason" class="card"><h2>Décision</h2><p class="small" style="margin:0">{{ c.decision_reason }}</p><p class="small muted">{{ c.decided_by }} · {{ fmt.dt(c.decided_at) }}</p></section>
      </div>
    </div>
    <Modal v-if="approve" title="Approuver la réclamation" @close="approve = false">
      <Field v-model="amount" label="Montant approuvé (F CFA)" type="number" min="1" :max="c.amount_requested_xof" required :error="errors.amount_xof" :help="'Maximum : ' + fmt.xof(c.amount_requested_xof)" />
      <Field v-model="body" label="Motif (10 caractères minimum)" type="textarea" required />
      <template #foot><Btn kind="o" @click="approve = false">Annuler</Btn><Btn kind="g" :loading="busy" @click="act('approve')">Approuver</Btn></template>
    </Modal>
  </template>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { get, post, fmt } from '../../admin/api.js';
import { can, Btn, Badge, Field, Modal, statusLabel, useLoad, useAction } from '../../admin/ui.js';

const route = useRoute();
const CS = { open: 'Ouverte', awaiting_info: 'Éléments demandés', approved: 'Approuvée', rejected: 'Refusée', escalated: 'Escaladée' };
const EV = { created: 'Ouverture', take: 'Prise en charge', note: 'Note interne', request_info: 'Justificatif demandé', approve: 'Approuvée', reject: 'Refusée', escalate: 'Escaladée', reply: 'Réponse du client', info: 'Éléments fournis' };
const { data, error, load } = useLoad(() => get('/tenant/claims/' + route.params.id));
const c = computed(() => data.value?.data);
const open = computed(() => ['open', 'awaiting_info'].includes(c.value?.status));
const body = ref(''), approve = ref(false), amount = ref(null);
const { busy, errors, run } = useAction();
async function act(action) {
  try { await run(() => post('/tenant/claims/' + c.value.id + '/actions', { action, body: body.value || null, amount_xof: action === 'approve' ? amount.value : null }), { success: 'Réclamation mise à jour.', reload: load }); body.value = ''; approve.value = false; load(); } catch {}
}
onMounted(load);
</script>
