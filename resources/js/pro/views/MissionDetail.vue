<template>
  <div v-if="error" class="card empty" role="alert"><p>{{ error }}</p><Btn kind="o" @click="load">Réessayer</Btn></div>
  <div v-else-if="!m" class="skel" style="height:300px"></div>
  <template v-else>
    <div class="head-row">
      <div class="row"><h2 style="margin:0">{{ m.reference }}</h2><Badge :s="m.status" :label="m.status_label" /><span v-if="m.late" class="badge b-error">En retard</span><span v-if="m.incident_open" class="badge b-error">Incident ouvert</span></div>
      <div class="page-actions">
        <Btn v-if="m.can_assign && can('missions.assign')" kind="p" :to="'/pro/missions/' + m.id + '/attribution'">{{ m.courier ? 'Réattribuer' : 'Attribuer' }}</Btn>
        <Btn kind="o" @click="modal = 'contact'">Contacter</Btn>
        <Btn v-if="can('incidents.manage') && !['DELIVERED', 'CANCELLED', 'RETURNED'].includes(m.status)" kind="o" @click="open('incident')">Signaler un incident</Btn>
        <Btn v-if="m.status === 'FAILED_ATTEMPT' && can('missions.assign')" kind="o" @click="open('reschedule')">Programmer une relivraison</Btn>
        <Btn v-if="['FAILED_ATTEMPT', 'RESCHEDULED', 'COLLECTED'].includes(m.status) && can('missions.assign')" kind="o" @click="open('return')">Retour à l'expéditeur</Btn>
        <Btn v-if="m.status === 'RETURNING' && can('missions.assign')" kind="g" @click="open('confirm_return')">Confirmer le retour</Btn>
        <Btn v-if="m.payment.refundable_xof > 0 && can('refunds.prepare')" kind="o" :to="'/pro/remboursements/nouveau?mission=' + m.id">Remboursement</Btn>
        <Btn v-if="m.can_cancel && can('missions.cancel')" kind="t" style="color:var(--error)" @click="open('cancel')">Annuler la mission</Btn>
      </div>
    </div>
    <div class="grid g2">
      <section class="card"><h2>Chronologie</h2>
        <ul class="timeline"><li v-for="(e, i) in m.timeline" :key="i"><strong>{{ e.label }}</strong><div class="small muted">{{ fmt.dt(e.at) }} · {{ e.actor }}</div><div v-if="e.note" class="small">{{ e.note }}</div></li></ul>
      </section>
      <section class="card"><h2>Trajet</h2>
        <dl class="dl"><dt>Collecte</dt><dd>{{ m.origin_label }}<span v-if="m.origin && m.origin !== m.origin_label" class="muted"> ({{ m.origin }})</span></dd>
          <dt>Destination</dt><dd>{{ m.destination_label }}<span v-if="m.destination && m.destination !== m.destination_label" class="muted"> ({{ m.destination }})</span></dd>
          <dt>Service</dt><dd>{{ m.snapshot.service?.name || m.service || '—' }}</dd><dt>Échéance</dt><dd>{{ fmt.dt(m.due_at) }}</dd><dt>Zone</dt><dd>{{ m.zone || '—' }}</dd>
          <dt>Tentatives</dt><dd>{{ m.attempts ?? 0 }}</dd>
          <template v-if="m.return_reason"><dt>Motif du retour</dt><dd>{{ m.return_reason }}</dd><dt>Adresse de retour</dt><dd>{{ m.return_address }}</dd></template>
          <template v-if="m.cancel_reason"><dt>Motif d'annulation</dt><dd>{{ m.cancel_reason }}</dd></template>
        </dl>
      </section>
      <section class="card"><h2>Expéditeur et destinataire</h2>
        <dl class="dl"><dt>Expéditeur</dt><dd>{{ m.sender }} <span class="muted">· {{ m.sender_phone || '—' }}</span></dd><dt>Type</dt><dd>{{ m.owner_type === 'merchant' ? 'Commerçant' : 'Particulier' }}</dd>
          <dt>Destinataire</dt><dd>{{ m.recipient || '—' }} <span class="muted">· {{ m.recipient_phone || '—' }}</span></dd></dl>
      </section>
      <section class="card"><h2>Colis</h2>
        <dl class="dl"><dt>Poids</dt><dd>{{ m.weight_g ? (m.weight_g / 1000).toLocaleString('fr-FR') + ' kg' : '—' }}</dd><dt>Valeur déclarée</dt><dd>{{ fmt.xof(m.declared_value_xof) }}</dd>
          <dt>Preuves exigées</dt><dd>{{ (m.snapshot.proof_policy || []).map(p => PROOF[p] || p).join(', ') || '—' }}</dd></dl>
      </section>
      <section class="card"><h2>Livreur</h2>
        <dl v-if="m.courier" class="dl"><dt>Nom</dt><dd><RouterLink v-if="can('couriers.read')" :to="'/pro/livreurs/' + m.courier_id">{{ m.courier }}</RouterLink><span v-else>{{ m.courier }}</span></dd><dt>Téléphone</dt><dd>{{ m.courier_phone || '—' }}</dd><dt>Véhicule</dt><dd>{{ VEH[m.courier_vehicle] || '—' }}</dd></dl>
        <p v-else class="muted">Aucun livreur attribué.</p>
      </section>
      <section class="card"><h2>Frais et paiement</h2>
        <dl class="dl"><dt>Prix figé</dt><dd class="num">{{ fmt.xof(m.price_xof) }}</dd>
          <template v-if="m.snapshot.quote?.lines"><dt>Détail</dt><dd><div v-for="l in m.snapshot.quote.lines" :key="l.code" class="small">{{ l.label }} : {{ fmt.xof(l.amount) }}</div><div class="small muted">{{ m.snapshot.quote.tax_note }}</div></dd></template>
          <dt>Paiement</dt><dd>{{ PAY[m.payment.status] || m.payment.status || '—' }}</dd>
          <template v-if="m.payment.paid_xof !== undefined"><dt>Payé</dt><dd>{{ fmt.xof(m.payment.paid_xof) }}</dd><dt>Remboursable</dt><dd>{{ fmt.xof(m.payment.refundable_xof) }}</dd></template>
          <template v-if="m.cod_xof"><dt>COD</dt><dd>{{ fmt.xof(m.cod_xof) }} · <Badge :s="m.payment.cod_status" /></dd></template>
        </dl>
        <div v-if="m.payment.refunds?.length" class="stack small"><strong>Remboursements</strong><RouterLink v-for="r in m.payment.refunds" :key="r.public_id" :to="'/pro/remboursements/' + r.public_id">{{ r.reference }} · {{ fmt.xof(r.amount_xof) }} · {{ statusLabel(r.status) }}</RouterLink></div>
      </section>
      <section class="card"><h2>Preuves</h2>
        <div v-if="!m.proofs.length" class="muted">Aucune preuve enregistrée.</div>
        <div v-for="p in m.proofs" :key="p.id" class="row between"><span>{{ STAGE[p.stage] || p.stage }} · {{ PROOF[p.type] || p.type }} <span class="muted small">{{ fmt.dt(p.at) }}</span></span>
          <a v-if="p.has_file" class="btn btn-t sm" :href="'/api/v1/tenant/missions/' + m.id + '/proofs/' + p.id">Télécharger</a></div>
      </section>
      <section class="card"><h2>Incidents</h2>
        <div v-if="!m.incidents.length" class="muted">Aucun incident.</div>
        <div v-for="i in m.incidents" :key="i.public_id" class="row between"><span>{{ i.reference }} · {{ i.type }} <Badge :s="i.priority" /> <Badge :s="i.status" /></span><Btn v-if="can('incidents.read')" kind="t" sm :to="'/pro/incidents?ref=' + i.reference">Voir incident</Btn></div>
      </section>
    </div>

    <Modal v-if="modal === 'contact'" title="Contacts de la mission" @close="modal = ''">
      <p class="muted small">Numéros masqués : l'appel direct passe par le canal téléphonique de l'entreprise. Fournisseur d'appels masqués : BLOQUÉ (non configuré).</p>
      <dl class="dl"><dt>Expéditeur</dt><dd>{{ m.sender }} · {{ m.sender_phone || '—' }}</dd><dt>Destinataire</dt><dd>{{ m.recipient }} · {{ m.recipient_phone || '—' }}</dd><dt>Livreur</dt><dd>{{ m.courier || '—' }} · {{ m.courier_phone || '—' }}</dd></dl>
      <template #foot><Btn kind="o" @click="modal = ''">Fermer</Btn></template>
    </Modal>
    <Modal v-if="['cancel', 'incident', 'reschedule', 'return', 'confirm_return'].includes(modal)" :title="TITLES[modal]" @close="modal = ''">
      <div v-if="modal === 'cancel'" class="alert alert-warn">L'annulation n'est possible qu'avant la collecte. Elle libère le livreur et est visible par l'expéditeur.</div>
      <template v-if="modal === 'incident'">
        <Field v-model="form.type" label="Type" :options="INC" required />
        <Field v-model="form.priority" label="Priorité" :options="[{ value: 'low', label: 'Basse' }, { value: 'normal', label: 'Normale' }, { value: 'high', label: 'Haute' }, { value: 'urgent', label: 'Urgente' }]" required />
      </template>
      <Field v-if="modal === 'reschedule'" v-model="form.slot" label="Nouveau créneau" type="datetime-local" required :error="errors.slot" />
      <Field v-if="modal === 'return'" v-model="form.return_address" label="Adresse de retour" :placeholder="m.origin_label" help="Par défaut : adresse de collecte." />
      <div v-if="modal === 'confirm_return'" class="field"><label for="rp">Preuve de retour (photo ou reçu signé) *</label><input id="rp" type="file" accept=".pdf,.jpg,.jpeg,.png" @change="file = $event.target.files[0]" /><div v-if="errors.proof" class="err">{{ errors.proof[0] }}</div></div>
      <Field v-if="modal !== 'reschedule'" v-model="form.reason" :label="modal === 'incident' ? 'Description' : modal === 'confirm_return' ? 'Commentaire' : 'Motif'" type="textarea" :required="modal !== 'confirm_return'" :error="errors.reason" />
      <template #foot><Btn kind="o" @click="modal = ''">Annuler</Btn><Btn :kind="modal === 'cancel' ? 'r' : modal === 'confirm_return' ? 'g' : 'p'" :loading="busy" @click="act">Confirmer</Btn></template>
    </Modal>
  </template>
