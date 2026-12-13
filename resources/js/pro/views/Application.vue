<template>
  <div>
    <header class="topbar" style="position:static">
      <div class="brand" style="padding:0"><img class="brand-logo" src="/logo/donigo-horizontal-couleur.svg" :alt="session.brand" width="146" height="40" /></div>
      <div class="title"><h1>Ma candidature</h1></div>
      <Btn kind="o" sm :loading="leaving" @click="logout">Se déconnecter</Btn>
    </header>
    <main class="stack" style="max-width:860px;margin:0 auto;padding:24px 16px">
      <div v-if="loading" class="card"><div class="skel" style="height:120px"></div></div>
      <div v-else-if="error" class="card stack"><div class="alert alert-error">{{ error }}</div><Btn kind="o" @click="load">Réessayer</Btn></div>
      <template v-else-if="a">
        <section class="card stack" aria-labelledby="st">
          <div class="row between"><h2 id="st" style="font-size:18px">{{ a.trade_name }}</h2><Badge :s="a.status" /></div>
          <div v-if="a.status === 'draft'" class="alert alert-info">Complétez votre dossier puis soumettez-le pour examen.</div>
          <div v-else-if="a.status === 'needs_info'" class="alert alert-warn"><strong>Compléments demandés :</strong> {{ a.reason }}</div>
          <div v-else-if="a.status === 'pending'" class="alert alert-info">Dossier soumis le {{ fmt.date(a.submitted_at) }} : il est en cours d'examen. Vous recevrez la décision par e-mail. Aucune modification possible pendant l'examen.</div>
          <div v-else-if="a.status === 'rejected'" class="alert alert-error"><strong>Candidature refusée.</strong> {{ a.reason }}</div>
        </section>

        <section v-if="!a.applicant.email_verified" class="card stack" aria-labelledby="ve">
          <h2 id="ve" style="font-size:16px">1. Vérifier votre e-mail</h2>
          <p class="muted">Saisissez le code à 6 chiffres envoyé à {{ a.applicant.email }}.</p>
          <div class="row" style="gap:12px;align-items:flex-end;flex-wrap:wrap">
            <Field v-model="code" label="Code de vérification" inputmode="numeric" autocomplete="one-time-code" :error="vErrors.code" />
            <Btn kind="p" :loading="vBusy" @click="verify">Vérifier</Btn>
            <Btn kind="t" :loading="rBusy" @click="resend">Renvoyer le code</Btn>
          </div>
        </section>

        <form class="card stack" aria-labelledby="co" novalidate @submit.prevent="save">
          <h2 id="co" style="font-size:16px">Informations de l'entreprise</h2>
          <fieldset class="stack" :disabled="!editable" style="border:0;padding:0;margin:0">
            <div class="grid2">
              <Field v-model="f.trade_name" label="Nom commercial" required :error="errors.trade_name" />
              <Field v-model="f.legal_name" label="Raison sociale" required :error="errors.legal_name" />
              <Field v-model="f.registration_number" label="N° RCCM" :error="errors.registration_number" />
              <Field v-model="f.tax_id" label="N° compte contribuable" :error="errors.tax_id" />
              <Field v-model="f.city" label="Ville" required :error="errors.city" />
              <Field v-model="f.contact_phone" label="Téléphone" type="tel" required :error="errors.contact_phone" />
            </div>
            <Field v-model="zones" label="Zones desservies" help="Séparées par des virgules" :error="errors.zones" />
          </fieldset>
          <div v-if="editable" class="row"><Btn kind="o" type="submit" :loading="busy">Enregistrer</Btn></div>
        </form>

        <section class="card stack" aria-labelledby="dc">
          <h2 id="dc" style="font-size:16px">Pièces justificatives</h2>
          <p v-if="editable && !a.applicant.email_verified" class="muted small">Vérifiez votre e-mail pour déposer vos pièces.</p>
          <p class="muted small">PDF, JPG ou PNG. Fichiers conservés dans un espace privé, consultés uniquement pour l'examen.</p>
          <div v-for="(t, k) in a.document_types" :key="k" class="stack" style="gap:6px;border-top:1px solid var(--border);padding-top:10px">
            <div class="row between"><strong>{{ t.label }}<span v-if="t.required" style="color:var(--error)"> *</span></strong>
              <label v-if="editable && a.applicant.email_verified" class="btn btn-o sm" :aria-busy="upBusy === k">
                {{ upBusy === k ? 'Envoi…' : 'Ajouter' }}<input type="file" class="sr-only" accept=".pdf,.jpg,.jpeg,.png" :aria-label="'Ajouter : ' + t.label" :disabled="!!upBusy" @change="upload(k, $event)" />
              </label>
            </div>
            <div v-for="d in a.documents.filter(x => x.type === k)" :key="d.id" class="row small" style="gap:10px">
              <a :href="'/api/v1/partner-application/documents/' + d.id" target="_blank" rel="noopener">{{ d.name }}</a> <span class="muted">{{ fmt.size(d.size) }}</span>
              <Btn v-if="editable" kind="t" sm :label="'Retirer ' + d.name" @click="remove(d)">Retirer</Btn>
            </div>
            <div v-if="!a.documents.some(x => x.type === k)" class="muted small">Aucun fichier.</div>
          </div>
        </section>

        <section v-if="editable" class="card stack" aria-labelledby="sb">
          <h2 id="sb" style="font-size:16px">Soumettre pour examen</h2>
          <div v-if="a.missing.length" class="alert alert-warn">À compléter : {{ a.missing.join(', ') }}.</div>
          <div v-else-if="!a.applicant.email_verified" class="alert alert-warn">Vérifiez votre e-mail avant de soumettre.</div>
          <div class="row"><Btn kind="p" :disabled="a.missing.length > 0 || !a.applicant.email_verified" :loading="sBusy" @click="submit">Soumettre ma candidature</Btn></div>
        </section>
      </template>
    </main>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { get, post, put, del, api, fmt } from '../../admin/api.js';
