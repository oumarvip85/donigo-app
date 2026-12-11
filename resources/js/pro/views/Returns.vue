<template>
  <div class="grid g3">
    <Kpi label="À récupérer" :value="fmt.int(res?.kpis.pending)" :loading="!res" />
    <Kpi label="En retour" :value="fmt.int(res?.kpis.returning)" :loading="!res" />
    <Kpi label="Retournés" :value="fmt.int(res?.kpis.returned)" :loading="!res" />
  </div>
  <section class="card stack">
    <div class="filters">
      <Field v-model="filters.q" label="Référence" type="search" />
      <Field v-model="filters.status" label="Statut" :options="[{ value: 'RETURN_PENDING', label: 'Retour à effectuer' }, { value: 'RETURNING', label: 'Retour en cours' }, { value: 'RETURNED', label: 'Retourné' }]" placeholder="Tous" />
    </div>
    <DataTable :cols="cols" :rows="res?.data || []" :loading="loading" :error="error" :filtered="filtered" empty-text="Aucun retour." @retry="load" @reset="reset">
      <template #c-reference="{ row }"><RouterLink :to="'/pro/missions/' + row.id"><strong>{{ row.reference }}</strong></RouterLink></template>
      <template #c-return_reason="{ row }"><span class="small">{{ row.return_reason || '—' }}</span></template>
      <template #c-return_address="{ row }"><span class="small">{{ row.return_address || '—' }}</span></template>
      <template #c-courier="{ row }">{{ row.courier || '—' }}</template>
      <template #c-status="{ row }"><Badge :s="row.status" :label="row.status_label" /></template>
      <template #c-actions="{ row }">
        <Btn kind="t" sm :to="'/pro/missions/' + row.id">Ouvrir mission</Btn>
        <Btn v-if="row.status === 'RETURN_PENDING' && can('missions.assign')" kind="p" sm :to="'/pro/missions/' + row.id + '/attribution'">{{ row.has_courier ? 'Réattribuer' : 'Attribuer' }}</Btn>
        <Btn v-if="row.status === 'RETURNING' && can('missions.assign')" kind="g" sm @click="cur = row">Confirmer le retour</Btn>
      </template>
    </DataTable>
    <Pager :meta="res?.meta" @page="go" />
  </section>
  <Modal v-if="cur" :title="'Confirmer le retour ' + cur.reference" @close="cur = null">
    <p class="small">Le statut « Retourné » n'est appliqué qu'avec une preuve (photo ou reçu signé par l'expéditeur).</p>
    <div class="field"><label for="rp">Preuve de retour *</label><input id="rp" type="file" accept=".pdf,.jpg,.jpeg,.png" @change="file = $event.target.files[0]" /></div>
    <Field v-model="note" label="Commentaire" type="textarea" />
    <template #foot><Btn kind="o" @click="cur = null">Annuler</Btn><Btn kind="g" :loading="busy" :disabled="!file" @click="confirmReturn">Confirmer le retour</Btn></template>
  </Modal>
</template>

<script setup>
import { ref } from 'vue';
import { post, fmt } from '../../admin/api.js';
import { can, Btn, Kpi, Badge, Field, Modal, DataTable, Pager, useList, useAction } from '../../admin/ui.js';

const { filters, res, loading, error, load, filtered, reset, go } = useList('/tenant/returns', { q: '', status: '' });
const cols = [{ key: 'reference', label: 'Référence' }, { key: 'return_reason', label: 'Raison' }, { key: 'return_address', label: 'Adresse retour' }, { key: 'courier', label: 'Livreur' }, { key: 'price_xof', label: 'Frais', right: true, fmt: fmt.xof }, { key: 'status', label: 'Statut' }, { key: 'actions', label: 'Actions' }];
const cur = ref(null), file = ref(null), note = ref('');
const { busy, run } = useAction();
async function confirmReturn() {
  const fd = new FormData(); fd.append('action', 'confirm_return'); fd.append('version', cur.value.version); fd.append('proof', file.value); if (note.value) fd.append('reason', note.value);
  try { await run(() => post('/tenant/missions/' + cur.value.id + '/actions', fd), { success: 'Retour confirmé.', reload: load }); cur.value = null; file.value = null; load(); } catch {}
}
</script>
