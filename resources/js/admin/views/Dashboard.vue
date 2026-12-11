<template>
  <div class="head-row">
    <p class="muted" style="margin:0">Activité réelle de la plateforme, tous partenaires. Données à l'instant du chargement.</p>
    <div class="page-actions">
      <Btn kind="o" :loading="loading" @click="load"><Icon n="refresh" />Actualiser</Btn>
      <Btn v-if="can('exports.create')" kind="o" @click="download('/platform/dashboard/export')">Exporter CSV</Btn>
      <Btn v-if="can('partners.create')" kind="p" to="/admin/partenaires/nouveau">Ajouter un partenaire</Btn>
    </div>
  </div>
  <div v-if="error" class="card"><DataTable :error="error" @retry="load" /></div>
  <template v-else>
    <div class="grid g4">
      <Kpi label="Partenaires actifs" :value="fmt.int(d?.kpis.partners_active)" :loading="loading && !d" />
      <Kpi label="Livreurs vérifiés" :value="fmt.int(d?.kpis.couriers)" :hint="d ? fmt.int(d.kpis.couriers_online) + ' disponibles maintenant' : ''" :loading="loading && !d" />
      <Kpi label="Livraisons (30 jours)" :value="fmt.int(d?.kpis.shipments_30d)" :loading="loading && !d" />
      <Kpi label="Commissions perçues" :value="d && d.kpis.commissions_xof !== null ? fmt.xof(d.kpis.commissions_xof) : 'Accès restreint'" :loading="loading && !d" />
    </div>
    <div v-if="d" class="grid g4">
      <RouterLink v-if="can('partners.read')" class="card row between" to="/admin/approbations" style="text-decoration:none;color:inherit"><span>Dossiers à examiner</span><Badge :s="d.alerts.approvals ? 'pending' : 'ok'" :label="String(d.alerts.approvals)" /></RouterLink>
      <RouterLink v-if="can('disputes.read')" class="card row between" to="/admin/litiges" style="text-decoration:none;color:inherit"><span>Litiges ouverts</span><Badge :s="d.alerts.disputes ? 'open' : 'ok'" :label="String(d.alerts.disputes)" /></RouterLink>
      <RouterLink v-if="can('tickets.read')" class="card row between" to="/admin/tickets" style="text-decoration:none;color:inherit"><span>Tickets ouverts</span><Badge :s="d.alerts.tickets ? 'open' : 'ok'" :label="String(d.alerts.tickets)" /></RouterLink>
      <RouterLink v-if="d.alerts.payouts !== null" class="card row between" to="/admin/reversements" style="text-decoration:none;color:inherit"><span>Lots à valider / confirmer</span><Badge :s="d.alerts.payouts ? 'prepared' : 'ok'" :label="String(d.alerts.payouts)" /></RouterLink>
    </div>
    <div class="split">
      <section class="card" aria-labelledby="act">
        <h2 id="act">Activité des 14 derniers jours</h2>
        <div v-if="!d" class="skel" style="height:160px"></div>
        <template v-else-if="total">
          <div class="bars" role="img" :aria-label="'Livraisons créées par jour, total ' + total">
            <div v-for="a in d.activity" :key="a.date" class="bar" :style="{ height: (a.count / max * 100) + '%' }" :title="fmt.date(a.date) + ' : ' + a.count"></div>
          </div>
          <div class="bars-x"><span v-for="a in d.activity" :key="a.date">{{ a.date.slice(8) }}</span></div>
          <table class="sr-only"><caption>Livraisons par jour</caption><tr v-for="a in d.activity" :key="a.date"><td>{{ fmt.date(a.date) }}</td><td>{{ a.count }}</td></tr></table>
        </template>
        <div v-else class="empty">Aucune livraison sur la période. Les données apparaîtront dès la première commande réelle.</div>
      </section>
      <section class="card" aria-labelledby="bp">
        <h2 id="bp">Volume par partenaire (30 j)</h2>
        <div v-if="!d" class="skel" style="height:120px"></div>
        <div v-else-if="d.by_partner.length" class="stack">
          <div v-for="p in d.by_partner" :key="p.name" class="hbar"><span>{{ p.name }}</span><div class="track"><div class="fill" :style="{ width: (p.count / bpMax * 100) + '%' }"></div></div><span class="num right">{{ p.count }}</span></div>
        </div>
        <div v-else class="empty">Aucun volume enregistré.</div>
      </section>
    </div>
    <section class="card" aria-labelledby="fl">
      <div class="row between"><h2 id="fl" style="margin:0">Flottes actives</h2><Btn v-if="can('partners.read')" kind="t" to="/admin/partenaires">Voir tous les partenaires</Btn></div>
      <DataTable :cols="cols" :rows="d?.fleet || []" :loading="loading" clickable empty-text="Aucun partenaire actif. Approuvez un premier dossier pour démarrer." @row="(r) => $router.push('/admin/partenaires/' + r.id)">
        <template #c-success_rate="{ row }">{{ row.success_rate === null ? '—' : fmt.pct(row.success_rate) }}</template>
      </DataTable>
    </section>
  </template>
</template>

<script setup>
import { computed, onMounted } from 'vue';
import { get, fmt, download } from '../api.js';
import { can, Btn, Kpi, Badge, Icon, DataTable, useLoad } from '../ui.js';

const { data: dd, loading, error, load } = useLoad(() => get('/platform/dashboard'));
const d = dd;
const max = computed(() => Math.max(1, ...(d.value?.activity || []).map((a) => a.count)));
const total = computed(() => (d.value?.activity || []).reduce((s, a) => s + a.count, 0));
const bpMax = computed(() => Math.max(1, ...(d.value?.by_partner || []).map((a) => a.count)));
const cols = [
  { key: 'name', label: 'Partenaire' }, { key: 'couriers', label: 'Livreurs', right: true }, { key: 'volume', label: 'Livraisons', right: true, fmt: fmt.int },
  { key: 'success_rate', label: 'Taux de réussite', right: true },
];
onMounted(load);
</script>
