<template>
  <div class="head-row">
    <p class="muted" style="margin:0">Livreurs de votre flotte. Les livreurs s'inscrivent dans l'application Donigo Livreur et sont approuvés par la plateforme ; vous ajoutez un livreur approuvé, il accepte depuis son application.</p>
    <div class="page-actions">
      <Btn v-if="can('exports.create')" kind="o" @click="download('/tenant/couriers', filters)">Exporter</Btn>
      <Btn v-if="can('couriers.invite')" kind="p" @click="inv = { contact: '' }; sent = null">Ajouter un livreur</Btn>
    </div>
  </div>
  <div class="grid g4">
    <Kpi label="En ligne" :value="fmt.int(res?.kpis.online)" :loading="!res" />
    <Kpi label="Hors ligne" :value="fmt.int(res?.kpis.offline)" :loading="!res" />
    <Kpi label="Invitations en attente" :value="fmt.int(res?.invitations.length)" :loading="!res" />
    <Kpi label="Suspendus" :value="fmt.int(res?.kpis.suspended)" :loading="!res" />
  </div>
  <section class="card stack">
    <div class="filters">
      <Field v-model="filters.q" label="Rechercher" type="search" placeholder="Nom" />
      <Field v-model="filters.zone" label="Zone" :options="(res?.zones || []).map(z => ({ value: z, label: z }))" placeholder="Toutes" />
      <Field v-model="filters.vehicle" label="Véhicule" :options="vehicles" placeholder="Tous" />
    </div>
    <Chips v-model="filters.status" multi label="Statut" :options="[{ value: 'approved', label: 'Actifs' }, { value: 'suspended', label: 'Suspendus par la plateforme' }]" />
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" clickable empty-text="Aucun livreur. Ajoutez un livreur approuvé par son e-mail ou son numéro." @retry="load" @reset="reset" @row="(r) => router.push('/pro/livreurs/' + r.id)">
      <template #c-name="{ row }"><span class="row" style="gap:8px"><span class="logo" style="width:32px;height:32px;border-radius:50%;background:var(--primary-soft);color:var(--plum);display:grid;place-items:center;font-weight:700">{{ row.name?.charAt(0) }}</span><strong>{{ row.name }}</strong></span></template>
      <template #c-vehicle="{ row }">{{ VEH[row.vehicle] || '—' }}<div class="small muted">{{ row.zone || '' }}</div></template>
      <template #c-rating="{ row }">{{ row.rating ?? '—' }}</template>
      <template #c-online="{ row }"><Badge :s="row.online ? 'online' : 'offline'" /><div v-if="row.last_seen" class="small muted">{{ fmt.dt(row.last_seen) }}</div></template>
      <template #c-status="{ row }"><Badge :s="row.status" /><div class="small muted">{{ row.marketplace && row.marketplace_opt_in ? 'Colis particuliers : oui' : row.marketplace ? 'Particuliers : à activer par le livreur' : '' }}</div></template>
      <template #c-actions="{ row }"><Btn kind="t" sm :to="'/pro/livreurs/' + row.id">Voir</Btn></template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
    <div v-if="res?.invitations.length" class="stack"><strong class="small">Invitations en attente de réponse du livreur</strong>
      <div v-for="i in res.invitations" :key="i.id" class="row between"><span>{{ i.name }} <span class="small muted">{{ i.phone }} · expire le {{ fmt.date(i.expires_at) }}</span></span><Btn v-if="can('couriers.invite')" kind="t" sm :loading="busy" @click="cancel(i)">Annuler</Btn></div>
    </div>
  </section>
  <Modal v-if="inv" title="Ajouter un livreur" @close="inv = null">
    <template v-if="!sent">
      <Field v-model="inv.contact" label="E-mail ou numéro du livreur" placeholder="+225 07 00 00 00 00" required :error="errors.contact" />
      <p class="small muted">Le livreur doit déjà être inscrit dans l'application Donigo Livreur, approuvé par la plateforme et sans autre entreprise. Il reçoit l'invitation dans son application et l'accepte ou la refuse. Vous ne pouvez ni approuver ni supprimer un livreur.</p>
    </template>
    <div v-else class="alert alert-success">Invitation envoyée à {{ sent.name }}. Elle expire le {{ fmt.dt(sent.expires_at) }}.</div>
    <template #foot><Btn kind="o" @click="inv = null">Fermer</Btn><Btn v-if="!sent" kind="p" :loading="busy" :disabled="!inv.contact.trim()" @click="send">Envoyer l'invitation</Btn></template>
  </Modal>
</template>

<script setup>
import { ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { post, del, fmt, download } from '../../admin/api.js';
import { can, Btn, Kpi, Badge, Field, Chips, Modal, DataTable, Pager, useList, useAction } from '../../admin/ui.js';

const route = useRoute(), router = useRouter();
const VEH = { foot: 'À pied', bike: 'Vélo', moto: 'Moto', car: 'Voiture', van: 'Camionnette' };
const vehicles = Object.entries(VEH).map(([value, label]) => ({ value, label }));
const { filters, res, loading, error, load, filtered, reset, go } = useList('/tenant/couriers', { q: '', zone: '', vehicle: '', status: route.query.status ? [route.query.status] : [] });
const cols = [{ key: 'name', label: 'Livreur' }, { key: 'phone', label: 'Téléphone' }, { key: 'vehicle', label: 'Véhicule' }, { key: 'missions', label: 'Missions', right: true }, { key: 'rating', label: 'Note', right: true }, { key: 'online', label: 'Disponibilité' }, { key: 'status', label: 'Vérification' }, { key: 'actions', label: 'Actions' }];
const inv = ref(null), sent = ref(null);
const { busy, errors, run } = useAction();
async function send() { try { sent.value = (await run(() => post('/tenant/couriers/invitations', inv.value))).data; load(); } catch {} }
async function cancel(i) { try { await run(() => del('/tenant/couriers/invitations/' + i.id), { success: 'Invitation annulée.' }); load(); } catch {} }
</script>
