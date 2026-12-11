<template>
  <div v-if="error" class="card"><DataTable :error="error" @retry="load" /></div>
  <div v-else-if="!d" class="card"><div class="skel" style="height:220px"></div></div>
  <div v-else class="split">
    <div class="stack">
      <section class="card">
        <h2>Litige {{ d.reference }} <Badge :s="d.status" :label="d.status === 'rejected' ? 'Rejeté' : undefined" /> <Badge :s="d.priority" /></h2>
        <dl class="dl"><dt>Motif</dt><dd>{{ d.reason }}</dd><dt>Montant en jeu</dt><dd>{{ fmt.xof(d.amount_xof) }}</dd><dt>Partenaire</dt><dd>{{ d.company || '—' }}</dd>
          <dt>Livraison</dt><dd>{{ d.shipment ? d.shipment.reference + ' — ' + statusLabel(d.shipment.status) : '—' }}</dd><dt>Ouvert par</dt><dd>{{ d.opened_by }}</dd><dt>Ouvert le</dt><dd>{{ fmt.dt(d.created_at) }}</dd>
          <dt>Responsable</dt><dd>{{ d.assignee || 'Non assigné' }}</dd><template v-if="d.decision_reason"><dt>Décision</dt><dd>{{ d.decision_reason }} ({{ fmt.dt(d.decided_at) }})</dd></template></dl>
      </section>
      <section class="card">
        <h2>Chronologie</h2>
        <ol class="timeline"><li v-for="(e, i) in d.timeline" :key="i" :class="{ internal: e.internal }"><strong>{{ TYPES[e.type] || e.type }}</strong> <span v-if="e.internal" class="badge b-warn">Interne</span> — {{ e.actor || 'Système' }} <span class="muted small">{{ fmt.dt(e.at) }}</span><div v-if="e.body" class="small" style="white-space:pre-wrap">{{ e.body }}</div></li></ol>
        <div v-if="!d.timeline.length" class="muted">Aucun événement.</div>
      </section>
    </div>
    <aside class="card stack" style="position:sticky;top:90px">
      <h2>Traitement</h2>
      <template v-if="can('disputes.assign') && !closed">
        <Field v-model="assignee" label="Assigner à" :options="d.agents.map((a) => ({ value: a.id, label: a.name }))" />
        <Btn kind="o" :disabled="!assignee" :loading="busy && cur === 'assign'" @click="act('assign')">Assigner</Btn>
      </template>
      <Field v-model="body" label="Message / motif" type="textarea" :error="errors.body" help="Note interne, demande d'éléments ou motif de décision." />
      <Btn v-if="can('disputes.assign')" kind="o" :disabled="!body.trim()" :loading="busy && cur === 'note'" @click="act('note')">Ajouter une note interne</Btn>
      <Btn v-if="can('disputes.assign') && !closed" kind="o" :disabled="!body.trim()" :loading="busy && cur === 'request_info'" @click="act('request_info')">Demander des éléments</Btn>
      <template v-if="can('disputes.decide') && !closed">
        <Btn kind="g" :disabled="body.trim().length < 5" @click="decision = 'approve'">Donner raison au demandeur</Btn>
        <Btn kind="r" :disabled="body.trim().length < 5" @click="decision = 'reject'">Rejeter la réclamation</Btn>
        <p class="small muted" style="margin:0">Une compensation financière éventuelle passera par le registre comptable lors du traitement du paiement ; aucun remboursement automatique n'est déclenché (fournisseur de paiement non configuré).</p>
      </template>
    </aside>
    <Confirm v-if="decision" :title="decision === 'approve' ? 'Clore en faveur du demandeur ?' : 'Rejeter la réclamation ?'" :danger="decision === 'reject'" :busy="busy" @close="decision = ''" @confirm="act(decision)">
      <p>Décision définitive, communiquée aux parties. Motif : « {{ body }} »</p>
    </Confirm>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { get, post, fmt } from '../api.js';
import { can, Btn, Badge, Field, Confirm, DataTable, statusLabel, useLoad, useAction } from '../ui.js';

const TYPES = { opened: 'Ouverture', note: 'Note', info_requested: 'Éléments demandés', assigned: 'Assignation', approved: 'Décision favorable', rejected: 'Rejet', message: 'Message' };
const route = useRoute();
const { data: d, error, load } = useLoad(async () => (await get('/platform/disputes/' + route.params.id)).data);
const closed = computed(() => ['resolved', 'rejected'].includes(d.value?.status));
const body = ref(''), assignee = ref(''), cur = ref(''), decision = ref('');
const { busy, errors, run } = useAction();
async function act(action) {
  cur.value = action;
  try { d.value = (await run(() => post('/platform/disputes/' + d.value.id + '/actions', { action, body: body.value || null, assignee_id: assignee.value || null }), { success: 'Litige mis à jour.', reload: load })).data; body.value = ''; } catch {} finally { decision.value = ''; }
}
onMounted(load);
</script>
