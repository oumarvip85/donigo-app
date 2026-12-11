<template>
  <div class="head-row">
    <p class="muted small" style="margin:0">Particuliers ayant expédié avec votre entreprise. Une restriction ne s'applique qu'à votre entreprise, jamais à toute la plateforme.</p>
    <div class="page-actions"><Btn v-if="can('exports.create')" kind="o" @click="download('/tenant/shippers', filters)">Exporter</Btn></div>
  </div>
  <section class="card stack">
    <div class="filters">
      <Field v-model="filters.q" label="Rechercher" type="search" placeholder="Nom" />
      <Field v-model="filters.status" label="État" :options="[{ value: 'active', label: 'Actif' }, { value: 'restricted', label: 'Restreint' }]" placeholder="Tous" />
      <Field v-model="filters.commune" label="Commune" :options="(res?.communes || []).map(c => ({ value: c, label: c }))" placeholder="Toutes" />
      <Field v-model="filters.from" label="Du" type="date" /><Field v-model="filters.to" label="Au" type="date" />
    </div>
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" clickable empty-text="Aucun expéditeur particulier." @retry="load" @reset="reset" @row="openDrawer">
      <template #c-name="{ row }"><strong>{{ row.name }}</strong><div class="small muted">ID {{ row.id.slice(0, 8) }}</div></template>
      <template #c-last_at="{ row }">{{ fmt.dt(row.last_at) }}</template>
      <template #c-status="{ row }"><Badge :s="row.status" /></template>
      <template #c-actions="{ row }"><Btn kind="t" sm @click.stop="openDrawer(row)">Voir profil</Btn></template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
  <Modal v-if="cur" drawer :title="cur.name" @close="cur = null">
    <div v-if="!det" class="skel" style="height:200px"></div>
    <div v-else class="stack">
      <dl class="dl" style="grid-template-columns:110px 1fr"><dt>Téléphone</dt><dd>{{ det.phone || '—' }}</dd><dt>Communes</dt><dd>{{ det.addresses.join(', ') || '—' }}</dd></dl>
      <div v-if="det.restrictions.length"><strong>Restrictions</strong><div v-for="(x, i) in det.restrictions" :key="i" class="small">{{ x.active ? 'Active' : 'Levée le ' + fmt.dt(x.lifted_at) }} · {{ fmt.dt(x.created_at) }} — {{ x.reason }}</div></div>
      <strong>Historique</strong>
      <div v-for="s in det.shipments" :key="s.id" class="row between small"><span>{{ s.reference }} · {{ fmt.date(s.created_at) }} · {{ fmt.xof(s.price_xof) }}</span><span><Badge :s="s.status" :label="s.status_label" /> <Btn kind="t" sm :to="'/pro/missions/' + s.id">Ouvrir mission</Btn></span></div>
      <template v-if="can('shippers.restrict')">
        <Btn v-if="cur.status === 'active'" kind="o" @click="act = 'restrict'">Suspendre pour mon entreprise</Btn>
        <Btn v-else kind="g" @click="act = 'lift'">Lever la restriction</Btn>
      </template>
    </div>
  </Modal>
  <Modal v-if="act" :title="act === 'restrict' ? 'Restreindre cet expéditeur' : 'Lever la restriction'" @close="act = ''">
    <p class="small">{{ act === 'restrict' ? 'L’expéditeur ne pourra plus réserver avec votre entreprise. Son compte reste actif sur la plateforme.' : 'L’expéditeur pourra de nouveau réserver avec votre entreprise.' }}</p>
    <Field v-model="reason" label="Motif (10 caractères minimum)" type="textarea" required :error="errors.reason" />
    <template #foot><Btn kind="o" @click="act = ''">Annuler</Btn><Btn :kind="act === 'restrict' ? 'r' : 'g'" :loading="busy" @click="restrict">Confirmer</Btn></template>
  </Modal>
</template>

<script setup>
import { ref } from 'vue';
import { get, post, fmt, download } from '../../admin/api.js';
import { can, Btn, Badge, Field, Modal, DataTable, Pager, useList, useAction } from '../../admin/ui.js';

const { filters, res, loading, error, load, filtered, reset, go } = useList('/tenant/shippers', { q: '', status: '', commune: '', from: '', to: '' });
const cols = [{ key: 'name', label: 'Expéditeur' }, { key: 'phone', label: 'Téléphone' }, { key: 'shipments', label: 'Envois', right: true }, { key: 'total_xof', label: 'Total', right: true, fmt: fmt.xof }, { key: 'last_at', label: 'Dernière activité' }, { key: 'status', label: 'État' }, { key: 'actions', label: '' }];
const cur = ref(null), det = ref(null), act = ref(''), reason = ref('');
const { busy, errors, run } = useAction();
async function openDrawer(r) { cur.value = r; det.value = null; try { det.value = (await get('/tenant/shippers/' + r.id)).data; } catch { cur.value = null; } }
async function restrict() {
  try { const r = await run(() => post('/tenant/shippers/' + cur.value.id + '/restriction', { action: act.value, reason: reason.value }), { success: 'Restriction mise à jour.' }); cur.value.status = r.data.status; act.value = ''; reason.value = ''; openDrawer(cur.value); load(); } catch {}
}
</script>
