<template>
  <div class="head-row">
    <p class="muted small" style="margin:0">Une zone correspond à une commune desservie ; le polygone (facultatif) affine la couverture quand l'adresse est géolocalisée. Tarif choisi selon la zone de collecte.</p>
    <div class="page-actions"><Btn v-if="can('pricing.update')" kind="p" @click="edit(null)">Ajouter une zone</Btn></div>
  </div>
  <div class="filters card">
    <Field v-model="city" label="Ville" :options="(d?.cities || []).map(c => ({ value: c, label: c }))" placeholder="Toutes" />
    <Field v-model="service" label="Service" :options="(d?.levels || []).map(l => ({ value: l.id, label: l.name }))" placeholder="Tous" />
  </div>
  <div v-if="error" class="card empty" role="alert"><p>{{ error }}</p><Btn kind="o" @click="load">Réessayer</Btn></div>
  <div v-else class="split" style="grid-template-columns:minmax(280px,1fr) minmax(0,2fr)">
    <section class="card"><h2>Couverture</h2>
      <svg viewBox="0 0 300 300" role="img" aria-label="Polygones des zones" style="background:#EEF0F5;border-radius:10px;width:100%">
        <polygon v-for="z in polys" :key="z.id" :points="z.pts" :fill="z.active ? '#D10AA4' : '#8A8F9C'" fill-opacity=".25" :stroke="z.active ? '#D10AA4' : '#8A8F9C'" stroke-width="2"><title>{{ z.name }}</title></polygon>
        <text v-if="!polys.length" x="150" y="150" text-anchor="middle" font-size="12" fill="#626777">Aucun polygone défini</text>
      </svg>
      <p class="legend" style="margin-top:8px"><span><i style="background:#D10AA4"></i>Zone active</span><span><i style="background:#8A8F9C"></i>Zone désactivée</span></p>
      <p class="small muted">Plan sans fond de carte (fournisseur cartographique BLOQUÉ).</p>
    </section>
    <section class="card">
      <DataTable :cols="cols" :rows="d?.data || []" :loading="!d" empty-text="Aucune zone. Ajoutez votre première commune desservie.">
        <template #c-name="{ row }"><strong>{{ row.name }}</strong><div class="small muted">{{ row.city }} · {{ row.commune }}{{ row.polygon ? ' · polygone' : '' }}</div></template>
        <template #c-tariffs="{ row }">
          <div v-for="t in row.tariffs" :key="t.service" class="small row between" style="gap:6px">
            <span>{{ t.service_name }} : {{ t.base_xof === null ? 'non tarifé' : fmt.xof(t.base_xof) + ' + ' + fmt.xof(t.per_km_xof) + '/km (v' + t.version + ')' }}<span v-if="t.next_effective_at" class="muted"> · nouvelle version le {{ fmt.dt(t.next_effective_at) }}</span></span>
            <Btn kind="t" sm :to="'/pro/zones/tarifs?area=' + row.id + '&service=' + t.service">{{ can('pricing.update') ? 'Modifier les tarifs' : 'Voir' }}</Btn>
          </div>
          <span v-if="!row.tariffs.length" class="small muted">Aucun service créé.</span>
        </template>
        <template #c-active="{ row }"><Switch :model-value="row.active" :label="row.active ? 'Couverte' : 'Non couverte'" :disabled="!can('pricing.update')" @update:model-value="(v) => (tog = { row, v })" /></template>
        <template #c-actions="{ row }"><Btn v-if="can('pricing.update')" kind="o" sm @click="edit(row)">Modifier</Btn></template>
      </DataTable>
    </section>
  </div>
  <Modal v-if="form" wide :title="form.id ? 'Modifier la zone' : 'Ajouter une zone'" @close="form = null">
    <div class="grid g3"><Field v-model="form.name" label="Nom" required :error="errors.name" /><Field v-model="form.city" label="Ville" required :error="errors.city" /><Field v-model="form.commune" label="Commune" required :error="errors.commune" /></div>
    <div class="grid g2">
      <Field v-model="form.poly" label="Polygone (facultatif) : un sommet « latitude, longitude » par ligne" type="textarea" :rows="8" placeholder="5.3600, -3.9900" :error="polyErr || errors.polygon" />
      <svg viewBox="0 0 200 200" role="img" aria-label="Aperçu du polygone" style="background:#EEF0F5;border-radius:10px;width:100%;max-width:260px">
        <polygon v-if="preview" :points="preview" fill="#D10AA4" fill-opacity=".25" stroke="#D10AA4" stroke-width="2" />
        <text v-else x="100" y="100" text-anchor="middle" font-size="11" fill="#626777">Aperçu (3 sommets min.)</text>
      </svg>
    </div>
    <template #foot><Btn kind="o" @click="form = null">Annuler</Btn><Btn kind="p" :loading="busy" :disabled="!!polyErr" @click="save">Enregistrer</Btn></template>
  </Modal>
  <Confirm v-if="tog" :title="tog.v ? 'Activer la couverture' : 'Désactiver la couverture'" :danger="!tog.v" :busy="busy" @close="tog = null" @confirm="toggle">
    <p>{{ tog.row.name }} : {{ tog.v ? 'les nouveaux devis redeviennent possibles.' : 'aucun nouveau devis ne sera proposé ; les envois confirmés ne sont pas modifiés.' }}</p>
  </Confirm>
