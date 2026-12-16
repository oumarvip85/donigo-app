<template>
  <div class="page-head"><div><h1>Applications</h1><p class="muted" style="margin:4px 0 0">Fonctions activées dans les applications mobiles. Une fonction désactivée disparaît des applications (au plus tard 5 minutes après) et elle est refusée par le serveur, y compris pour les anciennes versions.</p></div>
    <Btn kind="o" sm @click="load">Actualiser</Btn></div>
  <p v-if="error" class="alert error">{{ error }} <Btn kind="t" sm @click="load">Réessayer</Btn></p>
  <div v-else-if="!d" class="card muted">Chargement…</div>
  <template v-else>
    <Tabs v-model="tab" label="Applications" :tabs="Object.entries(d.apps).map(([value, label]) => ({ value, label }))" />
    <section class="card stack" style="margin-top:12px" :aria-label="d.apps[tab]">
      <div class="row between"><h2 style="margin:0;font-size:17px">{{ d.apps[tab] }}</h2><span class="small muted">Version {{ d.version }}<template v-if="changed.length"> · {{ changed.length }} modification(s) non enregistrée(s)</template></span></div>
      <fieldset :disabled="!can('settings.update')" class="stack" style="border:0;padding:0;margin:0;min-width:0;gap:14px">
        <div v-for="f in list" :key="f.key" class="stack" style="gap:2px">
          <Switch v-model="v[f.key]" :label="f.label" />
          <span class="small muted" style="margin-left:52px">{{ f.help }}<template v-if="f.apps.length > 1"> Concerne aussi : {{ f.apps.filter((a) => a !== tab).map((a) => d.apps[a]).join(', ') }}.</template></span>
        </div>
      </fieldset>
      <div v-if="can('settings.update')" class="row" style="gap:8px">
        <Btn kind="p" :disabled="!changed.length" @click="confirmSave = true">Enregistrer…</Btn>
        <Btn kind="o" :disabled="!changed.length" @click="reset">Annuler les modifications</Btn>
      </div>
    </section>
  </template>

  <Confirm v-if="confirmSave" title="Modifier les applications" :danger="false" confirm-label="Confirmer et enregistrer" :busy="busy" @close="confirmSave = false" @confirm="save">
    <p>Ces changements s’appliquent à tous les utilisateurs des applications. Les demandes et courses déjà en cours continuent normalement. Le changement est journalisé.</p>
    <ul class="small"><li v-for="f in changed" :key="f.key">{{ f.label }} ({{ d.apps[f.apps[0]] }}) : <strong>{{ v[f.key] ? 'activée' : 'désactivée' }}</strong></li></ul>
  </Confirm>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { get, put } from '../api.js';
import { can, Btn, Switch, Tabs, Confirm, useAction } from '../ui.js';

const d = ref(null), error = ref(''), v = reactive({}), tab = ref('expediteur'), confirmSave = ref(false);
const { busy, run } = useAction();
// une fonction partagée apparaît dans l'onglet de chaque application concernée
const list = computed(() => (d.value?.features || []).filter((f) => f.apps.includes(tab.value)));
const changed = computed(() => (d.value?.features || []).filter((f) => v[f.key] !== f.enabled));
function reset() { (d.value?.features || []).forEach((f) => (v[f.key] = f.enabled)); }
async function load() {
  error.value = '';
  try { d.value = (await get('/platform/apps-config')).data; reset(); } catch (e) { error.value = e.message; }
}
async function save() {
  const features = Object.fromEntries(d.value.features.map((f) => [f.key, !!v[f.key]]));
  try { await run(() => put('/platform/settings/apps', { features, version: d.value.version, confirm_sensitive: true }), { success: 'Applications mises à jour.', reload: load }); await load(); } catch {} finally { confirmSave.value = false; }
}
onMounted(load);
</script>
