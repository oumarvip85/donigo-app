<template>
  <div class="head-row">
    <p class="muted" style="margin:0">Toutes les livraisons de la plateforme, lecture seule. Les actions opérationnelles relèvent des partenaires.</p>
    <div class="page-actions"><Btn v-if="can('exports.create')" kind="o" @click="download('/platform/shipments', filters)">Exporter CSV</Btn></div>
  </div>
  <div class="grid g4">
    <Kpi label="Créées aujourd'hui" :value="fmt.int(res?.kpis.today)" :loading="!res" />
    <Kpi label="En cours" :value="fmt.int(res?.kpis.active)" :loading="!res" />
    <Kpi label="Livrées" :value="fmt.int(res?.kpis.delivered)" :loading="!res" />
    <Kpi label="Incidents / retours" :value="fmt.int(res?.kpis.incidents)" :loading="!res" />
  </div>
  <section class="card stack">
    <div class="filters">
      <Field v-model="filters.q" label="Référence" type="search" placeholder="LIV-…" />
      <Field v-if="partners.length" v-model="filters.company" label="Partenaire" :options="partners" placeholder="Tous" />
      <Field v-model="filters.zone" label="Zone" :options="(res?.zones || []).map((z) => ({ value: z, label: z }))" placeholder="Toutes" />
      <Field v-model="filters.service" label="Service" :options="(res?.services || []).map((z) => ({ value: z, label: z }))" placeholder="Tous" />
      <Field v-model="filters.from" label="Du" type="date" />
      <Field v-model="filters.to" label="Au" type="date" />
    </div>
    <Chips v-model="filters.status" multi label="États" :options="statusOpts" />
    <Chips v-model="filters.kind" label="Type" :options="[{ value: '', label: 'Toutes' }, { value: 'station', label: 'Envois en gare' }, { value: 'group', label: 'Envois groupés' }]" />
    <div v-if="filters.owner" class="alert alert-info row between">Filtré sur un expéditeur.<Btn kind="t" sm @click="filters.owner = ''; filters.owner_type = ''">Retirer</Btn></div>
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" clickable empty-text="Aucune livraison enregistrée. Elles apparaîtront dès les premières commandes réelles." @retry="load" @reset="reset" @row="open">
      <template #c-route="{ row }">{{ row.origin || '—' }} → {{ row.destination || '—' }}<div v-if="row.station_label" class="small muted">Gare : {{ row.station_label }}</div><div v-if="row.group_label" class="small muted">Envoi groupé : {{ row.group_label }}</div></template>
      <template #c-status="{ row }"><Badge :s="row.status" /></template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
  <Modal v-if="sel" drawer :title="'Livraison ' + (sel.reference || '')" @close="sel = null">
    <div v-if="!sel.timeline" class="skel" style="height:200px"></div>
    <template v-else>
      <div class="row"><Badge :s="sel.status" /></div>
      <dl class="dl"><dt>Partenaire</dt><dd>{{ sel.company || '—' }}</dd><dt>Livreur</dt><dd>{{ sel.courier || '—' }}</dd><dt>Trajet</dt><dd>{{ sel.origin }} → {{ sel.destination }}</dd>
        <dt>Service</dt><dd>{{ sel.service || '—' }}</dd><dt>Prix</dt><dd>{{ fmt.xof(sel.price_xof) }}</dd><dt>Paiement</dt><dd>{{ sel.payment.status || '—' }}</dd><dt>Créée le</dt><dd>{{ fmt.dt(sel.created_at) }}</dd></dl>
      <template v-if="sel.station">
        <h3>Envoi en gare</h3>
        <dl class="dl"><dt>Compagnie</dt><dd>{{ sel.station.company }}</dd><dt>Ville de destination</dt><dd>{{ sel.station.city }}</dd>
          <dt>Frais de car remis</dt><dd>{{ fmt.xof(sel.station.fare_initial_xof) }}</dd><dt>Montant convenu</dt><dd>{{ fmt.xof(sel.station.fare_xof) }}</dd>
          <dt>Payé à la compagnie</dt><dd>{{ sel.station.paid_xof != null ? fmt.xof(sel.station.paid_xof) : '—' }}</dd><dt>N° du reçu</dt><dd>{{ sel.station.ticket || '—' }}</dd>
          <dt>Écart</dt><dd>{{ sel.station.extra_due_xof ? 'Complément ' + fmt.xof(sel.station.extra_due_xof) : sel.station.change_due_xof ? 'Monnaie à rendre ' + fmt.xof(sel.station.change_due_xof) : 'Aucun' }}</dd>
          <dt>Nouveau montant en attente</dt><dd>{{ sel.station.pending ? fmt.xof(sel.station.pending.amount_xof) : 'Non' }}</dd></dl>
      </template>
      <h3>Chronologie</h3>
      <ol class="timeline"><li v-for="(e, i) in sel.timeline" :key="i"><strong>{{ e.label }}</strong> <span class="muted small">{{ fmt.dt(e.at) }}</span><div v-if="e.note" class="small">{{ e.note }}</div></li></ol>
      <div v-if="!sel.timeline.length" class="muted">Aucun événement.</div>
    </template>
  </Modal>
</template>

<script setup>
import { ref, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { get, fmt, download } from '../api.js';
import { can, notify, Btn, Kpi, Badge, Field, Chips, Modal, DataTable, Pager, useList } from '../ui.js';

const route = useRoute();
const q = route.query;
const { filters, res, loading, error, load, filtered, reset, go } = useList('/platform/shipments', { q: q.q || '', company: q.company || '', zone: '', service: '', from: '', to: '', status: [], kind: '', owner_type: q.owner_type || '', owner: q.owner || '' });
const statusOpts = [
  { value: 'SEARCHING', label: 'Recherche livreur' }, { value: 'ASSIGNED', label: 'Assigné' }, { value: 'EN_ROUTE_PICKUP', label: 'En collecte' }, { value: 'COLLECTED', label: 'Collecté' },
  { value: 'EN_ROUTE_DROPOFF', label: 'En livraison' }, { value: 'DELIVERED', label: 'Livré' }, { value: 'FAILED_ATTEMPT', label: 'Tentative échouée' }, { value: 'RETURNING', label: 'Retour' }, { value: 'CANCELLED', label: 'Annulé' },
];
const cols = [
  { key: 'reference', label: 'Référence' }, { key: 'company', label: 'Partenaire' }, { key: 'courier', label: 'Livreur' }, { key: 'route', label: 'Trajet' },
  { key: 'service', label: 'Service' }, { key: 'price_xof', label: 'Prix', right: true, fmt: fmt.xof }, { key: 'status', label: 'État' }, { key: 'created_at', label: 'Créée le', fmt: fmt.dt },
];
const partners = ref([]), sel = ref(null);
async function open(r) {
  sel.value = { ...r };
  try { sel.value = (await get('/platform/shipments/' + r.id)).data; } catch (e) { notify(e.message, true); sel.value = null; }
}
onMounted(async () => { if (can('partners.read')) try { partners.value = (await get('/platform/partners?per_page=100&status[]=approved&status[]=suspended')).data.map((p) => ({ value: p.id, label: p.trade_name })); } catch {} });
</script>
