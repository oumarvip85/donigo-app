<template>
  <div v-if="error" class="card empty" role="alert"><p>{{ error }}</p><Btn kind="o" @click="load">Réessayer</Btn></div>
  <div v-else-if="!d" class="skel" style="height:300px"></div>
  <div v-else class="split" style="grid-template-columns:minmax(280px,1fr) minmax(0,2fr)">
    <section class="card stack">
      <div class="row between"><h2 style="margin:0">{{ d.mission.reference }}</h2><Badge :s="d.mission.status" :label="d.mission.status_label" /></div>
      <dl class="dl" style="grid-template-columns:110px 1fr"><dt>Collecte</dt><dd>{{ d.mission.origin_label }}</dd><dt>Destination</dt><dd>{{ d.mission.destination_label }}</dd>
        <dt>Service</dt><dd>{{ d.mission.service || '—' }}</dd><dt>Poids</dt><dd>{{ d.mission.weight_g ? (d.mission.weight_g / 1000).toLocaleString('fr-FR') + ' kg' : '—' }}</dd>
        <dt>Échéance</dt><dd>{{ fmt.dt(d.mission.due_at) }}</dd><dt>Livreur actuel</dt><dd>{{ d.mission.courier || 'Aucun' }}</dd></dl>
      <div v-if="!d.assignable" class="alert alert-warn">Cette mission n'est plus attribuable dans son état actuel.</div>
      <p class="small muted">Distances calculées à vol d'oiseau depuis la dernière position GPS (itinéraire routier : fournisseur cartographique BLOQUÉ).</p>
    </section>
    <section class="card stack">
      <div class="filters">
        <Field v-model="f.vehicle" label="Véhicule" :options="vehicles" placeholder="Tous" />
        <Field v-model="f.zone" label="Zone" :options="zones" placeholder="Toutes" />
        <Field v-model="f.only" label="Afficher" :options="[{ value: 'eligible', label: 'Éligibles uniquement' }, { value: 'all', label: 'Tous' }]" />
      </div>
      <div v-if="!eligible.length" class="alert alert-warn row between"><span>Aucun livreur disponible et éligible pour le moment.</span><Btn kind="o" sm @click="load">Actualiser</Btn></div>
      <div class="list-scroll">
        <button v-for="c in shown" :key="c.id" type="button" class="pick" :aria-pressed="sel?.id === c.id" :disabled="!c.eligible || !d.assignable" @click="sel = c">
          <div class="row between"><strong>{{ c.name }}</strong><span :class="['badge', c.eligible ? 'b-success' : 'b-muted']">{{ c.eligible ? 'Éligible' : 'Non éligible' }}</span></div>
          <div class="small">{{ VEH[c.vehicle] || '—' }} · zone {{ c.zone || '—' }} · charge {{ c.load }} · note {{ c.rating ?? '—' }} · {{ c.missions ?? 0 }} missions</div>
          <div class="small muted">{{ c.distance_m !== null ? (c.distance_m / 1000).toLocaleString('fr-FR', { maximumFractionDigits: 1 }) + ' km' : 'Distance inconnue' }} · {{ c.gps_stale ? 'GPS obsolète' : 'GPS récent' }}{{ c.last_seen ? ' (' + fmt.dt(c.last_seen) + ')' : '' }}</div>
          <div v-if="c.reasons?.length" class="small" style="color:var(--error)">{{ c.reasons.join(' · ') }}</div>
        </button>
      </div>
      <Field v-if="d.mission.courier" v-model="reason" label="Motif de réattribution" type="textarea" required :error="errors.reason" />
      <div class="row"><Btn kind="o" :to="'/pro/missions/' + route.params.id">Annuler</Btn><Btn kind="p" :disabled="!sel || !d.assignable" @click="confirm = true">Attribuer ce livreur</Btn></div>
    </section>
    <Confirm v-if="confirm" title="Confirmer l'attribution" :danger="false" confirm-label="Attribuer" :busy="busy" @close="confirm = false" @confirm="assign">
      <p>Mission <strong>{{ d.mission.reference }}</strong> → <strong>{{ sel.name }}</strong> ({{ VEH[sel.vehicle] || '—' }}).</p>
      <p v-if="d.mission.courier" class="small">Remplace {{ d.mission.courier }}. Motif : {{ reason || '—' }}</p>
      <p class="small muted">Le livreur est notifié. Si un autre répartiteur attribue la mission avant vous, l'opération est refusée et la liste rechargée.</p>
    </Confirm>
  </div>
</template>

<script setup>
import { ref, reactive, computed, watch, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { get, post, fmt, qs } from '../../admin/api.js';
import { Btn, Badge, Field, Confirm, useAction } from '../../admin/ui.js';

const route = useRoute(), router = useRouter();
const VEH = { foot: 'À pied', bike: 'Vélo', moto: 'Moto', car: 'Voiture', van: 'Camionnette' };
const vehicles = Object.entries(VEH).map(([value, label]) => ({ value, label }));
const f = reactive({ vehicle: '', zone: '', only: 'eligible' });
const d = ref(null), error = ref(''), sel = ref(null), confirm = ref(false), reason = ref('');
const { busy, errors, run } = useAction();
async function load() {
  error.value = ''; sel.value = null;
  try { d.value = await get('/tenant/missions/' + route.params.id + '/candidates' + qs({ vehicle: f.vehicle, zone: f.zone })); } catch (e) { if (e.status !== 401) error.value = e.status === 403 ? 'Accès refusé.' : e.message; }
}
watch(() => [f.vehicle, f.zone], load);
const eligible = computed(() => (d.value?.data || []).filter((c) => c.eligible));
const shown = computed(() => (f.only === 'eligible' ? eligible.value : d.value?.data || []));
const zones = computed(() => [...new Set((d.value?.data || []).map((c) => c.zone).filter(Boolean))].map((z) => ({ value: z, label: z })));
async function assign() {
  try {
    await run(() => post('/tenant/missions/' + route.params.id + '/assign', { courier: sel.value.id, version: d.value.mission.version, reason: reason.value || null }), { success: 'Livreur attribué.' });
    router.push('/pro/missions/' + route.params.id);
  } catch { confirm.value = false; load(); }
}
onMounted(load);
</script>