</template>

<script setup>
const PAY = { none: 'Aucun', paid: 'Payé en ligne', awaiting: 'En attente de paiement', cod: 'À encaisser à la livraison', refunded: 'Remboursé', partial_refund: 'Remboursé partiellement', invoice: 'Sur facture' };
import { ref, reactive, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { get, post, fmt } from '../../admin/api.js';
import { can, Btn, Badge, Field, Modal, statusLabel, useLoad, useAction } from '../../admin/ui.js';

const route = useRoute();
const VEH = { foot: 'À pied', bike: 'Vélo', moto: 'Moto', car: 'Voiture', van: 'Camionnette' };
const PROOF = { photo: 'Photo', otp: 'Code de remise', signature: 'Signature', receipt: 'Reçu', code: 'Code' };
const STAGE = { pickup: 'Collecte', delivery: 'Remise', return: 'Retour', failed: 'Tentative' };
const TITLES = { cancel: 'Annuler la mission', incident: 'Signaler un incident', reschedule: 'Programmer une relivraison', return: "Retour à l'expéditeur", confirm_return: 'Confirmer le retour' };
const INC = [['damaged', 'Colis endommagé'], ['address', 'Adresse introuvable'], ['absent', 'Destinataire absent'], ['delay', 'Retard'], ['accident', 'Accident / sécurité'], ['other', 'Autre']].map(([value, label]) => ({ value, label }));
const { data, error, load } = useLoad(() => get('/tenant/missions/' + route.params.id));
const m = ref(null);
const modal = ref(''), file = ref(null);
const form = reactive({ reason: '', type: 'other', priority: 'normal', slot: '', return_address: '' });
const { busy, errors, run } = useAction();
async function reload() { await load(); m.value = data.value?.data || null; }
function open(a) { Object.assign(form, { reason: '', type: 'other', priority: 'normal', slot: '', return_address: '' }); file.value = null; modal.value = a; }
async function act() {
  const a = modal.value;
  let body = { action: a, version: m.value.version, reason: form.reason };
  if (a === 'incident') Object.assign(body, { type: form.type, priority: form.priority });
  if (a === 'reschedule') body.slot = form.slot ? new Date(form.slot).toISOString() : '';
  if (a === 'return') body.return_address = form.return_address;
  if (a === 'confirm_return') { const fd = new FormData(); fd.append('action', a); fd.append('version', m.value.version); if (form.reason) fd.append('reason', form.reason); if (file.value) fd.append('proof', file.value); body = fd; }
  try { await run(() => post('/tenant/missions/' + m.value.id + '/actions', body), { success: 'Action enregistrée.', reload }); modal.value = ''; reload(); } catch {}
}
onMounted(reload);
</script>
