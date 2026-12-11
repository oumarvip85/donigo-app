<template>
  <div class="head-row">
    <p class="muted small" style="margin:0">Un service désactivé disparaît des nouvelles réservations ; les envois existants sont inchangés.</p>
    <div class="page-actions"><Btn v-if="can('pricing.update') && missing.length" kind="p" @click="edit(null)">Ajouter un service</Btn></div>
  </div>
  <div v-if="error" class="card empty" role="alert"><p>{{ error }}</p><Btn kind="o" @click="load">Réessayer</Btn></div>
  <div v-else-if="!d" class="skel" style="height:200px"></div>
  <div v-else-if="!d.data.length" class="card empty"><p>Aucun niveau de service. Créez Planifiée, Standard ou Express.</p></div>
  <div v-else class="grid g3">
    <section v-for="s in d.data" :key="s.id" class="card stack">
      <div class="row between"><span class="svc-icon" aria-hidden="true"><Icon :n="ICON[s.code]" /></span><Badge :s="s.active ? 'active' : 'disabled'" /></div>
      <h2 style="margin:0">{{ s.name }}</h2>
      <dl class="dl" style="grid-template-columns:130px 1fr">
        <dt>Délai</dt><dd>{{ delay(s.delay_minutes) }}</dd><dt>Plage horaire</dt><dd>{{ s.window_start ? s.window_start + ' – ' + s.window_end : 'Non restreinte' }}</dd>
        <dt>Zones</dt><dd>{{ s.all_areas ? 'Toutes les zones' : d.areas.filter(a => s.areas.includes(a.id)).map(a => a.name).join(', ') }}</dd>
        <dt>Poids max.</dt><dd>{{ s.max_weight_g ? (s.max_weight_g / 1000).toLocaleString('fr-FR') + ' kg' : '—' }}</dd><dt>Capacité / jour</dt><dd>{{ s.daily_capacity ?? 'Non limitée' }}</dd>
        <dt>Prix de référence</dt><dd>{{ s.reference_price_xof === null ? 'Non tarifé' : 'à partir de ' + fmt.xof(s.reference_price_xof) }}</dd>
      </dl>
      <div v-if="can('pricing.update')" class="row between"><Btn kind="o" sm @click="edit(s)">Modifier</Btn><Switch :model-value="s.active" :label="s.active ? 'Actif' : 'Inactif'" @update:model-value="(v) => (tog = { s, v })" /></div>
    </section>
  </div>
  <Modal v-if="form" :title="form.id ? 'Modifier ' + form.name : 'Ajouter un service'" @close="form = null">
    <Field v-if="!form.id" v-model="form.code" label="Type" :options="missing" required :error="errors.code" />
    <Field v-model="form.name" label="Nom affiché" required :error="errors.name" />
    <Field v-model="form.delay_minutes" label="Délai cible (minutes)" type="number" min="5" required :error="errors.delay_minutes" />
    <div class="grid g2"><Field v-model="form.window_start" label="Début de plage" type="time" :error="errors.window_start" /><Field v-model="form.window_end" label="Fin de plage" type="time" :error="errors.window_end" /></div>
    <div class="grid g2"><Field v-model="form.max_weight_g" label="Poids max. (g)" type="number" min="1" /><Field v-model="form.daily_capacity" label="Capacité journalière" type="number" min="1" /></div>
    <fieldset class="stack" style="border:0;padding:0"><legend class="small" style="font-weight:600">Zones (aucune cochée = toutes)</legend>
      <label v-for="a in d.areas" :key="a.id" class="row" style="gap:8px"><input v-model="form.areas" type="checkbox" :value="a.id" /> {{ a.name }}</label></fieldset>
    <template #foot><Btn kind="o" @click="form = null">Annuler</Btn><Btn kind="p" :loading="busy" @click="save">Enregistrer</Btn></template>
  </Modal>
  <Confirm v-if="tog" :title="(tog.v ? 'Activer ' : 'Désactiver ') + tog.s.name" :danger="!tog.v" :busy="busy" @close="tog = null" @confirm="toggle">
    <p>{{ tog.v ? 'Le service redevient réservable.' : 'Le service ne sera plus proposé aux nouvelles réservations. Les envois existants ne changent pas.' }}</p>
  </Confirm>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { get, post, put, fmt } from '../../admin/api.js';
import { can, Btn, Badge, Field, Switch, Icon, Modal, Confirm, useAction } from '../../admin/ui.js';

const ICON = { planned: 'refresh', standard: 'box', express: 'alert' };
const CODES = { planned: 'Planifiée', standard: 'Standard', express: 'Express' };
const d = ref(null), error = ref(''), form = ref(null), tog = ref(null);
const { busy, errors, run } = useAction();
async function load() { error.value = ''; try { d.value = await get('/tenant/services'); } catch (e) { if (e.status !== 401) error.value = e.message; } }
const missing = computed(() => Object.entries(CODES).filter(([k]) => !(d.value?.data || []).some((s) => s.code === k)).map(([value, label]) => ({ value, label })));
const delay = (m) => (m < 60 ? m + ' min' : m < 1440 ? Math.round(m / 6) / 10 + ' h' : Math.round(m / 144) / 10 + ' j');
function edit(s) {
  form.value = s ? { id: s.id, version: s.version, name: s.name, delay_minutes: s.delay_minutes, window_start: s.window_start?.slice(0, 5) || '', window_end: s.window_end?.slice(0, 5) || '', max_weight_g: s.max_weight_g, daily_capacity: s.daily_capacity, areas: [...s.areas] }
    : { id: null, code: missing.value[0]?.value, name: missing.value[0]?.label, delay_minutes: 120, window_start: '', window_end: '', max_weight_g: null, daily_capacity: null, areas: [] };
}
async function save() {
  const f = form.value, body = { ...f, window_start: f.window_start || null, window_end: f.window_end || null };
  try { await run(() => (f.id ? put('/tenant/services/' + f.id, body) : post('/tenant/services', body)), { success: 'Service enregistré.', reload: load }); form.value = null; load(); } catch {}
}
async function toggle() { try { await run(() => post('/tenant/services/' + tog.value.s.id + '/toggle', { active: tog.value.v, confirm: true }), { success: 'Service mis à jour.' }); } catch {} tog.value = null; load(); }
onMounted(load);
</script>
