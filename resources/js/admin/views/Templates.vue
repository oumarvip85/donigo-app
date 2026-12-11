<template>
  <div class="head-row">
    <p class="muted" style="margin:0">Tailles de colis proposées aux expéditeurs. Le supplément s'ajoute au tarif du partenaire ; chaque modification crée une nouvelle version.</p>
    <div class="page-actions"><Btn v-if="can('templates.update')" kind="p" @click="edit()">Nouveau gabarit</Btn></div>
  </div>
  <section class="card">
    <DataTable :cols="cols" :rows="data || []" :loading="loading" :error="error" clickable empty-text="Aucun gabarit. Créez les tailles proposées (enveloppe, petit, moyen, grand)." @retry="load" @row="(r) => can('templates.update') && edit(r)">
      <template #c-dims="{ row }">{{ row.max_length_cm }} × {{ row.max_width_cm }} × {{ row.max_height_cm }} cm</template>
      <template #c-max_weight_kg="{ row }">{{ String(row.max_weight_kg).replace('.', ',') }} kg</template>
      <template #c-active="{ row }"><Badge :s="row.active ? 'active' : 'disabled'" /></template>
    </DataTable>
  </section>
  <Modal v-if="f" :title="f.id ? 'Modifier ' + f.name : 'Nouveau gabarit'" wide @close="f = null">
    <div class="grid g3">
      <Field v-model="f.code" label="Code" required :error="errors.code" help="Lettres, chiffres, tirets." />
      <Field v-model="f.name" label="Nom affiché" required :error="errors.name" />
      <Field v-model="f.illustration" label="Illustration" required :options="[{ value: 'envelope', label: 'Enveloppe' }, { value: 'small', label: 'Petit colis' }, { value: 'medium', label: 'Moyen colis' }, { value: 'large', label: 'Grand colis' }]" :error="errors.illustration" />
      <Field v-model="f.max_length_cm" label="Longueur max. (cm)" type="number" min="1" required :error="errors.max_length_cm" />
      <Field v-model="f.max_width_cm" label="Largeur max. (cm)" type="number" min="1" required :error="errors.max_width_cm" />
      <Field v-model="f.max_height_cm" label="Hauteur max. (cm)" type="number" min="1" required :error="errors.max_height_cm" />
      <Field v-model="f.max_weight_kg" label="Poids max. (kg)" type="number" min="0.01" step="0.01" required :error="errors.max_weight_kg" />
      <Field v-model="f.surcharge_xof" label="Supplément (F CFA)" type="number" min="0" required :error="errors.surcharge_xof" />
      <Field v-model="f.sort" label="Ordre d'affichage" type="number" min="0" :error="errors.sort" />
    </div>
    <Switch v-model="f.active" label="Proposé aux expéditeurs" />
    <template #foot><Btn kind="o" @click="f = null">Annuler</Btn><Btn kind="p" :loading="busy" @click="save">Enregistrer</Btn></template>
  </Modal>
</template>

<script setup>
import { ref, onMounted } from 'vue';
import { get, post, put, fmt } from '../api.js';
import { can, Btn, Badge, Field, Switch, Modal, DataTable, useLoad, useAction } from '../ui.js';

const { data, loading, error, load } = useLoad(async () => (await get('/platform/templates')).data);
const cols = [{ key: 'code', label: 'Code' }, { key: 'name', label: 'Nom' }, { key: 'dims', label: 'Dimensions max.' }, { key: 'max_weight_kg', label: 'Poids max.' },
  { key: 'surcharge_xof', label: 'Supplément', right: true, fmt: fmt.xof }, { key: 'version', label: 'Version', right: true }, { key: 'active', label: 'État' }];
const f = ref(null);
const { busy, errors, run } = useAction();
function edit(r) { f.value = r ? { ...r } : { code: '', name: '', illustration: 'small', max_length_cm: null, max_width_cm: null, max_height_cm: null, max_weight_kg: null, surcharge_xof: 0, sort: (data.value?.length || 0) * 10, active: true }; }
async function save() {
  try { await run(() => (f.value.id ? put('/platform/templates/' + f.value.id, f.value) : post('/platform/templates', f.value)), { success: 'Gabarit enregistré.' }); f.value = null; load(); } catch {}
}
onMounted(load);
</script>
