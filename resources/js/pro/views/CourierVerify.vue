<template>
  <div v-if="error" class="card empty" role="alert"><p>{{ error }}</p><Btn kind="o" @click="load">Réessayer</Btn></div>
  <div v-else-if="!c" class="skel" style="height:300px"></div>
  <template v-else>
    <div class="head-row"><div class="row"><h2 style="margin:0">{{ c.name }}</h2><Badge :s="c.status" /><Badge :s="c.documents_status" /></div><Btn kind="o" :to="'/pro/livreurs/' + c.id">Fiche livreur</Btn></div>
    <div class="split">
      <section class="card stack">
        <h2 style="margin:0">Documents</h2>
        <div v-if="!c.documents.length" class="muted">Aucun document déposé par le livreur.</div>
        <div v-for="x in c.documents" :key="x.id" :class="['pick', { sel: prev?.id === x.id }]" @click="prev = x">
          <div class="row between"><strong>{{ x.label }}</strong><Badge :s="x.status" /></div>
          <div class="small muted">{{ x.name }} · {{ fmt.size(x.size) }} · {{ x.source === 'staff' ? 'ajouté par l’équipe' : 'déposé par le livreur' }} · {{ fmt.dt(x.at) }}</div>
          <div v-if="x.note" class="small">Note : {{ x.note }}</div>
          <div v-if="x.status === 'pending'" class="row" style="margin-top:8px"><Btn kind="g" sm :loading="busy" @click.stop="review(x, 'approved')">Valider</Btn><Btn kind="o" sm @click.stop="corr = x; note = ''">Demander correction</Btn></div>
        </div>
        <div v-if="prev" class="card" style="padding:8px">
          <div class="row between"><strong class="small">Aperçu : {{ prev.label }}</strong><a class="btn btn-t sm" :href="docUrl(prev)" target="_blank" rel="noopener">Agrandir</a></div>
          <img v-if="prev.mime?.startsWith('image/')" :src="docUrl(prev)" :alt="prev.label" style="max-width:100%;max-height:420px;display:block;margin-top:8px" />
          <object v-else-if="prev.mime === 'application/pdf'" :data="docUrl(prev)" type="application/pdf" style="width:100%;height:420px"><a :href="docUrl(prev)">Ouvrir le PDF</a></object>
        </div>
        <div class="row" style="align-items:end">
          <Field v-model="up.type" label="Ajouter une pièce" :options="Object.entries(c.doc_types).map(([value, label]) => ({ value, label }))" />
          <input type="file" aria-label="Fichier" accept=".pdf,.jpg,.jpeg,.png" @change="up.file = $event.target.files[0]" />
          <Btn kind="o" :disabled="!up.type || !up.file" :loading="busy" @click="upload">Téléverser</Btn>
        </div>
      </section>
      <section class="card stack">
        <h2 style="margin:0">Checklist</h2>
        <Field v-model="vehicle" label="Véhicule" :options="vehicles" required :error="errors.vehicle" help="Détermine les pièces exigées (paramètres)." />
        <Field v-model="zone" label="Zone d'activité" />
        <ul style="list-style:none;padding:0;margin:0" class="stack">
          <li v-for="t in required" :key="t" class="row between"><span>{{ c.doc_types[t] }}</span><Badge :s="docStatus(t)" :label="docStatus(t) === 'approved' ? 'Validée' : docStatus(t) === 'missing' ? 'Manquante' : undefined" /></li>
        </ul>
        <Field v-model="reason" label="Commentaire / motif" type="textarea" help="Obligatoire (10 caractères) pour refuser ou mettre en attente." :error="errors.reason" />
        <div v-if="['pending', 'rejected'].includes(c.status)" class="row">
          <Btn kind="g" :disabled="!allOk" @click="dec = 'approve'">Approuver le dossier</Btn>
          <Btn kind="o" @click="dec = 'hold'">Mettre en attente</Btn>
          <Btn kind="r" @click="dec = 'reject'">Refuser</Btn>
        </div>
        <div v-else class="alert alert-info">Dossier déjà traité ({{ statusLabel(c.status) }}).</div>
        <h3 style="margin-top:8px">Journal de décision</h3>
        <ul class="timeline"><li v-for="(x, i) in c.decisions" :key="i"><span class="small"><strong>{{ x.decision }}</strong> · {{ x.actor || 'Système' }} · {{ fmt.dt(x.at) }}</span><div v-if="x.reason" class="small">{{ x.reason }}</div></li></ul>
      </section>
    </div>
    <Modal v-if="corr" :title="'Correction : ' + corr.label" @close="corr = null">
      <Field v-model="note" label="Correction demandée" type="textarea" required />
      <template #foot><Btn kind="o" @click="corr = null">Annuler</Btn><Btn kind="p" :loading="busy" @click="review(corr, 'correction')">Envoyer</Btn></template>
    </Modal>
    <Confirm v-if="dec" :title="{ approve: 'Approuver le dossier', hold: 'Mettre en attente', reject: 'Refuser le dossier' }[dec]" :danger="dec === 'reject'" :busy="busy" @close="dec = ''" @confirm="decide">
      <p v-if="dec === 'approve'">{{ c.name }} pourra se déclarer disponible et recevoir des missions ({{ vehicles.find(v => v.value === vehicle)?.label }}).</p>
      <p v-else>Motif transmis au livreur : « {{ reason || '—' }} »</p>
    </Confirm>
  </template>
