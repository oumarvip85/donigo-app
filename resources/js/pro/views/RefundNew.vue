<template>
  <section class="card stack">
    <div class="row" style="align-items:end"><Field v-model="ref_" label="Référence de la commande" placeholder="LIV-…" /><Btn kind="o" :loading="lBusy" @click="loadCtx">Rechercher</Btn></div>
    <div v-if="ctxErr" class="alert alert-error">{{ ctxErr }}</div>
  </section>
  <template v-if="ctx">
    <div class="split">
      <section class="card stack">
        <h2 style="margin:0">Demande de remboursement</h2>
        <Field v-model="f.reason" label="Motif" :options="opts(REASONS)" required :error="errors.reason" />
        <Field v-model="f.amount_xof" label="Montant (F CFA)" type="number" min="1" :max="ctx.refundable_xof" required :error="errors.amount_xof" :help="'Plafond : ' + fmt.xof(ctx.refundable_xof) + ' (payé moins remboursements déjà demandés ou versés)'" />
        <Field v-model="f.method" label="Moyen de retour" :options="opts(METHODS)" required :error="errors.method" />
        <Field v-model="f.note" label="Justification" type="textarea" :error="errors.note" />
        <div class="row"><Btn kind="o" to="/pro/remboursements">Annuler</Btn><Btn kind="p" :disabled="ctx.refundable_xof < 1" @click="confirm = true">Soumettre</Btn></div>
      </section>
      <section class="card stack">
        <h2 style="margin:0">Commande et paiement initial</h2>
        <dl class="dl" style="grid-template-columns:120px 1fr"><dt>Commande</dt><dd><RouterLink :to="'/pro/missions/' + ctx.id">{{ ctx.reference }}</RouterLink></dd><dt>Client</dt><dd>{{ ctx.sender }}</dd><dt>Statut</dt><dd><Badge :s="ctx.status" :label="ctx.status_label" /></dd>
          <dt>Prix</dt><dd>{{ fmt.xof(ctx.price_xof) }}</dd><dt>Paiement</dt><dd>{{ ctx.payment_status || '—' }}</dd><dt>Payé</dt><dd>{{ fmt.xof(ctx.paid_xof) }}</dd><dt>Remboursable</dt><dd><strong>{{ fmt.xof(ctx.refundable_xof) }}</strong></dd>
          <template v-if="ctx.claim"><dt>Réclamation</dt><dd>{{ ctx.claim.reference }} · {{ ctx.claim.status }} · approuvé {{ fmt.xof(ctx.claim.amount_approved_xof) }}</dd></template></dl>
        <div v-if="ctx.refundable_xof < 1" class="alert alert-warn">Aucun montant remboursable sur cette commande.</div>
      </section>
    </div>
    <Confirm v-if="confirm" title="Soumettre la demande" :danger="false" :busy="busy" @close="confirm = false" @confirm="submit">
      <p>{{ fmt.xof(f.amount_xof) }} pour {{ ctx.reference }} — {{ REASONS[f.reason] }}, par {{ METHODS[f.method] }}.</p>
      <p class="small muted">La demande devra être approuvée par une autre personne, puis confirmée avec la référence du fournisseur et une preuve.</p>
    </Confirm>
  </template>
</template>

<script setup>
import { ref, reactive, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { get, post, fmt, qs } from '../../admin/api.js';
import { Btn, Badge, Field, Confirm, useAction } from '../../admin/ui.js';
import { REASONS, METHODS, opts } from '../refund.js';

const route = useRoute(), router = useRouter();
const ref_ = ref(route.query.mission || ''), ctx = ref(null), ctxErr = ref(''), confirm = ref(false);
const f = reactive({ reason: route.query.claim ? 'claim' : '', amount_xof: null, method: 'original_method', note: '' });
const { busy, errors, run } = useAction();
const { busy: lBusy, run: lRun } = useAction();
async function loadCtx() {
  ctxErr.value = ''; ctx.value = null;
  try { ctx.value = (await lRun(() => get('/tenant/refunds/context' + qs({ shipment: ref_.value.trim(), claim: route.query.claim })))).data; if (ctx.value.claim?.amount_approved_xof) f.amount_xof = Math.min(ctx.value.claim.amount_approved_xof, ctx.value.refundable_xof); } catch (e) { ctxErr.value = e.status === 404 ? 'Commande introuvable dans votre entreprise.' : e.message; }
}
async function submit() {
  try { const r = await run(() => post('/tenant/refunds', { shipment: ctx.value.id, claim: ctx.value.claim?.id || null, ...f, note: f.note || null }), { success: 'Demande créée.' }); router.push('/pro/remboursements/' + r.data.id); } catch { confirm.value = false; }
}
onMounted(() => { if (ref_.value) loadCtx(); });
</script>
