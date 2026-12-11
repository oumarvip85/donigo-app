<template>
  <div class="head-row"><p class="muted small" style="margin:0">Journal en lecture seule de votre entreprise ; aucune entrée ne peut être modifiée ou supprimée.</p>
    <div class="page-actions"><Btn v-if="can('exports.create')" kind="o" @click="download('/tenant/audit', filters)">Exporter</Btn></div></div>
  <section class="card stack">
    <div class="filters">
      <Field v-model="filters.from" label="Du" type="date" /><Field v-model="filters.to" label="Au" type="date" />
      <Field v-model="filters.actor" label="Acteur" type="search" /><Field v-model="filters.action" label="Action (préfixe)" type="search" placeholder="mission., courier.…" />
      <Field v-model="filters.object" label="Objet / référence" type="search" />
      <Field v-model="filters.outcome" label="Résultat" :options="[{ value: 'success', label: 'Succès' }, { value: 'failure', label: 'Échec' }]" placeholder="Tous" />
    </div>
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" clickable empty-text="Aucune entrée." @retry="load" @reset="reset" @row="(r) => (cur = r)">
      <template #c-at="{ row }">{{ fmt.dt(row.at) }}</template>
      <template #c-object="{ row }">{{ row.object_type }} <span class="small muted">{{ row.object_id }}</span></template>
      <template #c-outcome="{ row }"><Badge :s="row.outcome" /></template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
  <Modal v-if="cur" drawer :title="cur.action" @close="cur = null">
    <dl class="dl" style="grid-template-columns:120px 1fr"><dt>Date</dt><dd>{{ fmt.dt(cur.at) }}</dd><dt>Acteur</dt><dd>{{ cur.actor }} ({{ cur.role || '—' }})</dd><dt>Objet</dt><dd>{{ cur.object_type }} {{ cur.object_id }}</dd>
      <dt>Résultat</dt><dd><Badge :s="cur.outcome" /></dd><dt>Motif</dt><dd>{{ cur.reason || '—' }}</dd><dt>IP</dt><dd>{{ cur.ip || '—' }}</dd><dt>Corrélation</dt><dd class="small">{{ cur.correlation_id || '—' }}</dd></dl>
    <h3>Avant</h3><pre class="json">{{ cur.before ? JSON.stringify(cur.before, null, 2) : '—' }}</pre>
    <h3>Après</h3><pre class="json">{{ cur.after ? JSON.stringify(cur.after, null, 2) : '—' }}</pre>
  </Modal>
</template>

<script setup>
import { ref } from 'vue';
import { fmt, download } from '../../admin/api.js';
import { can, Btn, Badge, Field, Modal, DataTable, Pager, useList } from '../../admin/ui.js';

const { filters, res, loading, error, load, filtered, reset, go } = useList('/tenant/audit', { from: '', to: '', actor: '', action: '', object: '', outcome: '' });
const cols = [{ key: 'at', label: 'Date / heure' }, { key: 'actor', label: 'Acteur' }, { key: 'role', label: 'Rôle' }, { key: 'action', label: 'Action' }, { key: 'object', label: 'Référence' }, { key: 'outcome', label: 'Résultat' }];
const cur = ref(null);
</script>
