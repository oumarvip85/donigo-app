<template>
  <div v-if="error" class="card"><DataTable :error="error" @retry="load" /></div>
  <div v-else-if="!c" class="card"><div class="skel" style="height:220px"></div></div>
  <div v-else class="split">
    <div class="stack">
      <section class="card">
        <h2>{{ c.trade_name }} <Badge :s="c.status" /></h2>
        <dl class="dl">
          <dt>Raison sociale</dt><dd>{{ c.legal_name }}</dd><dt>RCCM</dt><dd>{{ c.registration_number || '—' }}</dd><dt>Ville</dt><dd>{{ c.city }}</dd>
          <dt>Zones</dt><dd>{{ c.zones.join(', ') || '—' }}</dd><dt>Responsable</dt><dd>{{ c.contact_name }} · {{ c.contact_email }} · {{ c.contact_phone }}</dd>
          <dt>Offre</dt><dd><template v-if="c.plan_version">{{ c.plan_version.name + ' (v' + c.plan_version.version + ')' }}</template><template v-else>Aucune — <RouterLink :to="'/admin/partenaires/' + c.id + '/dossier'">choisir l'offre dans le dossier</RouterLink></template></dd>
          <dt>Soumis le</dt><dd>{{ fmt.dt(c.submitted_at) }}</dd>
        </dl>
      </section>
      <section class="card stack">
        <h2>Pièces</h2>
        <div v-if="c.documents === null" class="alert alert-warn">Votre rôle ne permet pas de consulter les pièces.</div>
        <template v-else>
          <div v-for="(t, k) in c.document_types" :key="k" class="row between">
            <span>{{ t.label }} <span v-if="t.required" class="badge b-warn">Obligatoire</span></span>
            <span v-if="c.documents.filter((d) => d.type === k).length"><a v-for="d in c.documents.filter((d) => d.type === k)" :key="d.id" :href="'/api/v1/platform/partners/' + c.id + '/documents/' + d.id" target="_blank" rel="noopener" style="margin-left:8px">{{ d.name }}</a></span>
            <span v-else class="muted">Absente</span>
          </div>
        </template>
        <div v-if="c.missing.length" class="alert alert-warn">Manquant : {{ c.missing.join(', ') }}.</div>
      </section>
      <section class="card">
        <h2>Historique</h2>
        <ol class="timeline"><li v-for="(d, n) in c.decisions" :key="n"><strong>{{ d.decision }}</strong> — {{ d.actor }} · <span class="muted">{{ fmt.dt(d.at) }}</span><div v-if="d.reason" class="small">{{ d.reason }}</div></li></ol>
      </section>
    </div>
    <aside class="card stack" style="position:sticky;top:90px">
      <h2>Contrôles et décision</h2>
      <div v-if="c.status !== 'pending'" class="alert alert-info">Ce dossier n'est pas en attente de décision (état : {{ statusLabel(c.status) }}).</div>
      <template v-else>
        <fieldset class="stack" style="border:0;padding:0;margin:0">
          <legend class="sr-only">Checklist</legend>
          <label v-for="(l, k) in c.checklist_items" :key="k" class="check"><input v-model="check[k]" type="checkbox" />{{ l }}</label>
        </fieldset>
        <Field v-model="reason" label="Motif / commentaire" type="textarea" help="Obligatoire pour une demande de compléments ou un refus. Visible par le partenaire." :error="errors.reason" />
        <Btn kind="g" :loading="busy && act === 'approve'" :disabled="!allChecked || c.missing.length > 0 || !c.plan_version" @click="decide('approve')">Approuver</Btn>
        <div v-if="!allChecked || c.missing.length || !c.plan_version" class="small muted" style="margin:0">
          <p style="margin:0 0 4px">Pour approuver, il manque :</p>
          <ul style="margin:0;padding-left:18px">
            <li v-for="k in unchecked" :key="k">contrôle « {{ k }} » à cocher</li>
            <li v-if="c.missing.length">dossier incomplet : {{ c.missing.join(', ') }}</li>
            <li v-if="!c.plan_version">une offre : <RouterLink :to="'/admin/partenaires/' + c.id + '/dossier'">la choisir dans le dossier</RouterLink></li>
          </ul>
        </div>
        <Btn kind="o" :loading="busy && act === 'needs_info'" :disabled="reason.trim().length < 5" @click="decide('needs_info')">Demander des compléments</Btn>
        <Btn kind="r" :disabled="reason.trim().length < 5" @click="rejecting = true">Refuser</Btn>
      </template>
    </aside>
    <Confirm v-if="rejecting" title="Refuser définitivement ce dossier ?" confirm-label="Refuser" :busy="busy" @close="rejecting = false" @confirm="decide('reject')">
      <p>Le refus est définitif. Motif communiqué : « {{ reason }} »</p>
    </Confirm>
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { get, post, fmt } from '../api.js';
import { Btn, Badge, Field, Confirm, DataTable, statusLabel, useLoad, useAction } from '../ui.js';

const route = useRoute(), router = useRouter();
const check = reactive({}), reason = ref(''), act = ref(''), rejecting = ref(false);
const { data: c, error, load } = useLoad(async () => {
  const d = (await get('/platform/partners/' + route.params.id)).data;
  Object.keys(d.checklist_items).forEach((k) => (check[k] = !!d.checklist[k]));
  return d;
});
const allChecked = computed(() => c.value && Object.keys(c.value.checklist_items).every((k) => check[k]));
const unchecked = computed(() => (c.value ? Object.entries(c.value.checklist_items).filter(([k]) => !check[k]).map(([, l]) => l) : []));
const { busy, errors, run } = useAction();
const MSG = { approve: 'Partenaire approuvé. Invitez maintenant son responsable.', needs_info: 'Compléments demandés.', reject: 'Dossier refusé.' };
async function decide(d) {
  act.value = d;
  try {
    await run(() => post('/platform/partners/' + c.value.id + '/decision', { decision: d, reason: reason.value || null, checklist: { ...check }, version: c.value.version }), { success: MSG[d], reload: load });
    router.push('/admin/partenaires/' + c.value.id);
  } catch {} finally { rejecting.value = false; }
}
onMounted(load);
</script>
