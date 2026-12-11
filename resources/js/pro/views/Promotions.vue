<template>
  <div class="head-row">
    <p class="muted small" style="margin:0">Codes propres à votre entreprise : jamais applicables aux devis d'un autre transporteur.</p>
    <div class="page-actions"><Btn v-if="can('promotions.update')" kind="p" @click="edit(null)">Créer un code</Btn></div>
  </div>
  <section class="card stack">
    <div class="filters"><Field v-model="filters.q" label="Rechercher" type="search" placeholder="Code" /><Field v-model="filters.status" label="État" :options="[{ value: 'active', label: 'Actif' }, { value: 'disabled', label: 'Désactivé' }]" placeholder="Tous" /></div>
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" empty-text="Aucune promotion." @retry="load" @reset="reset">
      <template #c-code="{ row }"><strong>{{ row.code }}</strong></template>
      <template #c-value="{ row }">{{ row.type === 'percent' ? row.value + ' %' : fmt.xof(row.value) }}<div v-if="row.max_discount_xof" class="small muted">plafond {{ fmt.xof(row.max_discount_xof) }}</div></template>
      <template #c-period="{ row }"><span class="small">{{ fmt.date(row.starts_at) }} → {{ row.ends_at ? fmt.date(row.ends_at) : 'sans fin' }}</span></template>
      <template #c-usage="{ row }">{{ row.used_count }} / {{ row.max_uses || '∞' }}<div class="small muted">{{ row.per_user_limit ? row.per_user_limit + ' par client' : '' }}{{ row.min_order_xof ? ' · min ' + fmt.xof(row.min_order_xof) : '' }}</div></template>
      <template #c-status="{ row }"><Badge :s="row.expired ? 'expired' : row.exhausted ? 'exhausted' : row.status" /></template>
      <template #c-actions="{ row }"><template v-if="can('promotions.update')"><Btn kind="o" sm @click="edit(row)">Modifier</Btn> <Switch :model-value="row.status === 'active'" :label="row.status === 'active' ? 'Actif' : 'Désactivé'" @update:model-value="tog = row" /></template></template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
  <Modal v-if="form" :title="form.id ? 'Modifier ' + form.code : 'Créer un code'" @close="form = null">
    <div class="grid g2">
      <Field v-model="form.code" label="Code" required :error="errors.code" />
      <Field v-model="form.type" label="Type" :options="[{ value: 'percent', label: 'Pourcentage' }, { value: 'fixed', label: 'Montant fixe' }]" required />
      <Field v-model="form.value" :label="form.type === 'percent' ? 'Valeur (%)' : 'Valeur (F CFA)'" type="number" min="1" required :error="errors.value" />
      <Field v-model="form.max_discount_xof" label="Plafond de remise (F CFA)" type="number" min="1" />
      <Field v-model="form.min_order_xof" label="Commande minimum (F CFA)" type="number" min="0" />
      <Field v-model="form.max_uses" label="Utilisations max." type="number" min="1" />
      <Field v-model="form.per_user_limit" label="Limite par client" type="number" min="1" />
      <span></span>
      <Field v-model="form.starts_at" label="Début" type="datetime-local" required :error="errors.starts_at" />
      <Field v-model="form.ends_at" label="Fin" type="datetime-local" :error="errors.ends_at" />
    </div>
    <div class="card" style="background:var(--primary-soft);padding:12px"><strong>Aperçu</strong> — sur un transport de {{ fmt.xof(sample) }} : remise {{ fmt.xof(discount) }}, total {{ fmt.xof(sample - discount) }}.
      <Field v-model="sample" label="Montant d'exemple" type="number" min="0" /></div>
    <template #foot><Btn kind="o" @click="form = null">Annuler</Btn><Btn kind="p" :loading="busy" @click="save">Enregistrer</Btn></template>
  </Modal>
  <Confirm v-if="tog" :title="tog.status === 'active' ? 'Désactiver ' + tog.code : 'Réactiver ' + tog.code" :danger="tog.status === 'active'" :busy="busy" @close="tog = null" @confirm="toggle"><p>Les devis déjà confirmés ne sont pas modifiés.</p></Confirm>
</template>

<script setup>
import { ref, computed } from 'vue';
import { post, put, fmt } from '../../admin/api.js';
import { can, Btn, Badge, Field, Switch, Modal, Confirm, DataTable, Pager, useList, useAction } from '../../admin/ui.js';

const { filters, res, loading, error, load, filtered, reset, go } = useList('/tenant/promotions', { q: '', status: '' });
const cols = [{ key: 'code', label: 'Code' }, { key: 'type', label: 'Type', fmt: (v) => (v === 'percent' ? 'Pourcentage' : 'Fixe') }, { key: 'value', label: 'Valeur' }, { key: 'period', label: 'Période' }, { key: 'usage', label: 'Usage' }, { key: 'status', label: 'État' }, { key: 'actions', label: '' }];
const form = ref(null), tog = ref(null), sample = ref(3000);
const { busy, errors, run } = useAction();
const local = (dt) => { if (!dt) return ''; const x = new Date(dt); x.setMinutes(x.getMinutes() - x.getTimezoneOffset()); return x.toISOString().slice(0, 16); };
const discount = computed(() => {
  const f = form.value; if (!f || !f.value || (f.min_order_xof && sample.value < f.min_order_xof)) return 0;
  let d = f.type === 'percent' ? Math.floor((sample.value * f.value) / 100) : f.value;
  if (f.max_discount_xof) d = Math.min(d, f.max_discount_xof);
  return Math.min(d, sample.value);
});
function edit(p) { form.value = p ? { ...p, starts_at: local(p.starts_at), ends_at: local(p.ends_at) } : { id: null, code: '', type: 'percent', value: 10, max_discount_xof: null, min_order_xof: null, max_uses: null, per_user_limit: 1, starts_at: local(Date.now()), ends_at: '' }; }
async function save() {
  const f = form.value, iso = (x) => (x ? new Date(x).toISOString() : null);
  const body = { code: f.code, type: f.type, value: f.value, max_discount_xof: f.max_discount_xof || null, min_order_xof: f.min_order_xof || null, max_uses: f.max_uses || null, per_user_limit: f.per_user_limit || null, starts_at: iso(f.starts_at), ends_at: iso(f.ends_at) };
  try { await run(() => (f.id ? put('/tenant/promotions/' + f.id, body) : post('/tenant/promotions', body)), { success: 'Promotion enregistrée.' }); form.value = null; load(); } catch {}
}
async function toggle() { try { await run(() => post('/tenant/promotions/' + tog.value.id + '/toggle', { confirm: true }), { success: 'Promotion mise à jour.' }); } catch {} tog.value = null; load(); }
</script>
