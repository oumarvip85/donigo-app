<template>
  <div v-if="loadErr" class="card empty" role="alert"><p>{{ loadErr }}</p></div>
  <form v-else-if="f" class="stack" novalidate @submit.prevent="save">
    <div v-if="id && status" class="row"><span class="muted">État de la relation :</span><Badge :s="status" /><span v-if="draftV" class="badge b-warn">Conditions v{{ draftV }} en brouillon</span></div>
    <section class="card"><h2>Organisation</h2>
      <div class="grid g3">
        <Field v-model="f.name" label="Raison sociale" required :error="errors.name" />
        <Field v-model="f.activity" label="Secteur d'activité" :error="errors.activity" />
        <Field v-model="f.registration_number" label="N° RCCM / identifiant" :error="errors.registration_number" />
        <Field v-model="f.city" label="Ville" required :error="errors.city" />
        <Field v-model="f.address" label="Adresse" class="span2" :error="errors.address" />
      </div>
    </section>
    <section class="card"><h2>Contact</h2>
      <div class="grid g3">
        <Field v-model="f.contact_name" label="Nom du contact" required :error="errors.contact_name" />
        <Field v-model="f.contact_email" label="E-mail" type="email" required :error="errors.contact_email" />
        <Field v-model="f.contact_phone" label="Téléphone" placeholder="+225XXXXXXXXXX" required :error="errors.contact_phone" />
      </div>
    </section>
    <section class="card stack"><h2 style="margin:0">Conditions commerciales (nouvelle version soumise à approbation)</h2>
      <div class="grid g3">
        <Field v-model="f.billing_mode" label="Mode de facturation" :options="[{ value: 'prepaid', label: 'Prépayé' }, { value: 'invoice', label: 'Sur facture' }]" required :error="errors.billing_mode" />
        <Field v-model="f.credit_limit_xof" label="Plafond de crédit (F CFA)" type="number" min="0" :disabled="f.billing_mode !== 'invoice'" :error="errors.credit_limit_xof" help="Uniquement sur facture ; activé seulement après approbation." />
        <Field v-model="f.payout_frequency" label="Fréquence de reversement COD" :options="[{ value: 'weekly', label: 'Hebdomadaire' }, { value: 'biweekly', label: 'Bimensuelle' }, { value: 'monthly', label: 'Mensuelle' }]" placeholder="Non définie" />
      </div>
      <fieldset class="row" style="border:0;padding:0"><legend class="small" style="font-weight:600">Services autorisés (aucun = tous)</legend>
        <label v-for="(l, k) in SVC" :key="k" class="row" style="gap:6px"><input v-model="f.services" type="checkbox" :value="k" /> {{ l }}</label></fieldset>
      <Switch v-model="f.cod_enabled" label="Encaissement à la livraison (COD) activé" />
      <div v-if="f.cod_enabled" class="grid g3">
        <Field v-model="f.cod_limit_xof" label="Plafond COD par envoi (F CFA)" type="number" min="0" :error="errors.cod_limit_xof" />
        <Field v-model="f.cod_fee_bps" label="Frais COD (points de base, 100 = 1 %)" type="number" min="0" max="5000" :error="errors.cod_fee_bps" />
      </div>
      <Field v-model="docs" label="Pièces exigées (séparées par des virgules)" placeholder="RCCM, pièce du gérant" />
    </section>
    <div class="row"><Btn kind="o" :to="id ? '/pro/commercants/' + id : '/pro/commercants'">Annuler</Btn><Btn kind="p" type="submit" :loading="busy">Enregistrer</Btn></div>
  </form>
  <div v-else class="skel" style="height:300px"></div>
</template>

<script setup>
import { ref, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { get, post, put } from '../../admin/api.js';
import { Btn, Badge, Field, Switch, useAction } from '../../admin/ui.js';

const route = useRoute(), router = useRouter();
const id = route.params.id;
const SVC = { planned: 'Planifiée', standard: 'Standard', express: 'Express' };
const f = ref(null), docs = ref(''), status = ref(''), draftV = ref(null), loadErr = ref('');
const { busy, errors, run } = useAction();
const blank = { name: '', activity: '', registration_number: '', city: 'Abidjan', address: '', contact_name: '', contact_email: '', contact_phone: '', billing_mode: 'prepaid', credit_limit_xof: 0, payout_frequency: '', services: [], cod_enabled: false, cod_limit_xof: 0, cod_fee_bps: 0 };
async function save() {
  const body = { ...f.value, payout_frequency: f.value.payout_frequency || null, credit_limit_xof: f.value.credit_limit_xof || 0, cod_limit_xof: f.value.cod_limit_xof || 0, cod_fee_bps: f.value.cod_fee_bps || 0, required_documents: docs.value.split(',').map((x) => x.trim()).filter(Boolean) };
  try { const r = await run(() => (id ? put('/tenant/merchants/' + id, body) : post('/tenant/merchants', body)), { success: 'Dossier enregistré.' }); router.push('/pro/commercants/' + r.data.id); } catch {}
}
onMounted(async () => {
  if (!id) { f.value = { ...blank }; return; }
  try {
    const m = (await get('/tenant/merchants/' + id)).data, t = m.draft_terms || m.current_terms || {};
    status.value = m.status; draftV.value = m.draft_terms?.version || null;
    f.value = { ...blank, ...Object.fromEntries(Object.entries(m.merchant).filter(([k]) => k in blank)), ...Object.fromEntries(Object.entries(t).filter(([k]) => k in blank)), services: t.services || [], payout_frequency: t.payout_frequency || '' };
    docs.value = (t.required_documents || []).join(', ');
  } catch (e) { loadErr.value = e.message; }
});
</script>
