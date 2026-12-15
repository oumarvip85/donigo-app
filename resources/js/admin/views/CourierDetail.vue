<template>
  <div v-if="error" class="card empty" role="alert"><p>{{ error }}</p><Btn kind="o" @click="load">Réessayer</Btn></div>
  <div v-else-if="!c" class="skel" style="height:300px"></div>
  <template v-else>
    <div class="head-row">
      <div class="row"><h2 style="margin:0">{{ c.name }}</h2><Badge :s="c.status" /><Badge :s="c.documents_status" :label="c.documents_status === 'approved' ? 'Pièces validées' : DOCS[c.documents_status]" /><span v-if="c.restricted" class="badge b-error">Restreint</span></div>
      <div class="page-actions">
        <Btn v-if="can('couriers.suspend') && c.status === 'approved'" kind="o" style="color:var(--error)" @click="susp = 'suspend'; reason = ''">Suspendre</Btn>
        <Btn v-if="can('couriers.suspend') && c.status === 'suspended'" kind="g" @click="susp = 'reactivate'; reason = ''">Réactiver</Btn>
      </div>
    </div>
    <div v-if="c.status === 'suspended'" class="alert alert-error">Suspendu le {{ fmt.dt(c.suspended_at) }} : {{ c.suspension_reason }}. Aucune mission ni demande ; historique conservé.</div>
    <div class="grid g2">
      <section class="card"><h2>Profil</h2>
        <dl class="dl">
          <dt>Téléphone</dt><dd>{{ c.phone || '—' }}</dd><dt>E-mail</dt><dd>{{ c.email || '—' }} <span v-if="!c.email_verified" class="small muted">(non vérifié)</span></dd>
          <dt>Inscrit le</dt><dd>{{ fmt.dt(c.joined_at) }}</dd><dt>Approuvé le</dt><dd>{{ c.approved_at ? fmt.dt(c.approved_at) : '—' }}</dd>
          <dt>Plaque d’immatriculation</dt><dd>{{ c.plate_number || '—' }}</dd>
          <dt>Entreprise</dt><dd>{{ c.company || 'Indépendant (aucune entreprise)' }}</dd>
          <dt>Colis des particuliers</dt><dd>{{ c.marketplace && c.marketplace_opt_in ? 'Reçoit' : c.marketplace ? 'Autorisé, non activé par le livreur' : 'Non autorisé par l’entreprise' }}</dd>
          <dt>Missions</dt><dd>{{ c.missions }} · note {{ c.rating ?? '—' }}</dd>
        </dl>
      </section>
      <section class="card"><h2>Invitations d'entreprises</h2>
        <div v-if="!c.invitations.length" class="muted">Aucune invitation.</div>
        <ul class="timeline"><li v-for="(x, i) in c.invitations" :key="i"><strong>{{ x.company }}</strong> <Badge :s="x.status" /> <span class="small muted">· {{ fmt.dt(x.at) }}</span></li></ul>
      </section>
    </div>
    <div v-if="can('couriers.verify')" class="split">
      <section class="card stack">
        <h2 style="margin:0">Pièces déposées</h2>
        <div v-if="!c.documents.length" class="muted">Aucune pièce déposée. Le livreur les envoie depuis l'application Donigo Livreur.</div>
        <div v-for="x in c.documents" :key="x.id" :class="['pick', { sel: prev?.id === x.id }]" @click="prev = x">
          <div class="row between"><strong>{{ x.label }}</strong><Badge :s="x.status" :label="DOCS[x.status]" /></div>
          <div class="small muted">{{ x.name }} · {{ fmt.size(x.size) }} · {{ fmt.dt(x.at) }}</div>
          <div v-if="x.note" class="small">Note : {{ x.note }}</div>
          <div v-if="x.status === 'pending'" class="row" style="margin-top:8px"><Btn kind="g" sm :loading="busy" @click.stop="review(x, 'approved')">Valider</Btn><Btn kind="o" sm @click.stop="corr = x; note = ''">Demander correction</Btn></div>
        </div>
        <div v-if="prev" class="card" style="padding:8px">
          <div class="row between"><strong class="small">Aperçu : {{ prev.label }}</strong><a class="btn btn-t sm" :href="docUrl(prev)" target="_blank" rel="noopener">Agrandir</a></div>
          <img v-if="prev.mime?.startsWith('image/')" :src="docUrl(prev)" :alt="prev.label" style="max-width:100%;max-height:420px;display:block;margin-top:8px" />
          <object v-else-if="prev.mime === 'application/pdf'" :data="docUrl(prev)" type="application/pdf" style="width:100%;height:420px"><a :href="docUrl(prev)">Ouvrir le PDF</a></object>
        </div>
      </section>
      <section class="card stack">
        <h2 style="margin:0">Décision</h2>
        <Field v-model="vehicle" label="Véhicule" :options="vehicles" required :error="errors.vehicle" help="Détermine les pièces exigées." />
        <Field v-model="zone" label="Zone d'activité" />
        <ul style="list-style:none;padding:0;margin:0" class="stack">
          <li v-for="t in required" :key="t" class="row between"><span>{{ c.doc_types[t] }}</span><Badge :s="docStatus(t)" :label="docStatus(t) === 'approved' ? 'Validée' : docStatus(t) === 'missing' ? 'Manquante' : undefined" /></li>
        </ul>
        <Field v-model="reason" label="Motif" type="textarea" help="Obligatoire (10 caractères) pour refuser ou mettre en attente ; transmis au livreur." :error="errors.reason" />
        <div v-if="['pending', 'rejected'].includes(c.status)" class="row">
          <Btn kind="g" :disabled="!allOk" @click="dec = 'approve'">Approuver</Btn>
          <Btn kind="o" @click="dec = 'hold'">Mettre en attente</Btn>
          <Btn kind="r" @click="dec = 'reject'">Refuser</Btn>
        </div>
        <div v-else class="alert alert-info">Dossier déjà traité ({{ statusLabel(c.status) }}).</div>
      </section>
    </div>
    <section class="card"><h2>Journal</h2><div v-if="!c.decisions.length" class="muted">Aucune décision.</div>
      <ul class="timeline"><li v-for="(x, i) in c.decisions" :key="i"><strong>{{ DEC[x.decision] || x.decision }}</strong> <span class="small muted">· {{ x.actor || 'Système' }} · {{ fmt.dt(x.at) }}</span><div v-if="x.reason" class="small">{{ x.reason }}</div></li></ul></section>
    <Modal v-if="corr" :title="'Correction : ' + corr.label" @close="corr = null">
      <Field v-model="note" label="Correction demandée" type="textarea" required />
      <template #foot><Btn kind="o" @click="corr = null">Annuler</Btn><Btn kind="p" :loading="busy" @click="review(corr, 'correction')">Envoyer</Btn></template>
    </Modal>
    <Confirm v-if="dec" :title="{ approve: 'Approuver le livreur', hold: 'Mettre en attente', reject: 'Refuser le dossier' }[dec]" :danger="dec === 'reject'" :busy="busy" @close="dec = ''" @confirm="decide">
      <p v-if="dec === 'approve'">{{ c.name }} pourra travailler sur la plateforme ({{ VEH[vehicle] }}) et être invité par une entreprise.</p>
      <p v-else>Motif transmis au livreur : « {{ reason || '—' }} »</p>
    </Confirm>
    <Modal v-if="susp" :title="(susp === 'suspend' ? 'Suspendre ' : 'Réactiver ') + c.name" @close="susp = ''">
      <div v-if="susp === 'suspend'" class="alert alert-warn">Plus aucune mission ni demande. Ses missions en cours restent à réattribuer par son entreprise.</div>
      <Field v-model="reason" label="Motif (10 caractères minimum)" type="textarea" required :error="errors.reason" />
      <template #foot><Btn kind="o" @click="susp = ''">Annuler</Btn><Btn :kind="susp === 'suspend' ? 'r' : 'g'" :loading="busy" @click="suspend">Confirmer</Btn></template>
    </Modal>
  </template>
