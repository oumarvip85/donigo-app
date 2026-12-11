<template>
  <div class="head-row">
    <p class="muted" style="margin:0">Codes de réduction applicables aux devis. Un code ne se cumule pas ; la priorité départage.</p>
    <div class="page-actions">
      <Btn v-if="can('exports.create')" kind="o" @click="download('/platform/promotions', filters)">Exporter CSV</Btn>
      <Btn v-if="can('promotions.update')" kind="p" @click="edit()">Nouvelle promotion</Btn>
    </div>
  </div>
  <section class="card stack">
    <div class="filters">
      <Field v-model="filters.q" label="Code" type="search" />
      <Field v-model="filters.status" label="État" :options="[{ value: 'active', label: 'Actif' }, { value: 'disabled', label: 'Désactivé' }, { value: 'expired', label: 'Expiré' }]" placeholder="Tous" />
      <Field v-model="filters.target" label="Cible" :options="[{ value: 'all', label: 'Tous les partenaires' }, ...partners]" placeholder="Toutes" />
    </div>
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" empty-text="Aucune promotion." @retry="load" @reset="reset">
      <template #c-value="{ row }">{{ row.type === 'percent' ? fmt.pct(row.value) : fmt.xof(row.value) }}<div v-if="row.max_discount_xof" class="small muted">plafond {{ fmt.xof(row.max_discount_xof) }}</div></template>
      <template #c-period="{ row }">{{ fmt.date(row.starts_at) }} → {{ row.ends_at ? fmt.date(row.ends_at) : 'sans fin' }}</template>
      <template #c-uses="{ row }">{{ row.used_count }}{{ row.max_uses ? ' / ' + row.max_uses : '' }}</template>
      <template #c-state="{ row }"><Badge :s="row.state" /></template>
      <template #c-actions="{ row }">
        <template v-if="can('promotions.update')">
          <Btn kind="t" sm @click="edit(row)">Modifier</Btn>
          <Btn :kind="row.state === 'disabled' ? 'g' : 'r'" sm @click="tog = row">{{ row.state === 'disabled' ? 'Activer' : 'Désactiver' }}</Btn>
        </template>
      </template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
  <Modal v-if="f" :title="f.id ? 'Modifier ' + f.code : 'Nouvelle promotion'" wide @close="f = null">
    <div v-if="f.used_count" class="alert alert-warn">Code déjà utilisé {{ f.used_count }} fois : le code et le type ne peuvent plus changer.</div>
    <div class="grid g3">
      <Field v-model="f.code" label="Code" required :disabled="!!f.used_count" :error="errors.code" help="Majuscules, chiffres, tirets." />
      <Field v-model="f.company_id" label="Partenaire ciblé" :options="partners" placeholder="Tous les partenaires" :error="errors.company_id" />
      <Field v-model="f.type" label="Type" required :disabled="!!f.used_count" :options="[{ value: 'percent', label: 'Pourcentage' }, { value: 'fixed', label: 'Montant fixe' }]" :error="errors.type" />
      <Field v-model="f.value" :label="f.type === 'percent' ? 'Valeur (%)' : 'Valeur (F CFA)'" type="number" min="0.01" step="0.01" required :error="errors.value" />
      <Field v-model="f.max_discount_xof" label="Remise max. (F CFA)" type="number" min="1" :error="errors.max_discount_xof" />
      <Field v-model="f.min_order_xof" label="Commande min. (F CFA)" type="number" min="0" :error="errors.min_order_xof" />
      <Field v-model="f.starts_at" label="Début" type="date" required :error="errors.starts_at" />
      <Field v-model="f.ends_at" label="Fin" type="date" :error="errors.ends_at" />
      <Field v-model="f.priority" label="Priorité (1 = la plus forte)" type="number" min="1" :error="errors.priority" />
      <Field v-model="f.max_uses" label="Utilisations max." type="number" min="1" :error="errors.max_uses" />
      <Field v-model="f.per_user_limit" label="Par utilisateur" type="number" min="1" :error="errors.per_user_limit" />
    </div>
    <div class="alert alert-info">Exemple sur une course de 2 500 F CFA : remise de {{ fmt.xof(example) }}.</div>
    <template #foot><Btn kind="o" @click="f = null">Annuler</Btn><Btn kind="p" :loading="busy" @click="save">Enregistrer</Btn></template>
  </Modal>
  <Confirm v-if="tog" :title="(tog.state === 'disabled' ? 'Activer ' : 'Désactiver ') + tog.code + ' ?'" :danger="tog.state !== 'disabled'" :busy="busy" @close="tog = null" @confirm="toggle">
    <p>{{ tog.state === 'disabled' ? 'Le code redevient utilisable dans sa période de validité.' : 'Le code ne sera plus accepté sur les nouveaux devis.' }}</p>
  </Confirm>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { get, post, put, fmt, download } from '../api.js';
import { can, Btn, Badge, Field, Modal, Confirm, DataTable, Pager, useList, useAction } from '../ui.js';

const { filters, res, loading, error, load, filtered, reset, go } = useList('/platform/promotions', { q: '', status: '', target: '' });
const cols = [{ key: 'code', label: 'Code' }, { key: 'target', label: 'Cible' }, { key: 'value', label: 'Remise' }, { key: 'period', label: 'Validité' }, { key: 'uses', label: 'Utilisations', right: true }, { key: 'state', label: 'État' }, { key: 'actions', label: 'Actions' }];
const partners = ref([]), f = ref(null), tog = ref(null);
const { busy, errors, run } = useAction();
const example = computed(() => {
  const x = f.value; if (!x || !x.value) return 0;
  if (x.min_order_xof && 2500 < x.min_order_xof) return 0;
  let d = x.type === 'percent' ? Math.floor(2500 * x.value / 100) : Number(x.value);
  if (x.max_discount_xof) d = Math.min(d, x.max_discount_xof);
  return Math.min(d, 2500);
});
function edit(r) {
  f.value = r ? { ...r, starts_at: r.starts_at?.slice(0, 10), ends_at: r.ends_at?.slice(0, 10) || '', company_id: r.company_id || '' }
    : { code: '', company_id: '', type: 'percent', value: null, max_discount_xof: null, min_order_xof: null, starts_at: new Date().toISOString().slice(0, 10), ends_at: '', priority: 100, max_uses: null, per_user_limit: 1 };
}
async function save() {
  const b = { ...f.value, code: (f.value.code || '').toUpperCase(), company_id: f.value.company_id || null, ends_at: f.value.ends_at || null };
  try { await run(() => (f.value.id ? put('/platform/promotions/' + f.value.id, b) : post('/platform/promotions', b)), { success: 'Promotion enregistrée.' }); f.value = null; load(); } catch {}
}
async function toggle() { try { await run(() => post('/platform/promotions/' + tog.value.id + '/toggle', { active: tog.value.state === 'disabled', confirm: true }), { success: 'Promotion mise à jour.' }); tog.value = null; load(); } catch {} }
onMounted(async () => { if (can('partners.read')) try { partners.value = (await get('/platform/partners?per_page=100&status[]=approved')).data.map((p) => ({ value: p.id, label: p.trade_name })); } catch {} });
</script>
