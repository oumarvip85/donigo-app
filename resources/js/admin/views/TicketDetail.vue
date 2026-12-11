<template>
  <div v-if="error" class="card"><DataTable :error="error" @retry="load" /></div>
  <div v-else-if="!t" class="card"><div class="skel" style="height:220px"></div></div>
  <div v-else class="split">
    <section class="card stack">
      <h2 style="margin:0">{{ t.reference }} — {{ t.subject }}</h2>
      <div class="stack" aria-live="polite">
        <div v-for="m in t.messages" :key="m.id" :class="['bubble', m.side === 'agent' && 'agent', m.internal && 'internal']">
          <div class="small muted">{{ m.internal ? 'Note interne · ' : '' }}{{ m.author || t.requester }} · {{ fmt.dt(m.at) }}</div>{{ m.body }}
          <div v-for="a in m.attachments" :key="a.index"><a :href="`/api/v1/platform/tickets/${t.id}/messages/${m.id}/attachments/${a.index}`"><Icon n="clip" :size="14" /> {{ a.name }}</a></div>
        </div>
      </div>
      <form v-if="can('tickets.reply')" class="stack" novalidate @submit.prevent="send">
        <Field v-model="body" :label="internal ? 'Note interne (invisible du demandeur)' : 'Réponse au demandeur'" type="textarea" required :error="errors.body" />
        <div class="row between">
          <div class="row">
            <Switch v-model="internal" label="Note interne" />
            <label class="btn btn-o sm" style="cursor:pointer"><input ref="fileIn" type="file" multiple accept=".pdf,.jpg,.jpeg,.png" class="sr-only" @change="pick" /><Icon n="clip" :size="16" /> Pièces ({{ files.length }}/3)</label>
          </div>
          <Btn kind="p" type="submit" :loading="busy" :disabled="!body.trim() || (t.status === 'resolved' && !internal)">{{ internal ? 'Ajouter la note' : 'Envoyer' }}</Btn>
        </div>
        <div v-if="t.status === 'resolved' && !internal" class="small muted">Ticket résolu : rouvrez-le pour répondre.</div>
      </form>
    </section>
    <aside class="card stack">
      <div class="row"><Badge :s="t.status" /><Badge :s="t.priority" /></div>
      <dl class="dl"><dt>Demandeur</dt><dd>{{ t.requester }} ({{ t.requester_role }})</dd><dt>Partenaire</dt><dd>{{ t.company || '—' }}</dd>
        <dt>Livraison</dt><dd>{{ t.shipment?.reference || '—' }}</dd><dt>Attribué à</dt><dd>{{ t.assignee || '—' }}</dd></dl>
      <template v-if="can('tickets.assign')">
        <Field v-model="assignee" label="Attribuer à" :options="t.agents.map((a) => ({ value: a.id, label: a.name }))" />
        <Btn kind="o" :disabled="!assignee || assignee === t.assignee_id" :loading="busy" @click="action('assign')">Attribuer</Btn>
      </template>
      <Btn v-if="t.status !== 'resolved' && can('tickets.reply')" kind="g" :loading="busy" @click="action('resolve')">Marquer résolu</Btn>
      <Btn v-else-if="can('tickets.reply')" kind="o" :loading="busy" @click="action('reopen')">Rouvrir</Btn>
      <h3>Journal</h3>
      <ol class="timeline small"><li v-for="(j, i) in t.journal" :key="i">{{ j.action }} — {{ j.actor_label }} · {{ fmt.dt(j.created_at) }}</li></ol>
    </aside>
  </div>
</template>

<script setup>
import { ref, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { get, post, fmt } from '../api.js';
import { can, notify, Btn, Badge, Field, Switch, Icon, DataTable, useLoad, useAction } from '../ui.js';

const route = useRoute();
const assignee = ref('');
const { data: t, error, load } = useLoad(async () => { const x = (await get('/platform/tickets/' + route.params.id)).data; assignee.value = x.assignee_id || ''; return x; });
const body = ref(''), internal = ref(false), files = ref([]), fileIn = ref(null);
const { busy, errors, run } = useAction();
function pick(e) {
  const list = [...e.target.files];
  if (list.length > 3) return notify('3 pièces maximum.', true);
  if (list.some((f) => f.size > 5 * 1024 * 1024)) return notify('5 Mo maximum par pièce.', true);
  files.value = list;
}
async function send() {
  const fd = new FormData(); fd.append('body', body.value); fd.append('internal', internal.value ? '1' : '0'); files.value.forEach((f) => fd.append('files[]', f));
  try { t.value = (await run(() => post('/platform/tickets/' + t.value.id + '/messages', fd), { success: internal.value ? 'Note ajoutée.' : 'Réponse envoyée.', reload: load })).data; body.value = ''; files.value = []; if (fileIn.value) fileIn.value.value = ''; } catch {}
}
async function action(a) {
  try { t.value = (await run(() => post('/platform/tickets/' + t.value.id + '/actions', { action: a, assignee_id: assignee.value || null }), { success: 'Ticket mis à jour.' })).data; } catch {}
}
onMounted(load);
</script>