</template>

<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { get, post, fmt } from '../api.js';
import { can, Btn, Badge, Field, Modal, Confirm, statusLabel, useLoad, useAction } from '../ui.js';

const route = useRoute();
const DOCS = { approved: 'Validée', pending: 'À vérifier', correction: 'Correction demandée', submitted: 'Pièces déposées', missing: 'Pièces manquantes', on_hold: 'En attente' };
const DEC = { registered: 'Inscription', approved: 'Approuvé', rejected: 'Refusé', on_hold: 'Mis en attente', suspended: 'Suspendu', reactivated: 'Réactivé', document_approved: 'Pièce validée', document_correction: 'Correction demandée', joined: 'A rejoint', left: 'A quitté', removed: 'Retiré par l’entreprise' };
const { data, error, load } = useLoad(() => get('/platform/couriers/' + route.params.id));
const c = computed(() => data.value?.data);
const VEH = computed(() => c.value?.vehicles || {});
const vehicles = computed(() => Object.entries(VEH.value).map(([value, label]) => ({ value, label })));
const prev = ref(null), corr = ref(null), note = ref(''), reason = ref(''), dec = ref(''), vehicle = ref(''), zone = ref(''), susp = ref('');
const { busy, errors, run } = useAction();
watch(c, (v) => { if (v) { vehicle.value ||= v.vehicle || ''; zone.value ||= v.zone || ''; } });
const required = computed(() => c.value?.requirements?.[vehicle.value] || ['identity']);
const docStatus = (t) => { const ds = c.value.documents.filter((x) => x.type === t); return ds.some((x) => x.status === 'approved') ? 'approved' : ds.length ? ds[0].status : 'missing'; };
const allOk = computed(() => vehicle.value && required.value.every((t) => docStatus(t) === 'approved'));
const base = () => '/platform/couriers/' + c.value.id;
const docUrl = (x) => '/api/v1' + base() + '/documents/' + x.id;
async function review(x, decision) { try { await run(() => post(base() + '/documents/' + x.id + '/review', { decision, note: decision === 'correction' ? note.value : null }), { success: decision === 'approved' ? 'Pièce validée.' : 'Correction demandée au livreur.' }); corr.value = null; load(); } catch {} }
async function decide() { try { await run(() => post(base() + '/decision', { decision: dec.value, reason: reason.value || null, vehicle: vehicle.value || null, zone: zone.value || null }), { success: 'Décision enregistrée et notifiée au livreur.' }); dec.value = ''; reason.value = ''; load(); } catch { dec.value = ''; } }
async function suspend() { try { await run(() => post(base() + '/suspension', { action: susp.value, reason: reason.value }), { success: 'Statut mis à jour.' }); susp.value = ''; reason.value = ''; load(); } catch {} }
onMounted(load);
</script>
