<template>
  <div class="head-row">
    <p class="muted" style="margin:0">Demandes d'assistance de tous les acteurs. Les tickets non lus apparaissent en gras.</p>
    <div class="page-actions"><Btn v-if="can('tickets.reply')" kind="p" @click="openNew">Nouveau ticket</Btn></div>
  </div>
  <div class="grid g4">
    <Kpi label="Ouverts" :value="fmt.int(res?.kpis.open)" :loading="!res" />
    <Kpi label="En attente de réponse" :value="fmt.int(res?.kpis.pending)" :loading="!res" />
    <Kpi label="Non lus" :value="fmt.int(res?.kpis.unread)" :loading="!res" />
    <Kpi label="Qui me sont attribués" :value="fmt.int(res?.kpis.mine)" :loading="!res" />
  </div>
  <section class="card stack">
    <div class="filters">
      <Field v-model="filters.q" label="Rechercher" type="search" placeholder="Référence ou objet" />
      <Field v-model="filters.priority" label="Priorité" :options="PRIO" placeholder="Toutes" />
      <Field v-model="filters.role" label="Demandeur" :options="ROLES" placeholder="Tous" />
      <label class="check" style="align-items:center"><input v-model="filters.mine" type="checkbox" />Mes tickets</label>
    </div>
    <Chips v-model="filters.status" multi label="Statut" :options="[{ value: 'open', label: 'Ouvert' }, { value: 'pending', label: 'En attente' }, { value: 'resolved', label: 'Résolu' }]" />
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" clickable empty-text="Aucun ticket." @retry="load" @reset="reset" @row="(r) => $router.push('/admin/tickets/' + r.id)">
      <template #c-subject="{ row }"><span :style="row.unread ? 'font-weight:700' : ''">{{ row.subject }}</span><span v-if="row.unread" class="sr-only"> (non lu)</span></template>
      <template #c-priority="{ row }"><Badge :s="row.priority" /></template>
      <template #c-status="{ row }"><Badge :s="row.status" /></template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
  <Modal v-if="nt" title="Nouveau ticket" wide @close="nt = null">
    <div class="grid g2">
      <Field v-model="nt.requester_role" label="Type de demandeur" :options="[{ value: 'platform', label: 'Interne' }, ...ROLES]" required :error="errors.requester_role" />
      <Field v-model="nt.requester_label" label="Demandeur (nom, société)" required :error="errors.requester_label" />
      <Field v-model="nt.priority" label="Priorité" :options="PRIO" required :error="errors.priority" />
      <Field v-model="nt.shipment_reference" label="Référence livraison (facultatif)" :error="errors.shipment_reference" />
    </div>
    <Field v-model="nt.subject" label="Objet" required :error="errors.subject" />
    <Field v-model="nt.body" label="Message" type="textarea" required :error="errors.body" />
    <template #foot><Btn kind="o" @click="nt = null">Annuler</Btn><Btn kind="p" :loading="busy" @click="create">Créer</Btn></template>
  </Modal>
</template>

<script setup>
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { post, fmt } from '../api.js';
import { can, Btn, Kpi, Badge, Field, Chips, Modal, DataTable, Pager, useList, useAction } from '../ui.js';

const PRIO = [{ value: 'urgent', label: 'Urgente' }, { value: 'high', label: 'Haute' }, { value: 'normal', label: 'Normale' }, { value: 'low', label: 'Basse' }];
const ROLES = [{ value: 'partner', label: 'Partenaire' }, { value: 'merchant', label: 'Expéditeur' }, { value: 'courier', label: 'Livreur' }, { value: 'customer', label: 'Client' }];
const router = useRouter();
const { filters, res, loading, error, load, filtered, reset, go } = useList('/platform/tickets', { q: '', priority: '', role: '', mine: false, status: [] });
const cols = [{ key: 'reference', label: 'Ticket' }, { key: 'subject', label: 'Objet' }, { key: 'requester', label: 'Demandeur' }, { key: 'company', label: 'Partenaire' },
  { key: 'priority', label: 'Priorité' }, { key: 'status', label: 'Statut' }, { key: 'assignee', label: 'Attribué à' }, { key: 'last_reply_at', label: 'Dernier message', fmt: fmt.dt }];
const nt = ref(null);
const { busy, errors, run } = useAction();
function openNew() { nt.value = { requester_role: 'partner', requester_label: '', priority: 'normal', shipment_reference: '', subject: '', body: '' }; }
async function create() { try { const r = await run(() => post('/platform/tickets', nt.value), { success: 'Ticket créé.' }); nt.value = null; router.push('/admin/tickets/' + r.data.id); } catch {} }
</script>
