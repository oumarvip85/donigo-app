<template>
  <div class="split">
    <section class="card stack">
      <div class="row between"><h2 style="margin:0">Historique</h2><Btn v-if="can('broadcasts.send')" kind="p" @click="edit()">Nouveau message</Btn></div>
      <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" clickable empty-text="Aucune diffusion." @retry="load" @row="edit">
        <template #c-audiences="{ row }">{{ row.audiences.map((a) => res.audiences[a]).join(', ') }}{{ row.zone ? ' · ' + row.zone : '' }}</template>
        <template #c-channel="{ row }">{{ res.channels[row.channel]?.label }}</template>
        <template #c-count="{ row }">{{ row.status === 'sent' ? fmt.int(row.sent_count) + ' envoyés' : fmt.int(row.estimated_count) + ' estimés' }}</template>
        <template #c-status="{ row }"><Badge :s="row.status" /></template>
      </DataTable>
      <Pager :meta="res?.meta" @page="go" />
    </section>
    <section v-if="f" class="card stack">
      <h2>{{ f.id ? (f.status === 'draft' ? 'Modifier le brouillon' : 'Diffusion') : 'Nouveau message' }}</h2>
      <fieldset :disabled="ro" class="stack" style="border:0;padding:0;margin:0">
        <Field v-model="f.title" label="Titre" required :error="errors.title" help="80 caractères maximum." />
        <Field v-model="f.body" label="Message" type="textarea" required :error="errors.body" :help="(f.body?.length || 0) + ' / 1000'" />
        <div class="field"><span style="font-weight:600">Audience</span><Chips v-model="f.audiences" multi label="Audience" :options="Object.entries(res.audiences).map(([v, l]) => ({ value: v, label: l }))" /><div v-if="errors.audiences" class="err">{{ errors.audiences[0] }}</div></div>
        <Field v-model="f.zone" label="Zone (facultatif)" help="Ville ou zone ; s'applique aux livreurs et partenaires." />
        <Field v-model="f.channel" label="Canal" required :options="Object.entries(res.channels).map(([v, c]) => ({ value: v, label: c.label + (c.available ? '' : ' — non configuré') }))" :error="errors.channel" />
      </fieldset>
      <div class="alert alert-info">Destinataires estimés : <strong>{{ est === null ? '…' : fmt.int(est) }}</strong></div>
      <div v-if="f.channel && !res.channels[f.channel]?.available" class="alert alert-warn">Canal non configuré : enregistrement en brouillon possible, envoi bloqué.</div>
      <template v-if="!ro">
        <div class="row"><Btn kind="o" :loading="busy" @click="saveDraft">Enregistrer le brouillon</Btn><Btn kind="t" @click="f = null">Fermer</Btn></div>
        <template v-if="f.id">
          <Field v-model="at" label="Programmer (facultatif, heure GMT)" type="datetime-local" />
          <Btn kind="p" :disabled="!est || !res.channels[f.channel]?.available" @click="ask = true">{{ at ? 'Programmer' : 'Envoyer maintenant' }}</Btn>
        </template>
      </template>
      <template v-else>
        <dl class="dl"><dt>État</dt><dd><Badge :s="f.status" /></dd><dt>Programmée</dt><dd>{{ fmt.dt(f.scheduled_at) }}</dd><dt>Envoyée</dt><dd>{{ fmt.dt(f.sent_at) }} {{ f.sent_count ? '(' + f.sent_count + ')' : '' }}</dd></dl>
        <Btn v-if="f.status === 'scheduled' && can('broadcasts.send')" kind="r" :loading="busy" @click="cancel">Annuler l'envoi programmé</Btn>
      </template>
    </section>
    <section v-else class="card empty"><p>Sélectionnez une diffusion ou créez un nouveau message.</p></section>
    <Confirm v-if="ask" title="Confirmer l'envoi" :danger="false" confirm-label="Confirmer" :busy="busy" @close="ask = false" @confirm="send">
      <p>« {{ f.title }} » sera envoyé à <strong>{{ fmt.int(est) }}</strong> destinataire(s) {{ at ? 'le ' + at.replace('T', ' à ') + ' GMT' : 'immédiatement' }}.</p>
    </Confirm>
  </div>
</template>

<script setup>
import { ref, computed, watch } from 'vue';
import { post, put, fmt } from '../api.js';
import { can, Btn, Badge, Field, Chips, Confirm, DataTable, Pager, useList, useAction } from '../ui.js';

const { res, loading, error, load, go } = useList('/platform/broadcasts', {});
const cols = [{ key: 'title', label: 'Titre' }, { key: 'audiences', label: 'Audience' }, { key: 'channel', label: 'Canal' }, { key: 'count', label: 'Destinataires', right: true }, { key: 'status', label: 'État' }, { key: 'created_at', label: 'Créée le', fmt: fmt.dt }];
const f = ref(null), est = ref(null), at = ref(''), ask = ref(false);
const ro = computed(() => f.value?.id && f.value.status !== 'draft');
const { busy, errors, run } = useAction();
function edit(row) { at.value = ''; f.value = row ? { ...row, audiences: [...row.audiences], zone: row.zone || '' } : { title: '', body: '', audiences: [], zone: '', channel: 'in_app' }; }
let t;
watch(() => f.value && [f.value.audiences.join(), f.value.zone], () => {
  clearTimeout(t); est.value = null;
  if (!f.value?.audiences.length) { est.value = 0; return; }
  t = setTimeout(async () => { try { est.value = (await post('/platform/broadcasts/estimate', { audiences: f.value.audiences, zone: f.value.zone || null })).estimated_count; } catch { est.value = null; } }, 300);
});
const body = () => ({ title: f.value.title, body: f.value.body, audiences: f.value.audiences, zone: f.value.zone || null, channel: f.value.channel });
async function saveDraft() {
  try { const r = await run(() => (f.value.id ? put('/platform/broadcasts/' + f.value.id, body()) : post('/platform/broadcasts', body())), { success: 'Brouillon enregistré.' }); f.value = { ...r.data, zone: r.data.zone || '' }; load(); } catch {}
}
async function send() {
  try {
    const r = await run(() => post('/platform/broadcasts/' + f.value.id + '/send', { confirm_count: est.value, scheduled_at: at.value ? at.value + ':00Z' : null }), { success: at.value ? 'Diffusion programmée.' : "Diffusion lancée : envoi par le planificateur dans la minute." });
    f.value = r.data; load();
  } catch {} finally { ask.value = false; }
}
async function cancel() { try { f.value = (await run(() => post('/platform/broadcasts/' + f.value.id + '/cancel'), { success: 'Envoi annulé.' })).data; load(); } catch {} }
</script>