import { session, Btn, Field, Badge, notify, useAction } from '../../admin/ui.js';

const router = useRouter();
const a = ref(null), loading = ref(true), error = ref(''), code = ref(''), zones = ref(''), upBusy = ref(''), leaving = ref(false);
const f = reactive({ trade_name: '', legal_name: '', registration_number: '', tax_id: '', city: '', contact_phone: '' });
const { busy, errors, run } = useAction();
const { busy: vBusy, errors: vErrors, run: vRun } = useAction();
const { busy: rBusy, run: rRun } = useAction();
const { busy: sBusy, run: sRun } = useAction();
const editable = computed(() => ['draft', 'needs_info'].includes(a.value?.status));

function fill(x) { a.value = x; for (const k in f) f[k] = x[k] || ''; zones.value = (x.zones || []).join(', '); }
function leave(e) {
  if (e.status === 401) { router.replace('/pro/connexion'); return true; }
  if (e.code === 'application_closed') { notify(e.message); router.replace('/pro/connexion'); return true; }
  return false;
}
async function load() {
  loading.value = true; error.value = '';
  try { fill((await get('/partner-application', { allow401: true })).data); } catch (e) { if (!leave(e)) error.value = e.message; } finally { loading.value = false; }
}
async function verify() { try { fill((await vRun(() => post('/partner-application/verify', { code: code.value }), { success: 'Adresse vérifiée.' })).data); } catch (e) { leave(e); } }
async function resend() { try { const r = await rRun(() => post('/partner-application/resend')); notify('Nouveau code envoyé à ' + r.code.destination + '.'); } catch (e) { leave(e); } }
async function save() {
  const body = { ...f, zones: zones.value.split(',').map((s) => s.trim()).filter(Boolean), version: a.value.version };
  try { fill((await run(() => put('/partner-application', body), { success: 'Dossier enregistré.', reload: load })).data); } catch (e) { leave(e); }
}
async function upload(type, ev) {
  const file = ev.target.files[0]; ev.target.value = '';
  if (!file) return;
  const fd = new FormData(); fd.append('type', type); fd.append('file', file);
  upBusy.value = type;
  try { fill((await post('/partner-application/documents', fd)).data); notify('Pièce ajoutée.'); } catch (e) { if (!leave(e)) notify(e.fields?.file?.[0] || e.message, true); } finally { upBusy.value = ''; }
}
async function remove(d) { try { fill((await del('/partner-application/documents/' + d.id)).data); notify('Pièce retirée.'); } catch (e) { if (!leave(e)) notify(e.message, true); } }
async function submit() { try { fill((await sRun(() => post('/partner-application/submit', { version: a.value.version }), { success: 'Candidature soumise.', reload: load })).data); } catch (e) { leave(e); } }
async function logout() { leaving.value = true; try { await api('POST', '/partner-application/logout', {}, { allow401: true }); } catch {} router.replace('/pro/connexion'); }
onMounted(load);
</script>
