<template>
  <div v-if="loadErr" class="card"><DataTable :error="loadErr" @retry="init" /></div>
  <div v-else-if="id && !c" class="card"><div class="skel" style="height:200px"></div></div>
  <form v-else class="split" novalidate @submit.prevent="save">
    <div class="stack">
      <section class="card stack">
        <h2>Entreprise</h2>
        <div class="grid g2">
          <Field v-model="f.legal_name" label="Raison sociale" required :error="errors.legal_name" />
          <Field v-model="f.trade_name" label="Nom commercial" required :error="errors.trade_name" />
          <Field v-model="f.registration_number" label="N° RCCM" :error="errors.registration_number" />
          <Field v-model="f.tax_id" label="N° compte contribuable" :error="errors.tax_id" />
          <Field v-model="f.city" label="Ville principale" required :error="errors.city" />
          <Field v-model="zonesText" label="Zones de couverture prévues" help="Séparées par des virgules (ex. Cocody, Plateau)" :error="errors.zones" />
        </div>
      </section>
      <section class="card stack">
        <h2>Responsable</h2>
        <div class="grid g2">
          <Field v-model="f.contact_name" label="Nom complet" required :error="errors.contact_name" />
          <Field v-model="f.contact_email" label="E-mail" type="email" required :error="errors.contact_email" />
          <Field v-model="f.contact_phone" label="Téléphone" type="tel" placeholder="+225 07 00 00 00 00" required :error="errors.contact_phone" />
        </div>
      </section>
      <section class="card stack">
        <h2>Facturation</h2>
        <div class="grid g2">
          <Field v-model="f.billing_mode" label="Mode" required :options="[{ value: 'subscription', label: 'Abonnement' }, { value: 'commission', label: 'Commission' }, { value: 'mixed', label: 'Mixte' }]" :error="errors.billing_mode" />
          <Field v-model="f.plan_version_id" label="Offre" :options="plans" placeholder="— À choisir avant approbation —" :error="errors.plan_version_id" :help="plans.length ? '' : 'Aucune offre publiée : créez-en une dans Offres.'" />
        </div>
      </section>
      <section v-if="c" class="card stack">
        <h2>Pièces justificatives</h2>
        <p class="muted small" style="margin:0">PDF, JPG ou PNG. Stockage privé, accès journalisé.</p>
        <div v-for="(t, k) in c.document_types" :key="k" class="row between" style="border-bottom:1px solid var(--border);padding-bottom:10px">
          <div><strong>{{ t.label }}</strong> <span v-if="t.required" class="badge b-warn">Obligatoire</span>
            <div v-for="d in docsOf(k)" :key="d.id" class="small row"><a v-if="can('partners.documents')" :href="'/api/v1/platform/partners/' + c.id + '/documents/' + d.id" target="_blank" rel="noopener">{{ d.name }}</a><span v-else>{{ d.name }}</span> <span class="muted">{{ fmt.size(d.size) }}</span>
              <Btn v-if="['draft', 'needs_info'].includes(c.status)" kind="t" sm :label="'Retirer ' + d.name" @click="removeDoc(d)"><Icon n="trash" :size="16" /></Btn></div>
          </div>
          <label v-if="['draft', 'needs_info', 'pending'].includes(c.status)" class="btn btn-o sm" style="cursor:pointer">
            <input type="file" accept=".pdf,.jpg,.jpeg,.png" class="sr-only" @change="upload(k, $event)" />{{ uploading === k ? 'Envoi…' : 'Ajouter' }}
          </label>
        </div>
      </section>
    </div>
    <aside class="card stack" style="position:sticky;top:90px">
      <h2>{{ c ? c.trade_name : 'Nouveau dossier' }}</h2>
      <div v-if="c" class="row"><Badge :s="c.status" /></div>
      <div v-if="c?.missing?.length" class="alert alert-warn"><strong>Manquant :</strong> {{ c.missing.join(', ') }}.</div>
      <Btn kind="p" type="submit" :loading="busy" :disabled="c && c.status === 'rejected'">{{ c ? 'Enregistrer' : 'Créer le brouillon' }}</Btn>
      <Btn v-if="c && ['draft', 'needs_info'].includes(c.status)" kind="g" :loading="sBusy" :disabled="c.missing.length > 0" @click="submit">Soumettre pour examen</Btn>
      <Btn v-if="c" kind="o" :to="'/admin/partenaires/' + c.id">Voir la fiche</Btn>
      <Btn kind="t" @click="$router.back()">Annuler</Btn>
    </aside>
  </form>
</template>

<script setup>
import { ref, reactive, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { get, post, put, del, fmt } from '../api.js';
import { can, notify, Btn, Field, Badge, Icon, DataTable, useAction } from '../ui.js';

const route = useRoute(), router = useRouter();
const id = route.params.id;
const c = ref(null), loadErr = ref(''), plans = ref([]), uploading = ref('');
const f = reactive({ legal_name: '', trade_name: '', registration_number: '', tax_id: '', city: '', contact_name: '', contact_email: '', contact_phone: '+225 ', billing_mode: 'commission', plan_version_id: '' });
const zonesText = ref('');
const { busy, errors, run } = useAction();
const { busy: sBusy, run: sRun } = useAction();

function fill(x) {
  c.value = x;
  Object.keys(f).forEach((k) => (f[k] = x[k] ?? ''));
  f.plan_version_id = x.plan_id || '';
  zonesText.value = (x.zones || []).join(', ');
}
async function init() {
  loadErr.value = '';
  if (can('plans.read')) try { plans.value = (await get('/platform/plans')).data.map((p) => ({ value: p.id, label: `${p.name} — ${fmt.xof(p.price_xof)} / ${fmt.pct(p.commission_pct)}` })); } catch {}
  if (id) try { fill((await get('/platform/partners/' + id)).data); } catch (e) { loadErr.value = e.message; }
}
const docsOf = (k) => (c.value?.documents || []).filter((d) => d.type === k);
function payload() { return { ...f, zones: zonesText.value.split(',').map((s) => s.trim()).filter(Boolean), version: c.value?.version }; }
async function save() {
  try {
    if (c.value) { fill((await run(() => put('/platform/partners/' + c.value.id, payload()), { success: 'Dossier enregistré.', reload: init })).data); }
    else { const r = await run(() => post('/platform/partners', payload()), { success: 'Brouillon créé. Ajoutez les pièces puis soumettez.' }); router.replace('/admin/partenaires/' + r.data.id + '/dossier'); }
  } catch {}
}
async function upload(type, ev) {
  const file = ev.target.files[0]; ev.target.value = '';
  if (!file) return;
  if (file.size > 10 * 1024 * 1024) return notify('Fichier trop volumineux (10 Mo maximum).', true);
  const fd = new FormData(); fd.append('type', type); fd.append('file', file);
  uploading.value = type;
  try { await post('/platform/partners/' + c.value.id + '/documents', fd); notify('Pièce ajoutée.'); fill((await get('/platform/partners/' + c.value.id)).data); }
  catch (e) { notify(e.fields?.file?.[0] || e.message, true); } finally { uploading.value = ''; }
}
async function removeDoc(d) {
  if (!confirm('Retirer « ' + d.name + ' » ?')) return;
  try { await del('/platform/partners/' + c.value.id + '/documents/' + d.id); notify('Pièce retirée.'); fill((await get('/platform/partners/' + c.value.id)).data); } catch (e) { notify(e.message, true); }
}
async function submit() {
  try { fill((await sRun(() => post('/platform/partners/' + c.value.id + '/submit'), { success: 'Dossier soumis pour examen.' })).data); } catch {}
}
onMounted(init);
</script>
