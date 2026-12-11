<template>
  <div v-if="error" class="card empty" role="alert"><p>{{ error }}</p><Btn kind="o" @click="load">Réessayer</Btn></div>
  <div v-else-if="!m" class="skel" style="height:300px"></div>
  <template v-else>
    <div class="head-row">
      <div class="row"><h2 style="margin:0">{{ m.merchant.name }}</h2><Badge :s="m.status" /><span class="small muted">ID {{ m.id }}</span></div>
      <div class="page-actions">
        <Btn v-if="can('merchants.manage') && !['rejected'].includes(m.status)" kind="o" :to="'/pro/commercants/' + m.id + '/conditions'">Modifier</Btn>
        <Btn v-if="can('merchants.manage') && m.draft_terms && ['draft', 'needs_info', 'approved'].includes(m.status)" kind="p" :loading="busy" @click="submit">Soumettre pour approbation</Btn>
        <Btn v-if="can('merchants.approve') && m.draft_terms && ['draft', 'pending', 'needs_info', 'approved'].includes(m.status)" kind="g" @click="open('approve')">Approuver</Btn>
        <Btn v-if="can('merchants.approve') && ['draft', 'pending'].includes(m.status)" kind="o" @click="open('needs_info')">Demander une correction</Btn>
        <Btn v-if="can('merchants.approve') && ['draft', 'pending', 'needs_info'].includes(m.status)" kind="r" @click="open('reject')">Refuser</Btn>
        <Btn v-if="can('merchants.approve') && m.status === 'approved'" kind="t" style="color:var(--error)" @click="open('suspend')">Suspendre</Btn>
        <Btn v-if="can('merchants.approve') && m.status === 'suspended'" kind="g" @click="open('reactivate')">Réactiver</Btn>
      </div>
    </div>
    <div v-if="m.decision_reason && m.status !== 'approved'" class="alert alert-warn">Motif : {{ m.decision_reason }}</div>
    <div class="grid g4">
      <Kpi label="Envois" :value="fmt.int(m.stats.shipments)" :hint="'Dernier : ' + fmt.date(m.stats.last_at)" />
      <Kpi label="Dépenses transport" :value="fmt.xof(m.stats.spent_xof)" />
      <Kpi v-if="m.cod" label="COD disponible" :value="fmt.xof(m.cod.available_xof)" :hint="'En attente de rapprochement : ' + fmt.xof(m.cod.pending_xof)" />
      <Kpi label="Conditions en vigueur" :value="m.current_terms ? 'v' + m.current_terms.version : 'Aucune'" :hint="m.draft_terms ? 'v' + m.draft_terms.version + ' en brouillon' : ''" />
    </div>
    <div class="grid g3">
      <section class="card"><h2>Contact</h2><dl class="dl" style="grid-template-columns:90px 1fr"><dt>Nom</dt><dd>{{ m.merchant.contact_name }}</dd><dt>E-mail</dt><dd>{{ m.merchant.contact_email }}</dd><dt>Téléphone</dt><dd>{{ m.merchant.contact_phone }}</dd></dl></section>
      <section class="card"><h2>Adresse</h2><p style="margin:0">{{ m.merchant.address || '—' }}<br />{{ m.merchant.city }}</p><p class="small muted">Secteur : {{ m.merchant.activity || '—' }} · RCCM : {{ m.merchant.registration_number || '—' }}</p></section>
      <section class="card"><h2>Facturation</h2>
        <dl v-if="m.current_terms" class="dl" style="grid-template-columns:110px 1fr"><dt>Mode</dt><dd>{{ BILL[m.current_terms.billing_mode] }}</dd><dt>Crédit</dt><dd>{{ fmt.xof(m.current_terms.credit_limit_xof) }}</dd><dt>COD</dt><dd>{{ m.current_terms.cod_enabled ? 'Oui, plafond ' + fmt.xof(m.current_terms.cod_limit_xof) + ', frais ' + m.current_terms.cod_fee_bps / 100 + ' %' : 'Non' }}</dd></dl>
        <p v-else class="muted">Aucune condition approuvée : crédit et COD inactifs.</p>
        <div v-if="m.payout_account" class="small">Compte de reversement : {{ m.payout_account.method }} {{ m.payout_account.masked }} <Badge :s="m.payout_account.verified ? 'approved' : 'pending'" :label="m.payout_account.verified ? 'Vérifié' : 'À vérifier'" />
          <Btn v-if="!m.payout_account.verified && m.status === 'approved' && can('merchants.approve')" kind="o" sm @click="verifyOpen = true">Vérifier</Btn></div>
      </section>
    </div>
    <Tabs v-model="tab" :tabs="tabs" label="Sections" />
    <section v-if="tab === 'lots'" class="card"><DataTable :cols="scols" :rows="m.shipments" clickable empty-text="Aucun envoi." @row="(r) => (lot = r)">
      <template #c-status="{ row }"><Badge :s="row.status" :label="row.status_label" /></template><template #c-created_at="{ row }">{{ fmt.dt(row.created_at) }}</template></DataTable></section>
    <section v-if="tab === 'terms'" class="card stack">
      <div v-for="t in m.terms_history" :key="t.version" class="card" style="padding:12px">
        <div class="row between"><strong>Version {{ t.version }}</strong><Badge :s="t.status" :label="TS[t.status]" /></div>
        <div class="small">{{ BILL[t.billing_mode] }} · crédit {{ fmt.xof(t.credit_limit_xof) }} · services {{ (t.services || []).join(', ') || 'tous' }} · COD {{ t.cod_enabled ? fmt.xof(t.cod_limit_xof) + ' / ' + t.cod_fee_bps / 100 + ' %' : 'non' }} · reversement {{ FREQ[t.payout_frequency] || '—' }}</div>
        <div class="small muted">Créée par {{ t.by || '—' }} le {{ fmt.dt(t.created_at) }}<span v-if="t.approved_by"> · approuvée par {{ t.approved_by }} le {{ fmt.dt(t.approved_at) }}</span></div>
        <div v-if="t.required_documents?.length" class="small">Pièces exigées : {{ t.required_documents.join(', ') }}</div>
        <a v-if="t.has_contract" class="btn btn-o sm" style="margin-top:6px" :href="'/api/v1/tenant/merchants/' + m.id + '/contract/' + t.version">Télécharger le contrat ({{ t.contract_name }})</a>
      </div>
      <div v-if="can('merchants.manage')" class="row"><input type="file" accept=".pdf" aria-label="Contrat PDF" @change="contract = $event.target.files[0]" /><Btn kind="o" :disabled="!contract" :loading="busy" @click="uploadContract">Joindre un contrat (PDF)</Btn></div>
    </section>
    <section v-if="tab === 'docs'" class="card stack">
      <p class="small muted" style="margin:0">Pièces déposées par le commerçant lors de son inscription<span v-if="m.submitted_at"> · dossier transmis le {{ fmt.dt(m.submitted_at) }}</span>.</p>
      <div v-if="!m.documents.length" class="muted">Aucune pièce déposée.</div>
      <div v-for="d in m.documents" :key="d.id" class="row between"><span><strong>{{ DOC[d.type] || d.type }}</strong> <span class="small muted">{{ d.name }} · {{ Math.ceil(d.size / 1024) }} Ko · {{ fmt.dt(d.created_at) }}</span></span>
        <a class="btn btn-o sm" :href="'/api/v1' + base() + '/documents/' + d.id">Télécharger</a></div>
    </section>
    <section v-if="tab === 'invoices'" class="card">
      <DataTable :cols="icols" :rows="m.invoices || []" empty-text="Aucune facture émise. Les factures sont émises le 1er du mois pour les envois sur facture du mois écoulé.">
        <template #c-amount_xof="{ row }">{{ fmt.xof(row.amount_xof) }}</template>
        <template #c-status="{ row }"><Badge :s="row.status === 'paid' ? 'approved' : row.overdue ? 'rejected' : 'pending'" :label="row.status === 'paid' ? 'Réglée' : row.status === 'cancelled' ? 'Annulée' : row.overdue ? 'En retard' : 'À régler'" /></template>
        <template #c-due_on="{ row }">{{ fmt.date(row.due_on) }}</template>
        <template #c-actions="{ row }"><div class="row" style="justify-content:flex-end">
          <a class="btn btn-o sm" :href="'/api/v1' + base() + '/invoices/' + row.id + '/pdf'">PDF</a>
          <Btn v-if="row.status === 'issued' && can('payouts.confirm')" kind="p" sm @click="openPay(row)">Enregistrer un règlement</Btn>
          <span v-if="row.status === 'paid'" class="small muted">Réf. {{ row.payment_reference }}</span></div></template>
      </DataTable>
      <p class="small muted">Aucun paiement en ligne n'est configuré : le règlement est enregistré ici à réception (virement, espèces), avec une référence unique et une preuve.</p>
    </section>
    <Modal v-if="pay" :title="'Règlement ' + pay.number" @close="pay = null">
      <div class="alert alert-info">Montant : {{ fmt.xof(pay.amount_xof) }}. L'écriture de trésorerie et le reçu commerçant sont générés à la confirmation.</div>
      <Field v-model="payRef" label="Référence du paiement *" :error="errors.reference" placeholder="ex. VIR-2026-0042" />
      <div class="field"><label for="pay-proof">Preuve (PDF, JPG, PNG · 5 Mo max) *</label><input id="pay-proof" type="file" accept=".pdf,.jpg,.jpeg,.png" @change="payProof = $event.target.files[0]" /><div v-if="errors.proof" class="err">{{ errors.proof }}</div></div>
      <label class="row small"><input v-model="payOk" type="checkbox" /> Je confirme avoir reçu ce règlement.</label>
      <template #foot><Btn kind="o" @click="pay = null">Annuler</Btn><Btn kind="p" :disabled="!payRef || !payProof || !payOk" :loading="busy" @click="recordPay">Enregistrer</Btn></template>
    </Modal>
    <section v-if="tab === 'members'" class="card stack">
      <div v-if="!m.members.length" class="muted">Aucun membre actif côté commerçant.</div>
      <div v-for="(x, i) in m.members" :key="i" class="row between"><span>{{ x.name }} <span class="muted small">{{ x.email }}</span></span><span class="small">{{ x.role }}</span></div>
      <div v-if="m.invitations.length" class="small muted">Invitations en attente : {{ m.invitations.map(i => i.email).join(', ') }}</div>
      <template v-if="can('merchants.manage') && !m.members.length">
        <Field v-model="invEmail" label="E-mail du responsable" type="email" :placeholder="m.merchant.contact_email" />
        <Btn kind="p" :loading="busy" @click="invite">Inviter le responsable</Btn>
        <div v-if="link" :class="['alert', link.mailed ? 'alert-success' : 'alert-warn']">{{ link.mailed ? 'Invitation envoyée.' : 'E-mail non envoyé : transmettez ce lien par un canal sûr.' }}<div class="small" style="word-break:break-all">{{ link.link }}</div></div>
      </template>
    </section>
    <section v-if="tab === 'history'" class="card"><ul class="timeline"><li v-for="(e, i) in m.history" :key="i"><strong>{{ EV[e.type] || e.type }}</strong> <span class="small muted">· {{ e.actor }} · {{ fmt.dt(e.at) }}</span><div v-if="e.body" class="small">{{ e.body }}</div></li></ul></section>

    <Modal v-if="lot" drawer :title="'Envoi ' + lot.reference" @close="lot = null">
      <dl class="dl" style="grid-template-columns:110px 1fr"><dt>Statut</dt><dd><Badge :s="lot.status" :label="lot.status_label" /></dd><dt>Trajet</dt><dd>{{ lot.origin }} → {{ lot.destination }}</dd><dt>Destinataire</dt><dd>{{ lot.recipient }}</dd><dt>Prix</dt><dd>{{ fmt.xof(lot.price_xof) }}</dd><dt>COD</dt><dd>{{ fmt.xof(lot.cod_xof) }}</dd><dt>Livreur</dt><dd>{{ lot.courier || '—' }}</dd></dl>
      <Btn kind="p" :to="'/pro/missions/' + lot.id">Ouvrir la mission</Btn>
    </Modal>
    <Modal v-if="dec" :title="DT[dec]" @close="dec = ''">
      <div v-if="dec === 'approve'" class="alert alert-info">Approuve les conditions v{{ m.draft_terms?.version }} : {{ BILL[m.draft_terms?.billing_mode] }}, crédit {{ fmt.xof(m.draft_terms?.credit_limit_xof) }}, COD {{ m.draft_terms?.cod_enabled ? 'activé' : 'désactivé' }}. Rien d'autre n'est activé implicitement.</div>
      <Field v-model="reason" :label="dec === 'approve' ? 'Commentaire (facultatif)' : 'Motif (10 caractères minimum)'" type="textarea" :required="dec !== 'approve'" :error="errors.reason" />
      <template #foot><Btn kind="o" @click="dec = ''">Annuler</Btn><Btn :kind="['reject', 'suspend'].includes(dec) ? 'r' : dec === 'needs_info' ? 'o' : 'g'" :loading="busy" @click="decide">Confirmer</Btn></template>
    </Modal>
    <Confirm v-if="verifyOpen" title="Vérifier le compte de reversement" :danger="false" :busy="busy" @close="verifyOpen = false" @confirm="verify">
      <p>Confirmez avoir vérifié le titulaire du compte {{ m.payout_account.method }} {{ m.payout_account.masked }} (justificatif hors plateforme).</p>
    </Confirm>
  </template>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { get, post, fmt } from '../../admin/api.js';