</template>

<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { get, post, put, fmt, qs } from '../../admin/api.js';
import { can, Btn, Field, Switch, Modal, Confirm, DataTable, useAction } from '../../admin/ui.js';

const d = ref(null), error = ref(''), city = ref(''), service = ref(''), form = ref(null), tog = ref(null);
const { busy, errors, run } = useAction();
async function load() { error.value = ''; try { d.value = await get('/tenant/areas' + qs({ city: city.value, service: service.value })); } catch (e) { if (e.status !== 401) error.value = e.message; } }
watch([city, service], load);
const cols = [{ key: 'name', label: 'Ville / commune' }, { key: 'tariffs', label: 'Tarifs en vigueur' }, { key: 'active', label: 'Couverture' }, { key: 'actions', label: '' }];
function project(list, size, pad) {
  const all = list.flat(); if (!all.length) return () => '';
  const la = all.map((p) => p[0]), ln = all.map((p) => p[1]);
  const a0 = Math.min(...la), a1 = Math.max(...la), n0 = Math.min(...ln), n1 = Math.max(...ln), sp = Math.max(a1 - a0, n1 - n0) || 1;
  return (poly) => poly.map((p) => (pad + ((p[1] - n0) / sp) * (size - 2 * pad)).toFixed(1) + ',' + (size - pad - ((p[0] - a0) / sp) * (size - 2 * pad)).toFixed(1)).join(' ');
}
const polys = computed(() => { const zs = (d.value?.data || []).filter((z) => z.polygon); const pr = project(zs.map((z) => z.polygon), 300, 15); return zs.map((z) => ({ ...z, pts: pr(z.polygon) })); });
const parsed = computed(() => {
  const txt = (form.value?.poly || '').trim(); if (!txt) return { pts: null };
  const pts = txt.split(/\n+/).map((l) => l.split(/[,;\s]+/).filter(Boolean).map(Number));
  if (pts.some((p) => p.length !== 2 || p.some((x) => Number.isNaN(x)) || Math.abs(p[0]) > 90 || Math.abs(p[1]) > 180)) return { err: 'Chaque ligne doit contenir « latitude, longitude » valides.' };
  if (pts.length < 3) return { err: 'Au moins 3 sommets.' };
  return { pts };
});
const polyErr = computed(() => parsed.value.err || '');
const preview = computed(() => (parsed.value.pts ? project([parsed.value.pts], 200, 12)(parsed.value.pts) : ''));
function edit(z) { form.value = z ? { id: z.id, version: z.version, name: z.name, city: z.city, commune: z.commune, poly: (z.polygon || []).map((p) => p.join(', ')).join('\n') } : { id: null, name: '', city: 'Abidjan', commune: '', poly: '' }; }
async function save() {
  const f = form.value, body = { name: f.name, city: f.city, commune: f.commune, polygon: parsed.value.pts, version: f.version };
  try { await run(() => (f.id ? put('/tenant/areas/' + f.id, body) : post('/tenant/areas', body)), { success: 'Zone enregistrée.', reload: load }); form.value = null; load(); } catch {}
}
async function toggle() { try { await run(() => post('/tenant/areas/' + tog.value.row.id + '/coverage', { active: tog.value.v, confirm: true }), { success: 'Couverture mise à jour.' }); tog.value = null; load(); } catch { tog.value = null; } }
onMounted(load);
</script>
