<template>
  <div class="head-row">
    <p class="muted small" style="margin:0">Règle de rémunération : {{ rule }}. Les montants dus proviennent du grand livre (gains enregistrés à chaque livraison).</p>
    <div class="page-actions"><Btn v-if="can('exports.create')" kind="o" @click="download('/tenant/payouts/couriers', filters)">Exporter</Btn><Btn v-if="can('payouts.prepare')" kind="p" :disabled="!sel.length" @click="prep = true">Préparer un lot ({{ sel.length }})</Btn></div>
  </div>
  <div class="grid g3">
    <Kpi label="Montant dû" :value="fmt.xof(res?.kpis.due_xof)" :loading="!res" />
    <Kpi label="Programmé (préparé / approuvé)" :value="fmt.xof(res?.kpis.scheduled_xof)" :loading="!res" />
    <Kpi label="Versé" :value="fmt.xof(res?.kpis.paid_xof)" :loading="!res" />
  </div>
  <section class="card stack"><h2 style="margin:0">Soldes par livreur</h2>
    <div v-if="!res" class="skel" style="height:120px"></div>
    <div v-else-if="!res.balances.length" class="empty small">Aucun livreur.</div>
    <div v-else class="table-wrap"><table class="t cards"><thead><tr><th scope="col"><span class="sr-only">Sélection</span></th><th>Livreur</th><th class="right">Missions livrées</th><th class="right">Dû</th><th class="right">Réservé</th><th>Compte</th></tr></thead>
      <tbody><tr v-for="c in res.balances" :key="c.id"><td data-label="Sélection"><input v-model="sel" type="checkbox" :value="c.id" :disabled="c.due_xof <= 0 || !c.account_verified" :aria-label="'Sélectionner ' + c.name" /></td>
        <td data-label="Livreur"><RouterLink :to="'/pro/livreurs/' + c.id">{{ c.name }}</RouterLink></td><td data-label="Missions" class="right">{{ c.missions }}</td><td data-label="Dû" class="right num">{{ fmt.xof(c.due_xof) }}</td><td data-label="Réservé" class="right num">{{ fmt.xof(c.reserved_xof) }}</td>
        <td data-label="Compte">{{ c.account ? c.method + ' ' + c.account : 'Aucun' }} <Badge v-if="c.account" :s="c.account_verified ? 'approved' : 'pending'" :label="c.account_verified ? 'Vérifié' : 'Non vérifié'" /></td></tr></tbody></table></div>
    <p class="small muted">Seuls les livreurs avec un solde positif et un compte vérifié sont sélectionnables.</p>
  </section>
  <section class="card stack"><h2 style="margin:0">Lots</h2>
    <div class="filters"><Field v-model="filters.status" label="Statut" :options="[{ value: 'prepared', label: 'Préparé' }, { value: 'approved', label: 'Approuvé' }, { value: 'paid', label: 'Versé' }, { value: 'rejected', label: 'Refusé' }]" placeholder="Tous" /><Field v-model="filters.from" label="Du" type="date" /><Field v-model="filters.to" label="Au" type="date" /></div>
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" clickable empty-text="Aucun lot." @retry="load" @reset="reset" @row="(r) => (cur = r)">
      <template #c-lines="{ row }">{{ row.lines.length }} livreur(s)</template><template #c-status="{ row }"><Badge :s="row.status" /></template><template #c-created_at="{ row }">{{ fmt.dt(row.created_at) }}</template>
      <template #c-actions="{ row }"><Btn kind="t" sm @click.stop="cur = row">Voir détail</Btn></template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
  <PayoutDrawer v-if="cur" :p="cur" kind="courier" @close="cur = null" @changed="(p) => { cur = p; load(); }" />
  <Confirm v-if="prep" title="Préparer un lot de reversements" :danger="false" confirm-label="Préparer" :busy="busy" @close="prep = false" @confirm="prepare">
    <p>{{ chosen.length }} livreur(s) · total {{ fmt.xof(chosen.reduce((a, c) => a + c.due_xof, 0)) }}. Les montants sont réservés jusqu'à approbation (par une autre personne) puis confirmation avec preuve.</p>
    <ul class="small"><li v-for="c in chosen" :key="c.id">{{ c.name }} — {{ fmt.xof(c.due_xof) }} vers {{ c.account }}</li></ul>
  </Confirm>
</template>

<script setup>
import { ref, computed } from 'vue';
import { post, fmt, download } from '../../admin/api.js';
import { can, Btn, Kpi, Badge, Field, Confirm, DataTable, Pager, useList, useAction } from '../../admin/ui.js';
import PayoutDrawer from '../PayoutDrawer.vue';

const { filters, res, loading, error, load, filtered, reset, go } = useList('/tenant/payouts/couriers', { status: '', from: '', to: '' });
const cols = [{ key: 'reference', label: 'Lot' }, { key: 'lines', label: 'Livreurs' }, { key: 'gross_xof', label: 'Brut', right: true, fmt: fmt.xof }, { key: 'fees_xof', label: 'Commissions', right: true, fmt: fmt.xof }, { key: 'net_xof', label: 'Net', right: true, fmt: fmt.xof }, { key: 'status', label: 'État' }, { key: 'created_at', label: 'Préparé' }, { key: 'actions', label: '' }];
const sel = ref([]), prep = ref(false), cur = ref(null);
const chosen = computed(() => (res.value?.balances || []).filter((c) => sel.value.includes(c.id)));
const rule = computed(() => { const r = res.value?.pay_rule; if (!r) return '…'; return r.mode === 'none' ? 'non configurée (aucun gain calculé — à définir dans Paramètres)' : r.mode === 'fixed' ? fmt.xof(r.value) + ' par livraison' : (r.value / 100).toLocaleString('fr-FR') + ' % du prix de transport'; });
const { busy, run } = useAction();
async function prepare() { try { const r = await run(() => post('/tenant/payouts/couriers', { couriers: sel.value, confirm: true }), { success: 'Lot préparé.', reload: load }); prep.value = false; sel.value = []; cur.value = r.data; load(); } catch { prep.value = false; } }
</script>
