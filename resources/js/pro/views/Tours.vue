<template>
  <div class="head-row">
    <p class="muted small" style="margin:0">Distances à vol d'oiseau entre arrêts géolocalisés ; durées et itinéraires routiers indisponibles (fournisseur cartographique BLOQUÉ).</p>
    <div class="page-actions"><Btn v-if="can('tours.manage')" kind="p" @click="edit(null)">Créer une tournée</Btn></div>
  </div>
  <section class="card stack">
    <div class="filters">
      <Field v-model="filters.day" label="Date" type="date" />
      <Field v-model="filters.zone" label="Zone" type="search" />
      <Field v-model="filters.courier" label="Livreur" :options="couriers" placeholder="Tous" />
    </div>
    <div class="split">
      <div class="stack">
        <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" clickable empty-text="Aucune tournée." @retry="load" @reset="reset" @row="(r) => (sel = r)">
          <template #c-reference="{ row }"><strong>{{ row.reference }}</strong><div class="small muted">{{ fmt.date(row.day) }} · v{{ row.version }}</div></template>
          <template #c-courier="{ row }">{{ row.courier || '—' }}<div class="small muted">{{ VEH[row.vehicle] || '' }}</div></template>
          <template #c-stops="{ row }">{{ row.stops.length }} arrêts · {{ row.load }} envois</template>
          <template #c-distance="{ row }">{{ row.distance_m ? (row.distance_m / 1000).toLocaleString('fr-FR', { maximumFractionDigits: 1 }) + ' km' : '—' }}</template>
          <template #c-status="{ row }"><Badge :s="row.status" /></template>
        </DataTable>
        <Pager :meta="res?.meta" @page="go" />
      </div>
      <section v-if="sel" class="card stack">
        <div class="row between"><h2 style="margin:0">{{ sel.reference }}</h2><Badge :s="sel.status" /></div>
        <svg viewBox="0 0 300 200" role="img" :aria-label="'Plan schématique de la tournée ' + sel.reference" style="background:#EEF0F5;border-radius:10px">
          <polyline :points="geo.map(p => p.x + ',' + p.y).join(' ')" fill="none" stroke="#D10AA4" stroke-width="2" />
          <g v-for="p in geo" :key="p.i"><circle :cx="p.x" :cy="p.y" r="9" :fill="p.kind === 'pickup' ? '#fff' : '#D10AA4'" stroke="#D10AA4" stroke-width="2" /><text :x="p.x" :y="p.y + 4" text-anchor="middle" font-size="10" :fill="p.kind === 'pickup' ? '#191B26' : '#fff'">{{ p.i }}</text></g>
          <text v-if="!geo.length" x="150" y="100" text-anchor="middle" font-size="12" fill="#626777">Arrêts non géolocalisés</text>
        </svg>
        <ol class="stops"><li v-for="s in sel.stops" :key="s.id"><span>{{ s.kind === 'pickup' ? 'Collecte' : 'Remise' }} · <RouterLink :to="'/pro/missions/' + s.shipment">{{ s.reference }}</RouterLink> · {{ s.label }}</span><Badge :s="s.status === 'done' ? 'done' : 'pending'" :label="s.status === 'done' ? 'Terminé' : 'À faire'" /></li></ol>
        <div v-if="can('tours.manage') && sel.status !== 'done'" class="row">
          <Btn kind="o" @click="edit(sel)">Modifier l'ordre</Btn>
          <Btn v-if="can('missions.assign')" kind="p" @click="assignOpen = true">Attribuer</Btn>
        </div>
      </section>
      <section v-else class="card empty small">Sélectionnez une tournée pour voir ses arrêts.</section>
    </div>
  </section>

  <Modal v-if="form" wide :title="form.id ? 'Modifier ' + form.reference : 'Créer une tournée'" @close="form = null">
    <div class="grid g2"><Field v-model="form.day" label="Date" type="date" required :error="errors.day" /><Field v-model="form.zone" label="Zone" /></div>
    <div class="grid g2">
      <div class="stack"><strong>Missions disponibles</strong>
        <div v-if="!avail.length" class="muted small">Aucune mission disponible hors tournée.</div>
        <div v-for="m in avail" :key="m.id" class="row between small"><span>{{ m.reference }} · {{ m.origin }} → {{ m.destination }}</span><Btn kind="o" sm @click="addMission(m)">Ajouter</Btn></div>
      </div>
      <div class="stack"><strong>Ordre des arrêts</strong><p class="small muted" style="margin:0">La collecte doit précéder la remise ; un arrêt terminé ne peut pas être déplacé.</p>
        <ol class="stops"><li v-for="(s, i) in form.stops" :key="s.shipment + s.kind"><span style="flex:1">{{ s.kind === 'pickup' ? 'Collecte' : 'Remise' }} · {{ s.reference }}<span v-if="s.done" class="muted"> (terminé)</span></span>
          <button class="btn btn-i sm" :aria-label="'Monter ' + s.reference" :disabled="i === 0 || s.done" @click="move(i, -1)">↑</button><button class="btn btn-i sm" :aria-label="'Descendre ' + s.reference" :disabled="i === form.stops.length - 1 || s.done" @click="move(i, 1)">↓</button>
          <button v-if="!s.done" class="btn btn-i sm" :aria-label="'Retirer ' + s.reference" @click="form.stops.splice(i, 1)"><Icon n="trash" :size="16" /></button></li></ol>
      </div>
    </div>
    <template #foot><Btn kind="o" @click="form = null">Annuler</Btn><Btn kind="p" :loading="busy" :disabled="!form.stops.length" @click="save">Enregistrer</Btn></template>
  </Modal>
  <Modal v-if="assignOpen" title="Attribuer la tournée" @close="assignOpen = false">
    <Field v-model="courier" label="Livreur" :options="couriers" required />
    <p class="small muted">Chaque mission non attribuée de la tournée est attribuée au livreur (contrôles d'éligibilité appliqués mission par mission).</p>
    <template #foot><Btn kind="o" @click="assignOpen = false">Annuler</Btn><Btn kind="p" :loading="busy" :disabled="!courier" @click="assign">Confirmer</Btn></template>
  </Modal>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { get, post, put, fmt } from '../../admin/api.js';
import { can, notify, Btn, Badge, Field, Modal, Icon, DataTable, Pager, useList, useAction } from '../../admin/ui.js';

const VEH = { foot: 'À pied', bike: 'Vélo', moto: 'Moto', car: 'Voiture', van: 'Camionnette' };
const { filters, res, loading, error, load, filtered, reset, go } = useList('/tenant/tours', { day: '', zone: '', courier: '' });
const cols = [{ key: 'reference', label: 'Tournée' }, { key: 'courier', label: 'Livreur' }, { key: 'stops', label: 'Arrêts' }, { key: 'distance', label: 'Distance' }, { key: 'status', label: 'État' }];
const sel = ref(null), form = ref(null), assignOpen = ref(false), courier = ref(''), couriers = ref([]);
const { busy, errors, run } = useAction();
const geo = computed(() => {
  const pts = (sel.value?.stops || []).map((s, i) => ({ ...s, i: i + 1 })).filter((s) => s.lat !== null && s.lng !== null);
  if (!pts.length) return [];
  const la = pts.map((p) => +p.lat), ln = pts.map((p) => +p.lng);
  const [a0, a1, n0, n1] = [Math.min(...la), Math.max(...la), Math.min(...ln), Math.max(...ln)];
  const sx = (n1 - n0) || 1, sy = (a1 - a0) || 1;
  return pts.map((p) => ({ ...p, x: 20 + ((+p.lng - n0) / sx) * 260, y: 180 - ((+p.lat - a0) / sy) * 160 }));
});
const avail = computed(() => (res.value?.available || []).filter((m) => !form.value?.stops.some((s) => s.shipment === m.id)));
function edit(t) {
  form.value = t ? { id: t.id, reference: t.reference, version: t.version, day: t.day, zone: t.zone || '', stops: t.stops.map((s) => ({ shipment: s.shipment, kind: s.kind, reference: s.reference, done: s.status === 'done' })) }
    : { id: null, day: new Date().toISOString().slice(0, 10), zone: '', stops: [] };
}
function addMission(m) {
  const collected = !['CONFIRMED', 'SEARCHING', 'ASSIGNED'].includes(m.status);
  if (!collected) form.value.stops.push({ shipment: m.id, kind: 'pickup', reference: m.reference });
  form.value.stops.push({ shipment: m.id, kind: 'dropoff', reference: m.reference });
}
function move(i, dlt) { const s = form.value.stops, j = i + dlt; if (s[j]?.done) return; [s[i], s[j]] = [s[j], s[i]]; }
async function save() {
  const f = form.value, body = { day: f.day, zone: f.zone || null, stops: f.stops.map((s) => ({ shipment: s.shipment, kind: s.kind })), version: f.version };
  try { const r = await run(() => (f.id ? put('/tenant/tours/' + f.id, body) : post('/tenant/tours', body)), { success: 'Tournée enregistrée.', reload: load }); form.value = null; sel.value = r.data; load(); } catch {}
}
async function assign() {
  try {
    const r = await run(() => post('/tenant/tours/' + sel.value.id + '/assign', { courier: courier.value, version: sel.value.version }), { reload: load });
    notify(r.assigned + ' mission(s) attribuée(s)' + (r.skipped.length ? ' ; ignorées (déjà engagées) : ' + r.skipped.join(', ') : '') + '.');
    assignOpen.value = false; sel.value = r.data; load();
  } catch {}
}
onMounted(async () => { if (can('couriers.read')) try { couriers.value = (await get('/tenant/couriers?status[]=approved&per_page=100')).data.map((c) => ({ value: c.id, label: c.name })); } catch {} });
</script>
