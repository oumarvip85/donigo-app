<template>
  <div class="head-row">
    <p class="muted" style="margin:0">Journal immuable des actions sensibles. Données personnelles masquées. Horodatage GMT (Abidjan).</p>
    <div class="page-actions"><Btn v-if="can('exports.create')" kind="o" @click="download('/platform/audit', filters)">Exporter CSV</Btn></div>
  </div>
  <section class="card stack">
    <div class="filters">
      <Field v-model="filters.q" label="Rechercher" type="search" placeholder="Action, objet, acteur" />
      <Field v-model="filters.actor" label="Acteur" />
      <Field v-model="filters.object" label="Objet" :options="(res?.objects || []).map((o) => ({ value: o, label: o }))" placeholder="Tous" />
      <Field v-model="filters.outcome" label="Résultat" :options="[{ value: 'success', label: 'Succès' }, { value: 'failure', label: 'Échec' }]" placeholder="Tous" />
      <Field v-model="filters.from" label="Du" type="date" /><Field v-model="filters.to" label="Au" type="date" />
    </div>
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" clickable empty-text="Journal vide." @retry="load" @reset="reset" @row="(r) => (sel = r)">
      <template #c-object="{ row }">{{ row.object_type }}<div class="small muted">{{ row.object_id }}</div></template>
      <template #c-outcome="{ row }"><Badge :s="row.outcome" /></template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
  <Modal v-if="sel" drawer :title="sel.action" @close="sel = null">
    <dl class="dl"><dt>Date</dt><dd>{{ fmt.dt(sel.at) }}</dd><dt>Acteur</dt><dd>{{ sel.actor || 'Système' }} ({{ sel.role || '—' }})</dd><dt>Objet</dt><dd>{{ sel.object_type }} {{ sel.object_id }}</dd>
      <dt>Résultat</dt><dd><Badge :s="sel.outcome" /></dd><dt>Motif</dt><dd>{{ sel.reason || '—' }}</dd><dt>Adresse IP</dt><dd>{{ sel.ip || '—' }}</dd><dt>Corrélation</dt><dd><code>{{ sel.correlation_id }}</code></dd></dl>
    <h3>Avant</h3><pre class="json">{{ sel.before ? JSON.stringify(sel.before, null, 2) : '—' }}</pre>
    <h3>Après</h3><pre class="json">{{ sel.after ? JSON.stringify(sel.after, null, 2) : '—' }}</pre>
  </Modal>
</template>

<script setup>
import { ref } from 'vue';
import { fmt, download } from '../api.js';
import { can, Btn, Badge, Field, Modal, DataTable, Pager, useList } from '../ui.js';

const { filters, res, loading, error, load, filtered, reset, go } = useList('/platform/audit', { q: '', actor: '', object: '', outcome: '', from: '', to: '' });
const cols = [{ key: 'at', label: 'Date', fmt: fmt.dt }, { key: 'actor', label: 'Acteur', fmt: (v) => v || 'Système' }, { key: 'role', label: 'Rôle' }, { key: 'action', label: 'Action' }, { key: 'object', label: 'Objet' }, { key: 'outcome', label: 'Résultat' }];
const sel = ref(null);
</script>
