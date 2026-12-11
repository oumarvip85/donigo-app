<template>
  <div class="head-row">
    <p class="muted small" style="margin:0">Un modèle ne peut être activé que si son canal est configuré et vérifié. Canaux : {{ (d?.channels || []).map(c => c.label + (c.ready ? ' ✓' : ' (BLOQUÉ)')).join(' · ') }}</p>
    <div class="page-actions"><Btn v-if="can('templates.update')" kind="p" @click="edit(null)">Nouveau modèle</Btn></div>
  </div>
  <div v-if="error" class="card empty" role="alert"><p>{{ error }}</p><Btn kind="o" @click="load">Réessayer</Btn></div>
  <div v-else class="split" style="grid-template-columns:minmax(260px,1fr) minmax(0,2fr)">
    <section class="card stack">
      <div v-if="!d" class="skel" style="height:200px"></div>
      <div v-else-if="!d.data.length" class="empty small">Aucun modèle.</div>
      <button v-for="t in d?.data || []" :key="t.id" type="button" :class="['pick', { sel: form?.id === t.id }]" @click="edit(t)">
        <div class="row between"><strong>{{ t.name }}</strong><Badge :s="t.active ? 'active' : 'disabled'" /></div>
        <div class="small muted">{{ CH[t.channel] }} · {{ t.locale }} · {{ d.triggers[t.trigger] }}</div>
      </button>
    </section>
    <section v-if="form" class="card stack">
      <div class="grid g2">
        <Field v-model="form.name" label="Nom" required :error="errors.name" :disabled="!can('templates.update')" />
        <Field v-model="form.trigger" label="Déclencheur" :options="Object.entries(d.triggers).map(([value, label]) => ({ value, label }))" required :error="errors.trigger" />
        <Field v-model="form.channel" label="Canal" :options="d.channels.map(c => ({ value: c.value, label: c.label + (c.ready ? '' : ' (non configuré)') }))" required />
        <Field v-model="form.locale" label="Langue" :options="[{ value: 'fr-CI', label: 'Français (Côte d’Ivoire)' }]" required />
      </div>
      <Field v-if="form.channel === 'email'" v-model="form.subject" label="Sujet" :error="errors.subject" />
      <Field v-model="form.body" label="Texte" type="textarea" :rows="6" required :error="errors.body" :help="form.channel === 'sms' ? form.body.length + ' / 480 caractères' : ''" />
      <div class="row" style="align-items:end"><Field v-model="variable" label="Insérer une variable" :options="Object.entries(d.variables).map(([value, label]) => ({ value, label: '{{' + value + '}} — ' + label }))" /><Btn kind="o" :disabled="!variable" @click="insert">Insérer</Btn></div>
      <div class="row">
        <Btn kind="o" :loading="pBusy" @click="previewIt">Aperçu</Btn>
        <template v-if="can('templates.update')">
          <Btn kind="p" :loading="busy" @click="save">Enregistrer</Btn>
          <Btn v-if="form.id" kind="o" :loading="busy" @click="toggle">{{ form.active ? 'Désactiver' : 'Activer' }}</Btn>
          <Btn v-if="form.id && form.channel === 'email'" kind="t" :loading="busy" @click="test">Envoyer un test (environnement de test)</Btn>
        </template>
      </div>
      <div v-if="preview" class="phone"><div class="small muted">Aperçu avec données d'exemple</div><strong v-if="preview.subject">{{ preview.subject }}</strong><p style="white-space:pre-wrap;margin:8px 0 0">{{ preview.body }}</p></div>
    </section>
    <section v-else class="card empty small">Sélectionnez un modèle ou créez-en un.</section>
  </div>
</template>

<script setup>
import { ref, onMounted } from 'vue';
import { get, post, put } from '../../admin/api.js';
import { can, notify, Btn, Badge, Field, useAction } from '../../admin/ui.js';

const CH = { in_app: 'In-app', email: 'E-mail', sms: 'SMS', push: 'Push' };
const d = ref(null), error = ref(''), form = ref(null), variable = ref(''), preview = ref(null);
const { busy, errors, run } = useAction();
const { busy: pBusy, run: pRun } = useAction();
async function load() { error.value = ''; try { d.value = await get('/tenant/templates'); } catch (e) { if (e.status !== 401) error.value = e.message; } }
function edit(t) { preview.value = null; form.value = t ? { ...t, subject: t.subject || '' } : { id: null, name: '', trigger: 'shipment.delivered', channel: 'in_app', locale: 'fr-CI', subject: '', body: '', active: false }; }
function insert() { form.value.body += '{{' + variable.value + '}}'; variable.value = ''; }
async function previewIt() { try { preview.value = (await pRun(() => post('/tenant/templates/preview', { subject: form.value.subject || null, body: form.value.body }))).data; } catch {} }
async function save() {
  const f = form.value, body = { name: f.name, channel: f.channel, locale: f.locale, trigger: f.trigger, subject: f.subject || null, body: f.body, version: f.version };
  try { const r = await run(() => (f.id ? put('/tenant/templates/' + f.id, body) : post('/tenant/templates', body)), { success: 'Modèle enregistré.', reload: load }); await load(); edit(d.value.data.find((x) => x.id === r.data.id)); } catch {}
}
async function toggle() { try { const r = await run(() => post('/tenant/templates/' + form.value.id + '/toggle')); form.value.active = r.data.active; notify(r.data.active ? 'Modèle activé.' : 'Modèle désactivé.'); load(); } catch {} }
async function test() { try { const r = await run(() => post('/tenant/templates/' + form.value.id + '/test')); notify('Test envoyé à ' + r.data.sent_to + '.'); } catch {} }
onMounted(load);
</script>
