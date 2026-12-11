<template>
  <section class="card filters">
    <Field v-model="area" label="Zone" :options="areas" required />
    <Field v-model="service" label="Service" :options="levels" required />
  </section>
  <div v-if="!area || !service" class="card empty">Choisissez une zone et un service.</div>
  <div v-else-if="error" class="card empty" role="alert"><p>{{ error }}</p><Btn kind="o" @click="load">Réessayer</Btn></div>
  <div v-else-if="!d" class="skel" style="height:300px"></div>
  <template v-else>
    <div class="split">
      <section class="card stack">
        <h2 style="margin:0">{{ d.area.name }} · {{ d.service.name }}</h2>
        <p class="small muted" style="margin:0">{{ d.effective ? 'Version en vigueur : v' + d.effective.version + ' depuis le ' + fmt.dt(d.effective.effective_at) : 'Aucun tarif en vigueur : ce service n’est pas proposé dans cette zone.' }}</p>
        <div class="grid g3">
          <Field v-model="f.base_xof" label="Tarif fixe (F CFA)" type="number" min="0" required :error="errors.base_xof" />
          <Field v-model="f.per_km_xof" label="Tarif par km (F CFA)" type="number" min="0" required :error="errors.per_km_xof" />
          <Field v-model="f.included_km" label="Km inclus (seuil distance)" type="number" min="0" required :error="errors.included_km" />
          <Field v-model="f.weight_threshold_g" label="Seuil poids (g)" type="number" min="0" required :error="errors.weight_threshold_g" />
          <Field v-model="f.per_kg_xof" label="Supplément par kg au-delà (F CFA)" type="number" min="0" required :error="errors.per_kg_xof" />
          <Field v-model="f.urgency_xof" label="Supplément urgence (F CFA)" type="number" min="0" required :error="errors.urgency_xof" :help="d.service.code === 'express' ? 'Appliqué au service Express.' : 'Appliqué au service Express uniquement.'" />
          <Field v-model="f.minimum_xof" label="Prix minimum (F CFA)" type="number" min="0" required :error="errors.minimum_xof" />
          <Field v-model="f.effective_at" label="Date d'effet" type="datetime-local" required :error="errors.effective_at" />
          <Field v-model="f.note" label="Note de version" />
        </div>
        <p class="small muted">Suppléments taille : gabarits plateforme ({{ d.templates.map(t => t.name + ' +' + fmt.xof(t.surcharge_xof)).join(', ') || 'aucun' }}). Taxe : aucune taxe configurée.</p>
        <div v-if="can('pricing.update')" class="row"><Btn kind="o" :to="'/pro/zones'">Annuler</Btn><Btn kind="t" @click="fill">Réinitialiser</Btn><Btn kind="p" @click="confirm = true">Enregistrer les tarifs</Btn></div>
      </section>
      <section class="card stack" style="background:var(--primary-soft)">
        <h2 style="margin:0">Exemple de calcul serveur</h2>
        <div class="badge b-warn" style="align-self:flex-start">ENTRÉE DE TEST — distance saisie manuellement</div>
        <div class="grid g2"><Field v-model="t.km" label="Distance de test (km)" type="number" min="0" step="0.1" /><Field v-model="t.weight" label="Poids de test (g)" type="number" min="0" /></div>
        <Field v-model="t.template" label="Gabarit" :options="d.templates.map(x => ({ value: x.code, label: x.name }))" placeholder="Aucun" />
        <Btn kind="o" :loading="sBusy" @click="simulate">Calculer</Btn>
        <table v-if="sim" class="t"><tbody><tr v-for="l in sim.lines" :key="l.code"><td>{{ l.label }}</td><td class="right num">{{ fmt.xof(l.amount) }}</td></tr>
          <tr><td>Taxe</td><td class="right small">{{ sim.tax_note }}</td></tr><tr><td><strong>Total</strong></td><td class="right num"><strong>{{ fmt.xof(sim.total_xof) }}</strong></td></tr></tbody></table>
        <p class="small muted">En production, la distance réelle provient du fournisseur cartographique (BLOQUÉ) ; sans distance, seuls tarif fixe et suppléments s'appliquent.</p>
      </section>
    </div>
    <section class="card"><h2>Historique des versions</h2>
      <DataTable :cols="vcols" :rows="d.versions" row-key="version" empty-text="Aucune version publiée.">
        <template #c-version="{ row }">v{{ row.version }} <Badge v-if="row.effective" s="active" label="En vigueur" /></template>
        <template #c-effective_at="{ row }">{{ fmt.dt(row.effective_at) }}</template>
        <template #c-rule="{ row }"><span class="small">{{ fmt.xof(row.base_xof) }} + {{ fmt.xof(row.per_km_xof) }}/km au-delà de {{ row.included_km }} km · min {{ fmt.xof(row.minimum_xof) }}</span></template>
      </DataTable>
      <p class="small muted">Les devis et envois déjà confirmés conservent leur version de tarif.</p>
    </section>
    <Confirm v-if="confirm" title="Publier une nouvelle version" :danger="false" confirm-label="Publier" :busy="busy" @close="confirm = false" @confirm="publish">
      <p>{{ d.area.name }} · {{ d.service.name }} — version v{{ (d.versions[0]?.version || 0) + 1 }}, effective le {{ fmt.dt(f.effective_at) }}.</p>
      <p class="small">{{ fmt.xof(f.base_xof) }} fixe, {{ fmt.xof(f.per_km_xof) }}/km au-delà de {{ f.included_km }} km, {{ fmt.xof(f.per_kg_xof) }}/kg au-delà de {{ f.weight_threshold_g }} g, urgence {{ fmt.xof(f.urgency_xof) }}, minimum {{ fmt.xof(f.minimum_xof) }}.</p>
      <p class="small muted">Aucun devis confirmé n'est réécrit.</p>
    </Confirm>
  </template>