import { can, Btn, Kpi, Badge, Tabs, Field, Modal, Confirm, DataTable, useLoad, useAction } from '../../admin/ui.js';

const route = useRoute();
const BILL = { prepaid: 'Prépayé', invoice: 'Sur facture' };
const FREQ = { weekly: 'hebdomadaire', biweekly: 'bimensuel', monthly: 'mensuel' };
const TS = { draft: 'Brouillon', approved: 'En vigueur', superseded: 'Remplacée' };
const DT = { approve: 'Approuver les conditions', needs_info: 'Demander une correction', reject: 'Refuser la relation', suspend: 'Suspendre le commerçant', reactivate: 'Réactiver le commerçant' };
const EV = { requested: 'Demande du commerçant', created: 'Création', updated: 'Mise à jour', submitted: 'Soumis', approve: 'Approuvé', needs_info: 'Correction demandée', reject: 'Refusé', suspend: 'Suspendu', reactivate: 'Réactivé', contract: 'Contrat', invited: 'Invitation', account_verified: 'Compte vérifié' };
const { data, error, load } = useLoad(() => get('/tenant/merchants/' + route.params.id));
const m = computed(() => data.value?.data);
const tab = ref('lots'), lot = ref(null), dec = ref(''), reason = ref(''), contract = ref(null), invEmail = ref(''), link = ref(null), verifyOpen = ref(false);
const tabs = computed(() => [{ value: 'lots', label: 'Lots' }, { value: 'terms', label: 'Conditions et contrats' }, { value: 'docs', label: 'Dossier' }, ...(m.value?.invoices ? [{ value: 'invoices', label: 'Factures' }] : []), { value: 'members', label: 'Membres' }, { value: 'history', label: 'Historique' }]);
const DOC = { registry: 'Registre du commerce', identity: 'Pièce d\'identité', tax: 'Attestation fiscale', address: 'Justificatif d\'adresse', other: 'Autre pièce' };
const icols = [{ key: 'number', label: 'Numéro' }, { key: 'period', label: 'Période' }, { key: 'amount_xof', label: 'Montant', right: true }, { key: 'due_on', label: 'Échéance' }, { key: 'status', label: 'Statut' }, { key: 'actions', label: '' }];
const pay = ref(null), payRef = ref(''), payProof = ref(null), payOk = ref(false);
function openPay(row) { pay.value = row; payRef.value = ''; payProof.value = null; payOk.value = false; }
async function recordPay() { const fd = new FormData(); fd.append('reference', payRef.value); fd.append('proof', payProof.value); fd.append('confirm', '1'); try { await run(() => post(base() + '/invoices/' + pay.value.id + '/payment', fd), { success: 'Règlement enregistré, reçu disponible pour le commerçant.' }); pay.value = null; load(); } catch {} }
const scols = [{ key: 'reference', label: 'Référence' }, { key: 'recipient', label: 'Destinataire' }, { key: 'price_xof', label: 'Prix', right: true, fmt: fmt.xof }, { key: 'status', label: 'Statut' }, { key: 'created_at', label: 'Créé' }];
const { busy, errors, run } = useAction();
const base = () => '/tenant/merchants/' + route.params.id;
function open(x) { dec.value = x; reason.value = ''; }
async function decide() { try { await run(() => post(base() + '/decision', { decision: dec.value, reason: reason.value || null }), { success: 'Décision enregistrée et notifiée au commerçant.' }); dec.value = ''; load(); } catch {} }
async function submit() { try { await run(() => post(base() + '/submit'), { success: 'Soumis pour approbation.' }); load(); } catch {} }
async function uploadContract() { const fd = new FormData(); fd.append('file', contract.value); try { await run(() => post(base() + '/contract', fd), { success: 'Contrat joint à la version en brouillon.' }); contract.value = null; load(); } catch {} }
async function invite() { try { link.value = (await run(() => post(base() + '/invite', { email: invEmail.value || null }))).data; load(); } catch {} }
async function verify() { try { await run(() => post(base() + '/payout-account/verify', { confirm: true }), { success: 'Compte vérifié.' }); verifyOpen.value = false; load(); } catch { verifyOpen.value = false; } }
onMounted(load);
</script>
