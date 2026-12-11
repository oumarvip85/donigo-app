<template>
  <div v-if="error" class="card"><DataTable :error="error" @retry="load" /></div>
  <div v-else-if="!c" class="card"><div class="skel" style="height:220px"></div></div>
  <div v-else class="split">
    <form class="card stack" novalidate @submit.prevent="ask = true">
      <h2>Suspendre {{ c.trade_name }}</h2>
      <div v-if="c.status !== 'approved'" class="alert alert-info">Seul un partenaire actif peut être suspendu (état : {{ statusLabel(c.status) }}).</div>
      <template v-else>
        <Field v-model="f.reason" label="Motif" type="textarea" required help="10 caractères minimum. Conservé au journal." :error="errors.reason" />
        <fieldset class="stack" style="border:0;padding:0;margin:0">
          <legend style="font-weight:600">Date d'effet</legend>
          <label class="check"><input v-model="mode" type="radio" value="now" />Immédiate</label>
          <label class="check"><input v-model="mode" type="radio" value="later" />Programmée</label>
        </fieldset>
        <Field v-if="mode === 'later'" v-model="f.at" label="Date et heure d'effet (heure d'Abidjan, GMT)" type="datetime-local" required :error="errors.effective_at" />
        <Field v-model="f.duration_days" label="Durée (jours)" type="number" min="1" help="Laisser vide pour une durée indéterminée." :error="errors.duration_days" />
        <Field v-model="f.continuity_plan" label="Plan de continuité des livraisons en cours" type="textarea" required help="Ex. : missions actives terminées par la flotte, réaffectation, information des clients." :error="errors.continuity_plan" />
        <label class="check"><input v-model="f.notify" type="checkbox" />Informer le partenaire par e-mail (si l'envoi est configuré)</label>
        <div class="row"><Btn kind="r" type="submit" :disabled="f.reason.length < 10 || f.continuity_plan.length < 10 || (mode === 'later' && !f.at)">Suspendre…</Btn><Btn kind="o" :to="'/admin/partenaires/' + c.id">Annuler</Btn></div>
      </template>
    </form>
    <aside class="card stack">
      <h2>Impact</h2>
      <dl class="dl"><dt>Livreurs rattachés</dt><dd>{{ c.kpis.couriers }}</dd><dt>Livraisons (30 j)</dt><dd>{{ c.kpis.volume_30d }}</dd></dl>
      <p class="small muted">Pendant la suspension, le partenaire ne reçoit plus de nouvelles commandes. Les missions déjà engagées suivent le plan de continuité. Les fonds dus restent au registre.</p>
    </aside>
    <Confirm v-if="ask" title="Confirmer la suspension" confirm-label="Confirmer la suspension" :busy="busy" @close="ask = false" @confirm="suspend">
      <p>{{ mode === 'now' ? 'Effet immédiat' : 'Effet le ' + f.at.replace('T', ' à ') + ' GMT' }}{{ f.duration_days ? ', pour ' + f.duration_days + ' jours' : ', durée indéterminée' }}.</p>
      <p class="muted">Motif : {{ f.reason }}</p>
    </Confirm>
  </div>
</template>

<script setup>
import { ref, reactive, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { get, post } from '../api.js';
import { Btn, Field, Confirm, DataTable, statusLabel, useLoad, useAction } from '../ui.js';

const route = useRoute(), router = useRouter();
const { data: c, error, load } = useLoad(async () => (await get('/platform/partners/' + route.params.id)).data);
const f = reactive({ reason: '', at: '', duration_days: null, continuity_plan: '', notify: true });
const mode = ref('now'), ask = ref(false);
const { busy, errors, run } = useAction();
async function suspend() {
  // datetime-local saisi en heure d'Abidjan (GMT+0) → ISO UTC
  const eff = mode.value === 'now' ? new Date().toISOString() : f.at + ':00Z';
  try {
    await run(() => post('/platform/partners/' + c.value.id + '/suspend', { reason: f.reason, effective_at: eff, duration_days: f.duration_days || null, continuity_plan: f.continuity_plan, notify: f.notify, confirm: true, version: c.value.version }),
      { success: mode.value === 'now' ? 'Partenaire suspendu.' : 'Suspension programmée.', reload: load });
    router.push('/admin/partenaires/' + c.value.id);
  } catch { ask.value = false; }
}
onMounted(load);
</script>
