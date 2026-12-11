<template>
  <Modal drawer :title="'Lot ' + p.reference" @close="$emit('close')">
    <div class="stack">
      <div class="row"><Badge :s="p.status" :label="PS[p.status]" /><span class="small muted">{{ p.by_merchant ? 'Demandé par le commerçant' : 'Préparé' }} par {{ p.prepared_by || '—' }} le {{ fmt.dt(p.created_at) }}</span></div>
      <div v-if="p.by_merchant && p.status === 'prepared'" class="alert alert-info">Demande émise depuis l'application commerçant : vérifiez les encaissements et le compte bénéficiaire avant approbation.</div>
      <dl class="dl" style="grid-template-columns:120px 1fr"><dt>Brut</dt><dd class="num">{{ fmt.xof(p.gross_xof) }}</dd><dt>Frais</dt><dd class="num">{{ fmt.xof(p.fees_xof) }}</dd><dt>Net</dt><dd class="num"><strong>{{ fmt.xof(p.net_xof) }}</strong></dd>
        <dt>Approuvé</dt><dd>{{ p.approved_by ? p.approved_by + ' · ' + fmt.dt(p.approved_at) : '—' }}</dd><dt>Versé</dt><dd>{{ p.paid_at ? (p.confirmed_by || '') + ' · ' + fmt.dt(p.paid_at) + ' · réf. ' + p.proof_reference : '—' }}</dd>
        <template v-if="p.reject_reason"><dt>Motif de refus</dt><dd>{{ p.reject_reason }}</dd></template></dl>
      <div class="table-wrap"><table class="t"><thead><tr><th>Bénéficiaire</th><th>Compte</th><th class="right">Brut</th><th class="right">Frais</th><th class="right">Net</th></tr></thead>
        <tbody><tr v-for="(l, i) in p.lines" :key="i"><td>{{ l.beneficiary }}<div class="small muted">{{ Array.isArray(l.items) ? l.items.length + ' élément(s)' : '' }}</div></td><td>{{ l.masked }}</td><td class="right num">{{ fmt.xof(l.gross_xof) }}</td><td class="right num">{{ fmt.xof(l.fees_xof) }}</td><td class="right num">{{ fmt.xof(l.net_xof) }}</td></tr></tbody></table></div>
      <div v-if="p.mine && p.status === 'prepared'" class="alert alert-info">Vous avez préparé ce lot : une autre personne doit l'approuver.</div>
      <div class="row">
        <template v-if="p.status === 'prepared' && can('payouts.approve')"><Btn kind="g" :disabled="p.mine" @click="act = 'approve'">Approuver</Btn><Btn kind="r" :disabled="p.mine" @click="act = 'reject'">Refuser</Btn></template>
        <Btn v-if="p.status === 'approved' && can('payouts.confirm')" kind="p" @click="act = 'confirm'">{{ kind === 'merchant' ? 'Enregistrer la référence de paiement' : 'Confirmer le lot' }}</Btn>
      </div>
    </div>
  </Modal>
  <Modal v-if="act" :title="{ approve: 'Approuver le lot', reject: 'Refuser le lot', confirm: 'Confirmer le versement' }[act]" @close="act = ''">
    <div class="alert alert-warn">Bénéficiaires : {{ p.lines.map(l => l.beneficiary + ' (' + l.masked + ') ' + fmt.xof(l.net_xof)).join(' ; ') }}. Total net {{ fmt.xof(p.net_xof) }}.</div>
    <template v-if="act === 'confirm'">
      <p class="small">Exécution automatique via opérateur : BLOQUÉ (non configuré). Confirmez uniquement un versement réellement effectué, avec sa référence unique et sa preuve.</p>
      <Field v-model="reference" label="Référence du paiement" required :error="errors.reference" />
      <div class="field"><label for="pp">Preuve (PDF ou image) *</label><input id="pp" type="file" accept=".pdf,.jpg,.jpeg,.png" @change="file = $event.target.files[0]" /></div>
    </template>
    <Field v-if="act === 'reject'" v-model="reason" label="Motif (10 caractères minimum)" type="textarea" required :error="errors.reason" />
    <label class="row small" style="gap:8px"><input v-model="ok" type="checkbox" /> Je confirme les bénéficiaires et montants ci-dessus.</label>
    <template #foot><Btn kind="o" @click="act = ''">Annuler</Btn><Btn :kind="act === 'reject' ? 'r' : 'g'" :loading="busy" :disabled="!ok || (act === 'confirm' && (!reference || !file))" @click="doAct">Confirmer</Btn></template>
  </Modal>
</template>

<script setup>
import { ref } from 'vue';
import { post, fmt } from '../admin/api.js';
import { can, Btn, Badge, Field, Modal, useAction } from '../admin/ui.js';

const props = defineProps({ p: Object, kind: String });
const emit = defineEmits(['close', 'changed']);
const PS = { prepared: 'Préparé', approved: 'Approuvé', rejected: 'Refusé', paid: 'Versé' };
const act = ref(''), reason = ref(''), reference = ref(''), file = ref(null), ok = ref(false);
const { busy, errors, run } = useAction();
async function doAct() {
  const fd = new FormData(); fd.append('action', act.value); fd.append('confirm', '1');
  if (reason.value) fd.append('reason', reason.value);
  if (act.value === 'confirm') { fd.append('reference', reference.value); fd.append('proof', file.value); }
  try { const r = await run(() => post('/tenant/payouts/' + props.p.id + '/actions', fd), { success: 'Lot mis à jour.' }); act.value = ''; ok.value = false; emit('changed', r.data); } catch {}
}
</script>
