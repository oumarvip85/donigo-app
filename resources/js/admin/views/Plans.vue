<template>
  <div class="head-row">
    <p class="muted" style="margin:0">Offres proposées aux partenaires. Toute modification crée une nouvelle version ; les partenaires existants gardent la version souscrite.</p>
    <div class="page-actions">
      <label class="check" style="align-items:center"><input v-model="archived" type="checkbox" />Afficher les archivées</label>
      <Btn v-if="can('plans.update')" kind="p" to="/admin/offres/nouvelle">Nouvelle offre</Btn>
    </div>
  </div>
  <div v-if="error" class="card"><DataTable :error="error" @retry="load" /></div>
  <div v-else-if="loading && !data" class="grid g3"><div v-for="i in 3" :key="i" class="card skel" style="height:220px"></div></div>
  <div v-else-if="!data.length" class="card empty"><p>Aucune offre publiée. Créez la première offre pour pouvoir approuver des partenaires.</p><Btn v-if="can('plans.update')" kind="p" to="/admin/offres/nouvelle">Créer une offre</Btn></div>
  <div v-else class="grid g3">
    <article v-for="p in data" :key="p.id" class="card stack">
      <div class="row between"><h2 style="margin:0">{{ p.name }}</h2><span class="badge" :class="p.archived ? 'b-muted' : p.visible ? 'b-success' : 'b-warn'">{{ p.archived ? 'Archivée' : p.visible ? 'Publiée' : 'Masquée' }}</span></div>
      <div><span style="font-size:24px;font-weight:700">{{ fmt.xof(p.price_xof) }}</span> <span class="muted">/ {{ PERIOD[p.period] }}</span></div>
      <div>Commission : <strong>{{ fmt.pct(p.commission_pct) }}</strong></div>
      <p class="muted small" style="margin:0">{{ p.description }}</p>
      <ul class="small" style="margin:0;padding-left:18px"><li v-for="f in p.features" :key="f">{{ f }}</li>
        <li v-if="p.limits.max_couriers">Jusqu'à {{ p.limits.max_couriers }} livreurs</li><li v-if="p.limits.max_shipments_month">{{ fmt.int(p.limits.max_shipments_month) }} livraisons / mois</li></ul>
      <div class="muted small">Version {{ p.version }} · {{ p.partners }} partenaire(s)</div>
      <div class="row" style="margin-top:auto">
        <Btn v-if="can('plans.update') && !p.archived" kind="o" sm :to="'/admin/offres/' + p.id">Modifier</Btn>
        <Btn v-if="can('plans.update') && !p.archived" kind="t" sm @click="arch = p">Archiver</Btn>
      </div>
    </article>
  </div>
  <section v-if="can('invoices.read')" class="card stack">
    <div class="row between"><h2 style="margin:0">Factures partenaires</h2><Btn v-if="can('exports.create')" kind="o" sm @click="download('/platform/invoices')">Exporter CSV</Btn></div>
    <DataTable :cols="icols" :rows="inv.res.value?.data || []" :loading="inv.loading.value" :error="inv.error.value" empty-text="Aucune facture émise." @retry="inv.load">
      <template #c-period="{ row }">{{ fmt.date(row.period_start) }} → {{ fmt.date(row.period_end) }}</template>
      <template #c-status="{ row }"><Badge :s="row.status" /></template>
    </DataTable>
    <Pager :meta="inv.res.value?.meta" @page="inv.go" />
  </section>
  <Confirm v-if="arch" :title="'Archiver « ' + arch.name + ' » ?'" confirm-label="Archiver" :busy="busy" @close="arch = null" @confirm="archive">
    <p>L'offre ne pourra plus être choisie. Les {{ arch.partners }} partenaire(s) qui l'utilisent conservent leur version actuelle.</p>
  </Confirm>
</template>

<script setup>
import { ref, watch, onMounted } from 'vue';
import { get, post, fmt, download } from '../api.js';
import { can, Btn, Badge, Confirm, DataTable, Pager, useLoad, useList, useAction } from '../ui.js';

const PERIOD = { monthly: 'mois', quarterly: 'trimestre', yearly: 'an' };
const archived = ref(false);
const { data, loading, error, load } = useLoad(async () => (await get('/platform/plans' + (archived.value ? '?archived=1' : ''))).data);
watch(archived, load);
const inv = can('invoices.read') ? useList('/platform/invoices', {}) : null;
const icols = [{ key: 'number', label: 'Numéro' }, { key: 'company', label: 'Partenaire' }, { key: 'period', label: 'Période' }, { key: 'amount_xof', label: 'Montant', right: true, fmt: fmt.xof }, { key: 'due_on', label: 'Échéance', fmt: fmt.date }, { key: 'status', label: 'État' }];
const arch = ref(null);
const { busy, run } = useAction();
async function archive() { try { await run(() => post('/platform/plans/' + arch.value.id + '/archive', { confirm: true }), { success: 'Offre archivée.' }); arch.value = null; load(); } catch {} }
onMounted(load);
</script>