</template>

<script setup>
import { ref, reactive, watch, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { get, post, fmt, qs } from '../../admin/api.js';
import { can, Btn, Badge, Field, Confirm, DataTable, useAction } from '../../admin/ui.js';

const route = useRoute(), router = useRouter();
const area = ref(route.query.area || ''), service = ref(route.query.service || ''), areas = ref([]), levels = ref([]);
const d = ref(null), error = ref(''), confirm = ref(false), sim = ref(null);
const f = reactive({}), t = reactive({ km: 8, weight: 2000, template: '' });
const { busy, errors, run } = useAction();
const { busy: sBusy, run: sRun } = useAction();
const vcols = [{ key: 'version', label: 'Version' }, { key: 'effective_at', label: 'Effet' }, { key: 'rule', label: 'Règle' }, { key: 'by', label: 'Par' }, { key: 'note', label: 'Note' }];
const local = (dt) => { const x = new Date(dt); x.setMinutes(x.getMinutes() - x.getTimezoneOffset()); return x.toISOString().slice(0, 16); };
function fill() {
  const e = d.value?.effective || {};
  Object.assign(f, { base_xof: e.base_xof ?? 0, per_km_xof: e.per_km_xof ?? 0, included_km: e.included_km ?? 0, weight_threshold_g: e.weight_threshold_g ?? 0, per_kg_xof: e.per_kg_xof ?? 0, urgency_xof: e.urgency_xof ?? 0, minimum_xof: e.minimum_xof ?? 0, effective_at: local(Date.now() + 60000), note: '' });
}
async function load() {
  if (!area.value || !service.value) return;
  error.value = ''; d.value = null; sim.value = null;
  router.replace({ query: { area: area.value, service: service.value } });
  try { d.value = await get('/tenant/tariffs' + qs({ area: area.value, service: service.value })); fill(); } catch (e) { if (e.status !== 401) error.value = e.message; }
}
watch([area, service], load);
async function simulate() { try { sim.value = (await sRun(() => post('/tenant/tariffs/simulate', { ...f, service: service.value, test_distance_km: t.km, test_weight_g: t.weight, test_template: t.template || null }))).data; } catch {} }
async function publish() {
  try { await run(() => post('/tenant/tariffs', { ...f, area: area.value, service: service.value, effective_at: new Date(f.effective_at).toISOString(), confirm: true }), { success: 'Nouvelle version publiée.' }); confirm.value = false; router.push('/pro/zones'); } catch { confirm.value = false; }
}
onMounted(async () => {
  try { const a = await get('/tenant/areas'); areas.value = a.data.map((x) => ({ value: x.id, label: x.name })); levels.value = a.levels.map((x) => ({ value: x.id, label: x.name })); } catch {}
  load();
});
</script>
