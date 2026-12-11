<template>
  <div class="grid g3">
    <Kpi label="Non traités" :value="fmt.int(res?.kpis.open)" :loading="!res" />
    <Kpi label="Urgents / hauts" :value="fmt.int(res?.kpis.urgent)" :loading="!res" />
    <Kpi label="Missions en retard" :value="fmt.int(res?.kpis.late)" :loading="!res" />
  </div>
  <section class="card stack">
    <div class="filters">
      <Field v-model="filters.type" label="Type" :options="(res?.types || []).map(t => ({ value: t, label: t }))" placeholder="Tous" />
      <Field v-model="filters.priority" label="Priorité" :options="PRIO" placeholder="Toutes" />
      <Field v-model="filters.zone" label="Zone" type="search" placeholder="Zone" />
      <Field v-model="filters.assignee" label="Responsable" :options="[{ value: 'me', label: 'Moi' }]" placeholder="Tous" />
      <Field v-model="filters.status" label="État" :options="[{ value: 'open', label: 'Ouvert' }, { value: 'in_progress', label: 'En cours' }, { value: 'resolved', label: 'Résolu' }]" placeholder="Non résolus" />
    </div>
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" clickable empty-text="Aucun incident ouvert." @retry="load" @reset="reset" @row="openDrawer">
      <template #c-reference="{ row }"><strong>{{ row.reference }}</strong><div class="small muted">{{ row.shipment.reference }}</div></template>
      <template #c-description="{ row }"><span class="small">{{ row.type }} — {{ row.description }}</span></template>
      <template #c-age="{ row }">{{ age(row.age_minutes) }}</template>
      <template #c-priority="{ row }"><Badge :s="row.priority" /></template>
      <template #c-assignee="{ row }">{{ row.assignee || '—' }}</template>
      <template #c-status="{ row }"><Badge :s="row.status" /></template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>

  <Modal v-if="cur" drawer :title="'Incident ' + (cur.reference || '')" @close="cur = null">
    <div v-if="!det" class="skel" style="height:200px"></div>
    <div v-else class="stack">
      <div class="row"><Badge :s="det.priority" /><Badge :s="det.status" /><span class="muted small">{{ det.type }}</span></div>
      <p style="margin:0">{{ det.description }}</p>
      <div v-if="det.resolution" class="alert alert-success">Résolution : {{ det.resolution }}</div>
      <div class="card" style="padding:12px"><strong>{{ det.shipment.reference }}</strong> <Badge :s="det.shipment.status" :label="det.shipment.status_label" /><div class="small">{{ det.shipment.origin }} → {{ det.shipment.destination }} · {{ det.shipment.courier || 'sans livreur' }}</div></div>
      <div v-if="det.proofs.length"><strong>Preuves</strong><div v-for="p in det.proofs" :key="p.id" class="small"><a v-if="p.has_file" :href="'/api/v1/tenant/missions/' + det.shipment.id + '/proofs/' + p.id">{{ p.stage }} · {{ p.type }}</a><span v-else>{{ p.stage }} · {{ p.type }}</span> — {{ fmt.dt(p.at) }}</div></div>
      <div><strong>Historique</strong><ul class="timeline" style="margin-top:8px"><li v-for="(e, i) in det.events" :key="i"><span class="small"><strong>{{ EV[e.type] || e.type }}</strong> · {{ e.actor }} · {{ fmt.dt(e.at) }}</span><div v-if="e.body" class="small">{{ e.body }}</div></li></ul></div>
      <template v-if="det.status !== 'resolved' && can('incidents.manage')">
        <Field v-model="body" label="Commentaire ou motif de résolution" type="textarea" :error="errors.body" />
        <div class="row">
          <Btn v-if="!cur.mine" kind="p" :loading="busy" @click="act('take')">Prendre en charge</Btn>
          <Btn kind="o" :loading="busy" @click="act('comment')">Commenter</Btn>
          <Btn v-if="canAssign" kind="o" :to="'/pro/missions/' + det.shipment.id + '/attribution'">Réattribuer</Btn>
          <Btn v-if="det.shipment.status === 'FAILED_ATTEMPT' && can('missions.assign')" kind="o" @click="slotOpen = true">Programmer une relivraison</Btn>
          <Btn kind="g" :loading="busy" @click="act('resolve')">Résoudre</Btn>
        </div>
      </template>
      <Btn kind="t" :to="'/pro/missions/' + det.shipment.id">Ouvrir mission</Btn>
    </div>
  </Modal>
  <Modal v-if="slotOpen" title="Programmer une relivraison" @close="slotOpen = false">
    <Field v-model="slot" label="Nouveau créneau" type="datetime-local" required :error="errors.slot" />
    <template #foot><Btn kind="o" @click="slotOpen = false">Annuler</Btn><Btn kind="p" :loading="busy" @click="reschedule">Confirmer</Btn></template>
  </Modal>
</template>

<script setup>
import { ref, computed } from 'vue';
import { useRoute } from 'vue-router';
import { get, post, fmt } from '../../admin/api.js';
import { can, Btn, Kpi, Badge, Field, Modal, DataTable, Pager, useList, useAction } from '../../admin/ui.js';

const route = useRoute();
const PRIO = [{ value: 'urgent', label: 'Urgente' }, { value: 'high', label: 'Haute' }, { value: 'normal', label: 'Normale' }, { value: 'low', label: 'Basse' }];
const EV = { opened: 'Ouvert', taken: 'Pris en charge', comment: 'Commentaire', resolved: 'Résolu' };
const { filters, res, loading, error, load, filtered, reset, go } = useList('/tenant/incidents', { type: '', priority: '', zone: '', assignee: '', status: '', ref: route.query.ref || '' });
const cols = [{ key: 'reference', label: 'Référence' }, { key: 'description', label: 'Motif' }, { key: 'age', label: 'Durée' }, { key: 'priority', label: 'Niveau' }, { key: 'assignee', label: 'Assigné' }, { key: 'status', label: 'État' }];
const cur = ref(null), det = ref(null), body = ref(''), slotOpen = ref(false), slot = ref('');
const { busy, errors, run } = useAction();
const canAssign = computed(() => can('missions.assign') && ['CONFIRMED', 'SEARCHING', 'ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP', 'FAILED_ATTEMPT', 'RESCHEDULED', 'RETURN_PENDING'].includes(det.value?.shipment.status));
const age = (m) => (m < 60 ? m + ' min' : m < 1440 ? Math.floor(m / 60) + ' h ' + (m % 60) + ' min' : Math.floor(m / 1440) + ' j');
async function openDrawer(r) { cur.value = r; det.value = null; body.value = ''; try { det.value = (await get('/tenant/incidents/' + r.id)).data; } catch (e) { cur.value = null; } }
async function act(action) {
  try { await run(() => post('/tenant/incidents/' + cur.value.id + '/actions', { action, body: body.value }), { success: 'Incident mis à jour.' }); if (action === 'take') cur.value.mine = true; body.value = ''; await openDrawer(cur.value); load(); } catch {}
}
async function reschedule() {
  try { await run(() => post('/tenant/missions/' + det.value.shipment.id + '/actions', { action: 'reschedule', slot: slot.value ? new Date(slot.value).toISOString() : '', version: det.value.shipment.version }), { success: 'Relivraison programmée.' }); slotOpen.value = false; openDrawer(cur.value); load(); } catch {}
}
if (route.query.ref) filters.status = '';
</script>
