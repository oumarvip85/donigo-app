<template>
  <div class="head-row"><span></span><div class="page-actions"><Btn v-if="can('exports.create')" kind="o" @click="download('/tenant/reviews', filters)">Exporter</Btn></div></div>
  <div class="grid g3">
    <Kpi label="Note moyenne (avis visibles)" :value="res?.kpis.average === null ? '—' : String(res?.kpis.average).replace('.', ',') + ' / 5'" :loading="!res" />
    <Kpi label="Volume d'avis visibles" :value="fmt.int(res?.kpis.count)" :loading="!res" />
    <Kpi label="Taux de réclamation" :value="res?.kpis.claim_rate === null ? '—' : fmt.pct(res?.kpis.claim_rate)" hint="Réclamations / livraisons effectuées" :loading="!res" />
  </div>
  <div class="grid g2">
    <section class="card"><h2>Répartition des notes</h2><Bars v-if="res" :items="[5, 4, 3, 2, 1].map(n => ({ label: n + ' ★', value: res.histogram[n] || 0 }))" /></section>
    <section class="card"><h2>Note moyenne mensuelle</h2><LineChart v-if="res && monthly.length" :points="monthly" label="Note moyenne par mois" :fmt="(v) => String(v).replace('.', ',')" /><div v-else class="empty small">Pas encore d'avis.</div></section>
  </div>
  <section class="card stack">
    <div class="filters">
      <Field v-model="filters.rating" label="Note" :options="[5, 4, 3, 2, 1].map(n => ({ value: n, label: n + ' ★' }))" placeholder="Toutes" />
      <Field v-model="filters.status" label="Statut" :options="[{ value: 'visible', label: 'Visible' }, { value: 'hidden', label: 'Masqué' }]" placeholder="Tous" />
    </div>
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" empty-text="Aucun avis." @retry="load" @reset="reset">
      <template #c-courier="{ row }"><RouterLink v-if="row.courier_id && can('couriers.read')" :to="'/pro/livreurs/' + row.courier_id">{{ row.courier }}</RouterLink><span v-else>{{ row.courier || '—' }}</span></template>
      <template #c-shipment="{ row }"><RouterLink :to="'/pro/missions/' + row.shipment_id">{{ row.shipment }}</RouterLink></template>
      <template #c-rating="{ row }">{{ '★'.repeat(row.rating) }}<span class="sr-only">{{ row.rating }} sur 5</span></template>
      <template #c-comment="{ row }"><span class="small">{{ row.comment ?? '(masqué)' }}</span><div v-if="row.hidden_reason" class="small muted">Masqué : {{ row.hidden_reason }}</div></template>
      <template #c-at="{ row }">{{ fmt.date(row.at) }}</template>
      <template #c-status="{ row }"><Badge :s="row.status" /></template>
      <template #c-actions="{ row }"><Btn v-if="can('reviews.moderate')" kind="o" sm @click="cur = row; reason = ''">{{ row.status === 'visible' ? 'Masquer' : 'Rétablir' }}</Btn></template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
  <Modal v-if="cur" :title="cur.status === 'visible' ? 'Masquer un avis' : 'Rétablir un avis'" @close="cur = null">
    <p class="small">La décision est journalisée ; la note moyenne du livreur est recalculée sur les avis visibles.</p>
    <Field v-model="reason" label="Motif (10 caractères minimum)" type="textarea" required :error="errors.reason" />
    <template #foot><Btn kind="o" @click="cur = null">Annuler</Btn><Btn kind="p" :loading="busy" @click="moderate">Confirmer</Btn></template>
  </Modal>
</template>

<script setup>
import { ref, computed } from 'vue';
import { post, fmt, download } from '../../admin/api.js';
import { can, Btn, Kpi, Badge, Field, Modal, DataTable, Pager, useList, useAction } from '../../admin/ui.js';
import { Bars, LineChart } from '../charts.js';

const { filters, res, loading, error, load, filtered, reset, go } = useList('/tenant/reviews', { rating: '', status: '' });
const cols = [{ key: 'courier', label: 'Livreur' }, { key: 'shipment', label: 'Commande' }, { key: 'rating', label: 'Note' }, { key: 'comment', label: 'Commentaire' }, { key: 'at', label: 'Date' }, { key: 'status', label: 'Statut' }, { key: 'actions', label: '' }];
const monthly = computed(() => Object.entries(res.value?.monthly || {}).sort().map(([k, v]) => ({ x: k.slice(5) + '/' + k.slice(2, 4), y: v })));
const cur = ref(null), reason = ref('');
const { busy, errors, run } = useAction();
async function moderate() { try { await run(() => post('/tenant/reviews/' + cur.value.id + '/moderation', { action: cur.value.status === 'visible' ? 'hide' : 'show', reason: reason.value }), { success: 'Avis mis à jour.' }); cur.value = null; load(); } catch {} }
</script>
