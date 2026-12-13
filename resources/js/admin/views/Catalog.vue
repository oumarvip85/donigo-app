<template>
  <p class="muted" style="margin:0 0 12px">Réservé au super administrateur. Toute modification s'applique immédiatement dans les applications Expéditeur, Livreur et Entreprise.</p>
  <div v-if="error" class="alert alert-err">{{ error }} <Btn sm @click="load">Réessayer</Btn></div>

  <section class="card">
    <div class="head-row"><h2 style="margin:0">Types de véhicules</h2><div class="page-actions"><Btn kind="p" @click="editVeh()">Ajouter un véhicule</Btn></div></div>
    <DataTable :cols="vcols" :rows="data?.vehicles || []" :loading="loading" clickable empty-text="Aucun type de véhicule : ajoutez-en au moins un avec son image." @row="editVeh">
      <template #c-image_url="{ row }"><img v-if="row.image_url" :src="row.image_url" :alt="row.label" width="44" height="44" style="object-fit:contain;display:block" /><span v-else class="muted">—</span></template>
      <template #c-parcel_size="{ row }">{{ SIZES[row.parcel_size] }}</template>
      <template #c-shipper_visible="{ row }">{{ row.shipper_visible ? 'Oui' : 'Non (livreurs seulement)' }}</template>
      <template #c-active="{ row }"><Badge :s="row.active ? 'active' : 'disabled'" /></template>
    </DataTable>
  </section>

  <section class="card" style="margin-top:16px">
    <div class="head-row"><h2 style="margin:0">Prix minimum par distance</h2><div class="page-actions"><Btn kind="p" :disabled="!data?.vehicles?.length" @click="editRule()">Ajouter un prix minimum</Btn></div></div>
    <p class="small muted" style="margin:4px 0 10px">Distance du trajet arrondie au kilomètre (au moins 1 km). Le champ prix de l'expéditeur est prérempli avec ce minimum ; il peut l'augmenter. Sans règle pour un véhicule et une distance, seul le minimum général ({{ fmt.xof(data?.global_min_price_xof || 0) }}) s'applique.</p>
    <DataTable :cols="rcols" :rows="data?.rules || []" :loading="loading" clickable empty-text="Aucun prix minimum défini." @row="editRule">
      <template #c-range="{ row }">{{ row.to_km === null ? row.from_km + ' km et plus' : 'De ' + row.from_km + ' à ' + row.to_km + ' km' }}</template>
      <template #c-vehicles="{ row }">{{ row.vehicles.map((c) => label(c)).join(', ') }}</template>
    </DataTable>
  </section>

  <Modal v-if="v" :title="v.id ? 'Modifier ' + v.label : 'Nouveau type de véhicule'" wide @close="v = null">
    <div class="grid g3">
      <Field v-model="v.label" label="Nom affiché" required :error="errors.label" />
      <Field v-if="!v.id" v-model="v.code" label="Code" required :error="errors.code" help="Minuscules, ex. tricycle. Non modifiable ensuite." />
      <Field v-model="v.parcel_size" label="Taille de colis par défaut" :options="Object.entries(SIZES).map(([value, label]) => ({ value, label }))" required :error="errors.parcel_size" />
      <Field v-model="v.sort" label="Ordre d'affichage" type="number" min="0" :error="errors.sort" />
    </div>
    <div class="field"><label>Image du véhicule, orientée vers la gauche, fond transparent conseillé (PNG, JPG ou WebP, 64 à 2048 px, 2 Mo max.)<span v-if="!v.image_url"> *</span></label>
      <div class="row" style="gap:12px;align-items:center">
        <img v-if="preview || v.image_url" :src="preview || v.image_url" alt="" width="72" height="72" style="object-fit:contain;border:1px solid var(--border);border-radius:8px" />
        <input type="file" accept="image/png,image/jpeg,image/webp" @change="pick" />
      </div>
      <p v-if="errors.image" class="err">{{ [].concat(errors.image)[0] }}</p>
    </div>
    <div class="field"><label>Pièces exigées pour approuver un livreur avec ce véhicule</label>
      <Chips v-model="v.required_docs" multi label="Pièces exigées" :options="Object.entries(data.doc_types).map(([value, label]) => ({ value, label }))" />
      <p v-if="errors.required_docs" class="err">{{ [].concat(errors.required_docs)[0] }}</p>
    </div>
    <Switch v-model="v.shipper_visible" label="Proposé aux expéditeurs (sinon uniquement pour l'inscription des livreurs)" />
    <Switch v-model="v.active" label="Actif (visible dans les applications)" />
    <template #foot>
      <Btn v-if="v.id" kind="r" style="margin-right:auto" @click="delVeh = v">Supprimer</Btn>
      <Btn kind="o" @click="v = null">Annuler</Btn><Btn kind="p" :loading="busy" @click="saveVeh">Enregistrer</Btn>
    </template>
  </Modal>

  <Modal v-if="r" :title="r.id ? 'Modifier le prix minimum' : 'Nouveau prix minimum'" @close="r = null">
    <div class="grid g3">
      <Field v-model="r.from_km" label="De (km)" type="number" min="1" required :error="errors.from_km" />
      <Field v-model="r.to_km" label="À (km)" type="number" min="1" :error="errors.to_km" help="Vide = et plus" />
      <Field v-model="r.price_xof" label="Prix minimum (F CFA)" type="number" min="100" step="100" required :error="errors.price_xof" />
    </div>
    <div style="display:flex;flex-direction:column;gap:6px;margin-top:8px"><strong style="font-size:13.5px">Types de véhicules concernés *</strong>
      <div class="grid g3">
        <label v-for="x in data.vehicles" :key="x.code" class="row" style="gap:8px;cursor:pointer">
          <input v-model="r.vehicles" type="checkbox" :value="x.code" />
          <img v-if="x.image_url" :src="x.image_url" alt="" width="28" height="28" style="object-fit:contain" />{{ x.label }}<span v-if="!x.active" class="muted small">(inactif)</span>
        </label>
      </div>
      <p v-if="errors.vehicles" class="small" style="color:var(--error);margin:0">{{ [].concat(errors.vehicles)[0] }}</p>
    </div>
    <template #foot>
      <Btn v-if="r.id" kind="r" style="margin-right:auto" @click="delRule = r">Supprimer</Btn>
      <Btn kind="o" @click="r = null">Annuler</Btn><Btn kind="p" :loading="busy" @click="saveRule">Enregistrer</Btn>
    </template>
  </Modal>

  <Confirm v-if="delVeh" :title="'Supprimer ' + delVeh.label + ' ?'" confirm-label="Supprimer" :busy="busy" @close="delVeh = null" @confirm="removeVeh">
    <p>{{ delVeh.couriers ? delVeh.couriers + ' livreur(s) utilisent ce véhicule : il sera désactivé (retiré des applications) et non effacé.' : 'Le véhicule disparaît des applications. S\'il a déjà servi, il est seulement désactivé.' }}</p>
  </Confirm>
  <Confirm v-if="delRule" title="Supprimer ce prix minimum ?" confirm-label="Supprimer" :busy="busy" @close="delRule = null" @confirm="removeRule">
    <p>Les nouvelles demandes concernées n'auront plus ce minimum.</p>
  </Confirm>
