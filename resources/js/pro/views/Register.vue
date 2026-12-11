<template>
  <div class="auth-split">
    <aside class="side" aria-hidden="true">
      <h2 style="color:#fff;font-size:24px">Rejoignez le réseau</h2>
      <p>1. Créez votre compte et votre dossier.</p>
      <p>2. Vérifiez votre e-mail puis déposez vos pièces dans votre espace privé.</p>
      <p>3. Après examen et approbation, vous accédez à la gestion de vos livraisons.</p>
    </aside>
    <div class="panel">
      <form class="auth-card" style="max-width:560px" novalidate @submit.prevent="submit">
        <div class="brand" style="padding:0"><span class="logo" aria-hidden="true">{{ session.brand.charAt(0) }}</span>{{ session.brand }}</div>
        <h1 style="font-size:22px">Candidature entreprise de livraison</h1>
        <p class="muted small">Les pièces justificatives (RCCM, pièce d'identité) se déposent ensuite dans votre espace privé, après vérification de votre e-mail.</p>
        <fieldset class="stack" style="border:0;padding:0;margin:0;min-width:0">
          <legend style="padding:0;margin-bottom:4px"><strong>Entreprise</strong></legend>
          <Field v-model="f.trade_name" label="Nom commercial" required :error="errors.trade_name" />
          <Field v-model="f.legal_name" label="Raison sociale" required :error="errors.legal_name" />
          <div class="grid2">
            <Field v-model="f.registration_number" label="N° RCCM" :error="errors.registration_number" />
            <Field v-model="f.tax_id" label="N° compte contribuable" :error="errors.tax_id" />
          </div>
          <Field v-model="f.city" label="Ville" required :error="errors.city" />
          <Field v-model="zones" label="Zones desservies" help="Séparées par des virgules (ex. Cocody, Plateau)" :error="errors.zones" />
        </fieldset>
        <fieldset class="stack" style="border:0;padding:0;margin:0;min-width:0">
          <legend style="padding:0;margin-bottom:4px"><strong>Responsable du compte</strong></legend>
          <Field v-model="f.name" label="Nom et prénom" autocomplete="name" required :error="errors.name" />
          <Field v-model="f.email" label="E-mail professionnel" type="email" autocomplete="email" required :error="errors.email" />
          <Field v-model="f.contact_phone" label="Téléphone" type="tel" autocomplete="tel" placeholder="+225 07 00 00 00 00" required :error="errors.contact_phone" />
          <Field v-model="f.password" label="Mot de passe" type="password" autocomplete="new-password" help="12 caractères minimum, avec majuscule, minuscule et chiffre." required :error="errors.password" />
          <Field v-model="f.password_confirmation" label="Confirmer le mot de passe" type="password" autocomplete="new-password" required />
        </fieldset>
        <label style="display:flex;gap:10px;align-items:flex-start;cursor:pointer"><input v-model="f.accept_terms" type="checkbox" style="margin-top:3px;flex:none" /><span>J'accepte les conditions d'utilisation et le traitement de mes données pour l'examen de ma candidature.</span></label>
        <div v-if="errors.accept_terms" class="err" role="alert">{{ errors.accept_terms[0] }}</div>
        <Btn kind="p" type="submit" :loading="busy">Créer mon compte et mon dossier</Btn>
        <Btn kind="t" to="/pro/connexion">Déjà inscrit ? Se connecter</Btn>
        <p class="small muted" style="margin:16px 0 0;text-align:center;line-height:1.8">Particulier ou petit commerçant&nbsp;? <a href="/expediteur/connexion" style="color:var(--primary-dark)">Espace expéditeurs</a><br>Livreur&nbsp;? <a href="/livreur/connexion" style="color:var(--primary-dark)">Espace livreurs</a></p>
      </form>
    </div>
  </div>
</template>

<script setup>
import { reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { post } from '../../admin/api.js';
import { session, Btn, Field, useAction } from '../../admin/ui.js';

const router = useRouter();
const f = reactive({ trade_name: '', legal_name: '', registration_number: '', tax_id: '', city: '', name: '', email: '', contact_phone: '+225 ', password: '', password_confirmation: '', accept_terms: false });
const zones = ref('');
const { busy, errors, run } = useAction();
async function submit() {
  const body = { ...f, zones: zones.value.split(',').map((s) => s.trim()).filter(Boolean) };
  for (const k of ['registration_number', 'tax_id']) if (!body[k]) delete body[k];
  try { await run(() => post('/auth/partner/register', body)); router.replace('/pro/candidature'); } catch {}
}
</script>
