<template>
  <div class="head-row">
    <p class="muted" style="margin:0">Livreurs de votre flotte : disponibilité réelle (position GPS récente) et dossiers.</p>
    <div class="page-actions">
      <Btn v-if="can('exports.create')" kind="o" @click="download('/tenant/couriers', filters)">Exporter</Btn>
      <Btn v-if="can('couriers.invite')" kind="p" @click="inv = { email: '', name: '' }; link = null">Inviter un livreur</Btn>
    </div>
  </div>
  <div class="grid g4">
    <Kpi label="En ligne" :value="fmt.int(res?.kpis.online)" :loading="!res" />
    <Kpi label="Hors ligne" :value="fmt.int(res?.kpis.offline)" :loading="!res" />
    <Kpi label="Dossiers en attente" :value="fmt.int(res?.kpis.pending)" :loading="!res" />
    <Kpi label="Suspendus" :value="fmt.int(res?.kpis.suspended)" :loading="!res" />
  </div>
  <section class="card stack">
    <div class="filters">
      <Field v-model="filters.q" label="Rechercher" type="search" placeholder="Nom" />
      <Field v-model="filters.zone" label="Zone" :options="(res?.zones || []).map(z => ({ value: z, label: z }))" placeholder="Toutes" />
      <Field v-model="filters.vehicle" label="Véhicule" :options="vehicles" placeholder="Tous" />
    </div>
    <Chips v-model="filters.status" multi label="Statut" :options="[{ value: 'pending', label: 'En attente' }, { value: 'approved', label: 'Actifs' }, { value: 'suspended', label: 'Suspendus' }, { value: 'rejected', label: 'Refusés' }]" />
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" clickable empty-text="Aucun livreur. Invitez un premier livreur." @retry="load" @reset="reset" @row="(r) => router.push('/pro/livreurs/' + r.id)">
      <template #c-name="{ row }"><span class="row" style="gap:8px"><span class="logo" style="width:32px;height:32px;border-radius:50%;background:var(--primary-soft);color:var(--plum);display:grid;place-items:center;font-weight:700">{{ row.name?.charAt(0) }}</span><strong>{{ row.name }}</strong></span></template>
      <template #c-vehicle="{ row }">{{ VEH[row.vehicle] || '—' }}<div class="small muted">{{ row.zone || '' }}</div></template>
      <template #c-rating="{ row }">{{ row.rating ?? '—' }}</template>
      <template #c-online="{ row }"><Badge :s="row.online ? 'online' : 'offline'" /><div v-if="row.last_seen" class="small muted">{{ fmt.dt(row.last_seen) }}</div></template>
      <template #c-status="{ row }"><Badge :s="row.status" /> <Badge v-if="row.status === 'pending' || row.documents_status === 'correction'" :s="row.documents_status" /></template>
      <template #c-actions="{ row }">
        <Btn v-if="row.status === 'pending' && can('couriers.verify')" kind="p" sm :to="'/pro/livreurs/' + row.id + '/verification'">Vérifier</Btn>
        <Btn v-else kind="t" sm :to="'/pro/livreurs/' + row.id">Voir dossier</Btn>
      </template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
    <div v-if="res?.invitations.length" class="small muted">Invitations en attente : {{ res.invitations.map(i => i.email + ' (expire ' + fmt.date(i.expires_at) + ')').join(' · ') }}</div>
  </section>
  <Modal v-if="inv" title="Inviter un livreur" @close="inv = null">
    <template v-if="!link">
      <Field v-model="inv.name" label="Nom" required :error="errors.name" />
      <Field v-model="inv.email" label="E-mail" type="email" required :error="errors.email" />
      <p class="small muted">Le livreur crée son compte via le lien, dépose ses pièces puis attend la vérification. Il n'est pas éligible aux missions avant approbation.</p>
    </template>
    <template v-else>
      <div :class="['alert', link.mailed ? 'alert-success' : 'alert-warn']">{{ link.mailed ? 'Invitation envoyée par e-mail.' : "E-mail non envoyé (canal e-mail non configuré) : transmettez le lien ci-dessous par un canal sûr." }}</div>
      <Field :model-value="link.link" label="Lien d'invitation (usage unique)" disabled />
      <p class="small muted">Expire le {{ fmt.dt(link.expires_at) }}.</p>
    </template>
    <template #foot><Btn kind="o" @click="inv = null">Fermer</Btn><Btn v-if="!link" kind="p" :loading="busy" @click="send">Envoyer l'invitation</Btn></template>
  </Modal>
</template>

<script setup>
import { ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { post, fmt, download } from '../../admin/api.js';
import { can, Btn, Kpi, Badge, Field, Chips, Modal, DataTable, Pager, useList, useAction } from '../../admin/ui.js';

const route = useRoute(), router = useRouter();
const VEH = { foot: 'À pied', bike: 'Vélo', moto: 'Moto', car: 'Voiture', van: 'Fourgon' };
const vehicles = Object.entries(VEH).map(([value, label]) => ({ value, label }));
const { filters, res, loading, error, load, filtered, reset, go } = useList('/tenant/couriers', { q: '', zone: '', vehicle: '', status: route.query.status ? [route.query.status] : [] });
const cols = [{ key: 'name', label: 'Livreur' }, { key: 'phone', label: 'Téléphone' }, { key: 'vehicle', label: 'Véhicule' }, { key: 'missions', label: 'Missions', right: true }, { key: 'rating', label: 'Note', right: true }, { key: 'online', label: 'Disponibilité' }, { key: 'status', label: 'Vérification' }, { key: 'actions', label: 'Actions' }];
const inv = ref(null), link = ref(null);
const { busy, errors, run } = useAction();
async function send() { try { link.value = (await run(() => post('/tenant/couriers/invitations', inv.value))).data; load(); } catch {} }
</script>
