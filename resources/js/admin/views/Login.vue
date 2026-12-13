<template>
  <div class="auth-page">
    <form class="auth-card" novalidate @submit.prevent="submit">
      <div class="brand" style="padding:0"><img class="brand-logo" src="/logo/donigo-horizontal-couleur.svg" :alt="session.brand" width="146" height="40" /></div>
      <h1 style="font-size:22px">Administration de la plateforme</h1>
      <div v-if="route.query.expired" class="alert alert-info">Votre session a expiré. Reconnectez-vous.</div>

      <template v-if="step === 'password'">
        <Field v-model="email" label="E-mail" type="email" autocomplete="username" required :error="errors.email" />
        <div class="field" :class="{ invalid: errors.password }">
          <label for="pw">Mot de passe <span aria-hidden="true" style="color:var(--error)">*</span></label>
          <div class="pw">
            <input id="pw" v-model="password" :type="show ? 'text' : 'password'" autocomplete="current-password" required />
            <button type="button" :aria-label="show ? 'Masquer le mot de passe' : 'Afficher le mot de passe'" :aria-pressed="show" @click="show = !show"><Icon n="eye" /></button>
          </div>
        </div>
        <Btn kind="p" type="submit" :loading="busy">Se connecter</Btn>
        <Btn kind="t" @click="forgot = true">Mot de passe oublié</Btn>
      </template>

      <template v-else-if="step === 'mfa_setup'">
        <div class="alert alert-info">Première connexion : la double authentification est obligatoire. Scannez ce code avec une application d'authentification (TOTP), puis saisissez le code à 6 chiffres.</div>
        <div class="qr" v-html="setup.qr_svg" role="img" aria-label="QR code d'enrôlement"></div>
        <div class="small muted">Saisie manuelle : <code style="word-break:break-all">{{ setup.secret }}</code></div>
        <Field v-model="code" label="Code de vérification" inputmode="numeric" autocomplete="one-time-code" required :error="errors.code" />
        <Btn kind="p" type="submit" :loading="busy">Vérifier et activer</Btn>
        <Btn kind="t" @click="reset">Recommencer</Btn>
      </template>

      <template v-else-if="step === 'mfa'">
        <p class="muted">Saisissez le code à 6 chiffres de votre application d'authentification, ou un code de secours.</p>
        <Field v-model="code" label="Code de vérification" inputmode="numeric" autocomplete="one-time-code" required :error="errors.code" />
        <Btn kind="p" type="submit" :loading="busy">Vérifier</Btn>
        <Btn kind="t" @click="reset">Recommencer</Btn>
      </template>

      <template v-else-if="step === 'codes'">
        <div class="alert alert-warn">Conservez ces codes de secours en lieu sûr. Ils ne seront plus affichés.</div>
        <div class="code-list">{{ '' }}<span v-for="c in codes" :key="c">{{ c }}</span></div>
        <Btn kind="p" @click="go">J'ai conservé mes codes, continuer</Btn>
      </template>
    </form>

    <Modal v-if="forgot" title="Mot de passe oublié" @close="forgot = false">
      <p class="muted">Indiquez l'adresse de votre compte. Si elle correspond à un compte autorisé, un lien de réinitialisation vous sera envoyé.</p>
      <Field v-model="forgotEmail" label="E-mail" type="email" required :error="fErrors.email" />
      <div v-if="forgotMsg" class="alert alert-success">{{ forgotMsg }}</div>
      <template #foot><Btn kind="o" @click="forgot = false">Annuler</Btn><Btn kind="p" :loading="fBusy" @click="sendForgot">Envoyer le lien</Btn></template>
    </Modal>
  </div>
</template>

<script setup>
import { ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { post } from '../api.js';
import { session, Btn, Field, Icon, Modal, useAction } from '../ui.js';

const route = useRoute();
const router = useRouter();
const step = ref('password');
const email = ref(''), password = ref(''), code = ref(''), show = ref(false);
const setup = ref({});
const codes = ref([]);
const { busy, errors, run } = useAction();
const forgot = ref(false), forgotEmail = ref(''), forgotMsg = ref('');
const { busy: fBusy, errors: fErrors, run: fRun } = useAction();

function reset() { step.value = 'password'; code.value = ''; password.value = ''; }
async function submit() {
  try {
    if (step.value === 'password') {
      const r = await run(() => post('/auth/platform/login', { email: email.value, password: password.value }, { allow401: true }));
      step.value = r.step; if (r.step === 'mfa_setup') setup.value = r;
    } else if (step.value === 'mfa' || step.value === 'mfa_setup') {
      const r = await run(() => post('/auth/platform/mfa', { code: code.value }));
      session.user = r.user; session.perms = r.user.permissions;
      if (r.recovery_codes) { codes.value = r.recovery_codes; step.value = 'codes'; } else go();
    }
  } catch (e) { if (e.code === 'mfa_expired') reset(); }
}
function go() { const r = route.query.r; router.replace(typeof r === 'string' && r.startsWith('/admin') && !r.startsWith('/admin/connexion') ? r : '/admin/vue-ensemble'); }
async function sendForgot() {
  try { const r = await fRun(() => post('/auth/password/forgot', { email: forgotEmail.value })); forgotMsg.value = r.message; } catch {}
}
</script>