</template>

<script setup>
import { ref, onMounted } from 'vue';
import { get, post, put, del, fmt } from '../api.js';
import { Btn, Badge, Field, Switch, Chips, Modal, Confirm, DataTable, useLoad, useAction } from '../ui.js';
import { loadVehicles } from '../vehicles.js';

const SIZES = { small: 'Petit colis', medium: 'Moyen colis', large: 'Grand colis' };
const { data, loading, error, load } = useLoad(async () => (await get('/platform/catalog')).data);
const vcols = [{ key: 'image_url', label: 'Image' }, { key: 'label', label: 'Nom' }, { key: 'code', label: 'Code' }, { key: 'parcel_size', label: 'Colis par défaut' },
  { key: 'shipper_visible', label: 'Expéditeurs' }, { key: 'couriers', label: 'Livreurs', right: true }, { key: 'active', label: 'État' }];
const rcols = [{ key: 'range', label: 'Distance' }, { key: 'price_xof', label: 'Prix minimum', right: true, fmt: fmt.xof }, { key: 'vehicles', label: 'Véhicules' }];
const v = ref(null), r = ref(null), delVeh = ref(null), delRule = ref(null), file = ref(null), preview = ref('');
const { busy, errors, run } = useAction();
const label = (c) => data.value?.vehicles.find((x) => x.code === c)?.label || c;
const refresh = () => { load(); loadVehicles(true).catch(() => {}); };

function editVeh(x) {
  errors.value = {}; file.value = null; preview.value = '';
  v.value = x ? { ...x, required_docs: [...x.required_docs] } : { code: '', label: '', parcel_size: 'small', required_docs: ['identity', 'selfie'], shipper_visible: true, active: true, sort: ((data.value?.vehicles.length || 0) + 1) * 10 };
}
function pick(e) { file.value = e.target.files[0] || null; preview.value = file.value ? URL.createObjectURL(file.value) : ''; }
async function saveVeh() {
  const fd = new FormData();
  if (!v.value.id) fd.append('code', v.value.code || '');
  fd.append('label', v.value.label || ''); fd.append('parcel_size', v.value.parcel_size); fd.append('sort', v.value.sort ?? 0);
  v.value.required_docs.forEach((d) => fd.append('required_docs[]', d));
  fd.append('shipper_visible', v.value.shipper_visible ? '1' : '0'); fd.append('active', v.value.active ? '1' : '0');
  if (file.value) fd.append('image', file.value);
  try { await run(() => post('/platform/catalog/vehicles' + (v.value.id ? '/' + v.value.id : ''), fd), { success: 'Véhicule enregistré.' }); v.value = null; refresh(); } catch {}
}
async function removeVeh() {
  try { const res = await run(() => del('/platform/catalog/vehicles/' + delVeh.value.id), { success: 'Véhicule retiré des applications.' }); if (res?.data?.result) { delVeh.value = null; v.value = null; refresh(); } } catch {}
}
function editRule(x) { errors.value = {}; r.value = x ? { ...x, vehicles: [...x.vehicles] } : { from_km: null, to_km: null, price_xof: null, vehicles: (data.value?.vehicles || []).filter((y) => y.active).map((y) => y.code) }; }
async function saveRule() {
  const body = { from_km: r.value.from_km === '' ? null : r.value.from_km, to_km: r.value.to_km === '' || r.value.to_km === undefined ? null : r.value.to_km, price_xof: r.value.price_xof, vehicles: r.value.vehicles };
  try { await run(() => (r.value.id ? put('/platform/catalog/min-prices/' + r.value.id, body) : post('/platform/catalog/min-prices', body)), { success: 'Prix minimum enregistré.' }); r.value = null; refresh(); } catch {}
}
async function removeRule() {
  try { await run(() => del('/platform/catalog/min-prices/' + delRule.value.id), { success: 'Prix minimum supprimé.' }); delRule.value = null; r.value = null; refresh(); } catch {}
}
onMounted(load);
</script>