</template>

<script setup>
import { ref, reactive, computed, watch, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { get, post, fmt } from '../../admin/api.js';
import { Btn, Badge, Field, Modal, Confirm, statusLabel, useLoad, useAction } from '../../admin/ui.js';

const route = useRoute(), router = useRouter();
const VEH = { foot: 'À pied', bike: 'Vélo', moto: 'Moto', car: 'Voiture', van: 'Fourgon' };
const vehicles = Object.entries(VEH).map(([value, label]) => ({ value, label }));
const { data, error, load } = useLoad(() => get('/tenant/couriers/' + route.params.id));
const c = computed(() => data.value?.data);
const prev = ref(null), corr = ref(null), note = ref(''), reason = ref(''), dec = ref(''), vehicle = ref(''), zone = ref('');
const up = reactive({ type: '', file: null });
const { busy, errors, run } = useAction();
watch(c, (v) => { if (v) { vehicle.value ||= v.vehicle || ''; zone.value ||= v.zone || ''; } });
const REQ = { foot: ['identity'], bike: ['identity'], moto: ['identity', 'license', 'insurance', 'vehicle'], car: ['identity', 'license', 'insurance', 'vehicle'], van: ['identity', 'license', 'insurance', 'vehicle'] };
const required = computed(() => (vehicle.value === c.value?.vehicle ? c.value.required_documents : REQ[vehicle.value] || ['identity']));
const docStatus = (t) => { const ds = c.value.documents.filter((x) => x.type === t); return ds.some((x) => x.status === 'approved') ? 'approved' : ds.length ? ds[0].status : 'missing'; };
const allOk = computed(() => vehicle.value && required.value.every((t) => docStatus(t) === 'approved'));
const docUrl = (x) => '/api/v1/tenant/couriers/' + c.value.id + '/documents/' + x.id;
async function review(x, decision) { try { await run(() => post(docUrl(x).replace('/api/v1', '') + '/review', { decision, note: decision === 'correction' ? note.value : null }), { success: decision === 'approved' ? 'Pièce validée.' : 'Correction demandée.' }); corr.value = null; load(); } catch {} }
async function upload() { const fd = new FormData(); fd.append('type', up.type); fd.append('file', up.file); try { await run(() => post('/tenant/couriers/' + c.value.id + '/documents', fd), { success: 'Pièce ajoutée.' }); up.type = ''; up.file = null; load(); } catch {} }
async function decide() {
  try { await run(() => post('/tenant/couriers/' + c.value.id + '/decision', { decision: dec.value, reason: reason.value || null, vehicle: vehicle.value || null, zone: zone.value || null }), { success: 'Décision enregistrée.' }); dec.value = ''; router.push('/pro/livreurs/' + c.value.id); } catch { dec.value = ''; }
}
onMounted(load);
</script>
