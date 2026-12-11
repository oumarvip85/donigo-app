<template>
  <div class="support">
    <section class="card stack">
      <div class="filters" style="grid-template-columns:1fr 1fr">
        <Field v-model="filters.q" label="Rechercher" type="search" />
        <Field v-model="filters.status" label="Statut" :options="[{ value: 'open', label: 'Ouvert' }, { value: 'pending', label: 'En attente client' }, { value: 'resolved', label: 'Résolu' }]" placeholder="Tous" />
        <Field v-model="filters.priority" label="Priorité" :options="[{ value: 'urgent', label: 'Urgente' }, { value: 'high', label: 'Haute' }, { value: 'normal', label: 'Normale' }, { value: 'low', label: 'Basse' }]" placeholder="Toutes" />
        <Field v-model="filters.mine" label="Attribués" :options="[{ value: '1', label: 'À moi' }]" placeholder="Tous" />
      </div>
      <div v-if="error" class="empty small" role="alert">{{ error }} <Btn kind="o" sm @click="load">Réessayer</Btn></div>
      <div v-else-if="!res" class="skel" style="height:200px"></div>
      <div v-else-if="!res.data.length" class="empty small">{{ filtered ? 'Aucun ticket pour ces filtres.' : 'Aucun ticket.' }}</div>
      <div class="list-scroll">
        <RouterLink v-for="t in res?.data || []" :key="t.id" :to="'/pro/assistance/' + t.id" :class="['pick', { sel: t.id === route.params.id }]" style="text-decoration:none;color:inherit">
          <div class="row between"><strong>{{ t.reference }}</strong><span><span v-if="t.unread" class="badge b-primary">Nouveau</span> <Badge :s="t.priority" /></span></div>
          <div class="small">{{ t.subject }}</div><div class="small muted">{{ t.requester }} · <Badge :s="t.status === 'pending' ? 'pending' : t.status" :label="TS[t.status]" /> · {{ fmt.dt(t.updated_at) }}</div>
        </RouterLink>
      </div>
      <Pager :meta="res?.meta" @page="go" />
    </section>
    <section class="card stack">
      <div v-if="!route.params.id" class="empty">Sélectionnez un ticket.</div>
      <div v-else-if="!t" class="skel" style="height:300px"></div>
      <template v-else>
        <div class="row between"><div><h2 style="margin:0">{{ t.subject }}</h2><div class="small muted">{{ t.reference }} · {{ t.requester }} ({{ t.requester_role }}) · <Badge :s="t.priority" /> <span v-if="t.escalated" class="badge b-info">Escaladé plateforme</span></div></div><Badge :s="t.status === 'pending' ? 'pending' : t.status" :label="TS[t.status]" /></div>
        <div class="bubbles">
          <div v-for="m in t.messages" :key="m.id" :class="['bubble', m.internal ? 'internal' : m.side === 'agent' ? 'out' : '']">
            {{ m.body }}<div v-if="m.attachments.length" class="small"><a v-for="a in m.attachments" :key="a.index" :href="'/api/v1/tenant/tickets/' + t.id + '/messages/' + m.id + '/attachments/' + a.index" style="margin-right:8px">📎 {{ a.name }}</a></div>
            <div class="meta">{{ m.internal ? 'Note interne · ' : '' }}{{ m.author }} · {{ fmt.dt(m.at) }}</div>
          </div>
        </div>
        <template v-if="can('tickets.reply')">
          <Field v-model="body" label="Réponse" type="textarea" :rows="3" :error="errors.body" />
          <div class="row between">
            <span class="row"><label class="btn btn-i" style="cursor:pointer" aria-label="Joindre des fichiers"><Icon n="clip" /><input type="file" multiple accept=".pdf,.jpg,.jpeg,.png" class="sr-only" @change="files = [...$event.target.files].slice(0, 3)" /></label><span class="small muted">{{ files.map(f => f.name).join(', ') }}</span>
              <label class="row small" style="gap:6px"><input v-model="internal" type="checkbox" /> Note interne (invisible du client)</label></span>
            <Btn kind="p" :loading="busy" :disabled="!body.trim()" @click="reply">Envoyer</Btn>
          </div>
        </template>
      </template>
    </section>
    <section v-if="t" class="card stack">
      <h2 style="margin:0">Fiche</h2>
      <dl class="dl" style="grid-template-columns:90px 1fr"><dt>Demandeur</dt><dd>{{ t.requester }}</dd><dt>Rôle</dt><dd>{{ t.requester_role }}</dd><dt>Assigné</dt><dd>{{ t.assignee || '—' }}</dd></dl>
      <div v-if="t.shipment" class="card" style="padding:12px"><strong>{{ t.shipment.reference }}</strong> <Badge :s="t.shipment.status" :label="t.shipment.status_label" /><div class="small">{{ t.shipment.origin }} → {{ t.shipment.destination }}</div><Btn kind="t" sm :to="'/pro/missions/' + t.shipment.id">Ouvrir mission</Btn></div>
      <template v-if="can('tickets.reply')">
        <div class="row" style="align-items:end"><Field v-model="assignee" label="Attribuer à" :options="t.members.map(m => ({ value: m.id, label: m.name }))" /><Btn kind="o" :disabled="!assignee" :loading="busy" @click="action('assign')">Attribuer</Btn></div>
        <Btn v-if="t.status !== 'resolved'" kind="g" :loading="busy" @click="action('resolve')">Résoudre</Btn>
        <Btn v-else kind="o" :loading="busy" @click="action('reopen')">Rouvrir</Btn>
        <Btn v-if="!t.escalated" kind="t" @click="esc = true">Escalader à la plateforme</Btn>
      </template>
    </section>
  </div>
  <Modal v-if="esc" title="Escalader à la plateforme" @close="esc = false">
    <Field v-model="reason" label="Motif (10 caractères minimum)" type="textarea" required />
    <template #foot><Btn kind="o" @click="esc = false">Annuler</Btn><Btn kind="p" :loading="busy" @click="action('escalate')">Escalader</Btn></template>
  </Modal>
</template>

<script setup>
import { ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { get, post, fmt } from '../../admin/api.js';
import { can, Btn, Badge, Field, Icon, Modal, Pager, useList, useAction } from '../../admin/ui.js';

const route = useRoute();
const TS = { open: 'Ouvert', pending: 'En attente client', resolved: 'Résolu' };
const { filters, res, error, load, filtered, go } = useList('/tenant/tickets', { q: '', status: '', priority: '', mine: '' });
const t = ref(null), body = ref(''), internal = ref(false), files = ref([]), assignee = ref(''), esc = ref(false), reason = ref('');
const { busy, errors, run } = useAction();
async function loadTicket() { t.value = null; if (route.params.id) try { t.value = (await get('/tenant/tickets/' + route.params.id)).data; } catch {} }
watch(() => route.params.id, loadTicket, { immediate: true });
async function reply() {
  const fd = new FormData(); fd.append('body', body.value); fd.append('internal', internal.value ? '1' : '0'); files.value.forEach((f) => fd.append('files[]', f));
  try { t.value = (await run(() => post('/tenant/tickets/' + t.value.id + '/messages', fd), { success: internal.value ? 'Note ajoutée.' : 'Réponse envoyée.' })).data; body.value = ''; files.value = []; internal.value = false; load(); } catch {}
}
async function action(a) {
  try { t.value = (await run(() => post('/tenant/tickets/' + t.value.id + '/actions', { action: a, assignee: assignee.value || null, reason: reason.value || null }), { success: 'Ticket mis à jour.' })).data; esc.value = false; reason.value = ''; load(); } catch {}
}
</script>
