<template>
  <div v-if="loadErr" class="card"><DataTable :error="loadErr" @retry="init" /></div>
  <form v-else class="split" novalidate @submit.prevent="save">
    <section class="card stack">
      <h2>{{ id ? 'Modifier l\'offre (nouvelle version)' : 'Nouvelle offre' }}</h2>
      <Field v-model="f.name" label="Nom" required :error="errors.name" />
      <Field v-model="f.description" label="Description" type="textarea" :rows="3" :error="errors.description" />
      <div class="grid g3">
        <Field v-model="f.price_xof" label="Prix (F CFA)" type="number" min="0" step="1" required :error="errors.price_xof" />
        <Field v-model="f.period" label="Période" required :options="[{ value: 'monthly', label: 'Mensuelle' }, { value: 'quarterly', label: 'Trimestrielle' }, { value: 'yearly', label: 'Annuelle' }]" :error="errors.period" />
        <Field v-model="f.commission_pct" label="Commission (%)" type="number" min="0" max="50" step="0.01" required :error="errors.commission_pct" />
      </div>
      <div class="grid g2">
        <Field v-model="f.max_couriers" label="Livreurs max." type="number" min="1" help="Vide = illimité" :error="errors['limits.max_couriers']" />
        <Field v-model="f.max_shipments_month" label="Livraisons / mois max." type="number" min="1" help="Vide = illimité" :error="errors['limits.max_shipments_month']" />
      </div>
      <Field v-model="featuresText" label="Fonctionnalités incluses" type="textarea" :rows="4" help="Une par ligne." :error="errors.features" />
      <Switch v-model="f.visible" label="Proposée aux nouveaux partenaires" />
      <div class="row"><Btn kind="p" type="submit" :loading="busy">{{ id ? 'Publier la nouvelle version' : 'Publier l\'offre' }}</Btn><Btn kind="o" to="/admin/offres">Annuler</Btn></div>
    </section>
    <aside class="card stack">
      <h2>Aperçu</h2>
      <div><strong>{{ f.name || 'Nom de l\'offre' }}</strong></div>
      <div style="font-size:24px;font-weight:700">{{ fmt.xof(f.price_xof || 0) }}</div>
      <div>Commission {{ fmt.pct(f.commission_pct ?? 0) }} — sur une course de 2 500 F CFA : {{ fmt.xof(Math.floor(2500 * (f.commission_pct || 0) / 100)) }}</div>
      <template v-if="versions.length">
        <h3>Versions</h3>
        <ul class="small" style="margin:0;padding-left:18px"><li v-for="v in versions" :key="v.version">v{{ v.version }} — {{ fmt.xof(v.price_xof) }}, {{ v.commission_bps / 100 }} % · {{ fmt.date(v.created_at) }}</li></ul>
      </template>
    </aside>
  </form>
</template>

<script setup>
import { ref, reactive, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { get, post, put, fmt } from '../api.js';
import { Btn, Field, Switch, DataTable, useAction } from '../ui.js';

const route = useRoute(), router = useRouter();
const id = route.params.id;
const f = reactive({ name: '', description: '', price_xof: null, period: 'monthly', commission_pct: null, max_couriers: null, max_shipments_month: null, visible: true });
const featuresText = ref(''), versions = ref([]), loadErr = ref('');
const { busy, errors, run } = useAction();
async function init() {
  if (!id) return;
  loadErr.value = '';
  try {
    const p = (await get('/platform/plans/' + id)).data;
    Object.assign(f, { name: p.name, description: p.description || '', price_xof: p.price_xof, period: p.period, commission_pct: p.commission_pct, max_couriers: p.limits.max_couriers ?? null, max_shipments_month: p.limits.max_shipments_month ?? null, visible: p.visible });
    featuresText.value = (p.features || []).join('\n'); versions.value = p.versions;
  } catch (e) { loadErr.value = e.message; }
}
async function save() {
  const body = { name: f.name, description: f.description, price_xof: f.price_xof, period: f.period, commission_pct: f.commission_pct, visible: f.visible,
    limits: { max_couriers: f.max_couriers || null, max_shipments_month: f.max_shipments_month || null }, features: featuresText.value.split('\n').map((s) => s.trim()).filter(Boolean) };
  try { await run(() => (id ? put('/platform/plans/' + id, body) : post('/platform/plans', body)), { success: 'Offre publiée.' }); router.push('/admin/offres'); } catch {}
}
onMounted(init);
</script>
