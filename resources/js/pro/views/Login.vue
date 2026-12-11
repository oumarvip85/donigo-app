<template>
  <div class="auth-split">
    <aside class="side" aria-hidden="true">
      <svg viewBox="0 0 320 200" width="320" style="opacity:.9;margin-bottom:24px"><g fill="none" stroke="#fff" stroke-width="2" stroke-opacity=".6"><path d="M30 160 C90 60 150 170 210 80 S290 60 300 40" stroke-dasharray="6 6" /><path d="M20 60 C80 100 140 20 200 120" stroke-dasharray="4 6" /></g><g fill="#fff"><circle cx="30" cy="160" r="7" /><circle cx="210" cy="80" r="7" /><circle cx="300" cy="40" r="7" /><circle cx="20" cy="60" r="5" /><circle cx="200" cy="120" r="5" /></g></svg>
      <h2 style="color:#fff;font-size:24px">Pilotez vos livraisons</h2>
      <p>Missions, livreurs, zones et encaissements de votre entreprise, au même endroit.</p>
    </aside>
    <div class="panel">
      <form class="auth-card" novalidate @submit.prevent="submit">
        <div class="brand" style="padding:0"><span class="logo" aria-hidden="true">{{ session.brand.charAt(0) }}</span>{{ session.brand }}</div>
        <h1 style="font-size:22px">Espace entreprises de livraison</h1>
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
          <label class="row" style="gap:8px"><input v-model="remember" type="checkbox" /> Rester connecté</label>
          <Btn kind="p" type="submit" :loading="busy">Se connecter</Btn>
          <Btn kind="t" @click="forgot = true">Mot de passe oublié</Btn>
          <p class="small muted" style="margin:8px 0 0">Votre entreprise n'est pas encore partenaire ?</p>
          <Btn kind="o" to="/pro/inscription">Déposer une candidature</Btn>
          <p class="small muted" style="margin:16px 0 0;text-align:center;line-height:1.8">Particulier ou petit commerçant&nbsp;? <a href="/expediteur/connexion" style="color:var(--primary-dark)">Espace expéditeurs</a><br>Livreur&nbsp;? <a href="/livreur/connexion" style="color:var(--primary-dark)">Espace livreurs</a></p>
        </template>
        <template v-else>
          <p class="muted">Votre compte a accès à plusieurs entreprises. Choisissez celle à ouvrir.</p>
          <div class="stack">
            <button v-for="c in companies" :key="c.id" type="button" class="pick" :disabled="busy" @click="choose(c.id)">
              <strong>{{ c.name }}</strong> <Badge :s="c.status" /><div class="small muted">{{ c.role }}</div>
            </button>
          </div>
          <Btn kind="t" @click="step = 'password'">Retour</Btn>
        </template>
      </form>
    </div>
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
import { post } from '../../admin/api.js';
import { session, Btn, Field, Icon, Modal, Badge, useAction } from '../../admin/ui.js';

const route = useRoute(), router = useRouter();
const step = ref('password'), email = ref(''), password = ref(''), remember = ref(false), show = ref(false), companies = ref([]);
const { busy, errors, run } = useAction();
const forgot = ref(false), forgotEmail = ref(''), forgotMsg = ref('');
const { busy: fBusy, errors: fErrors, run: fRun } = useAction();

function done(r) { session.user = r.user; session.perms = r.user.permissions; const to = route.query.r; router.replace(typeof to === 'string' && to.startsWith('/pro') && !to.startsWith('/pro/connexion') ? to : '/pro/vue-ensemble'); }
async function submit() {
  try {
    const r = await run(() => post('/auth/tenant/login', { email: email.value, password: password.value, remember: remember.value }, { allow401: true }));
    if (r.step === 'select') { companies.value = r.companies; step.value = 'select'; } else if (r.step === 'application') router.replace('/pro/candidature'); else done(r);
  } catch {}
}
async function choose(id) {
  try { done(await run(() => post('/auth/tenant/select', { company: id }))); } catch (e) { if (e.code === 'selection_expired') step.value = 'password'; }
}
async function sendForgot() { try { forgotMsg.value = (await fRun(() => post('/auth/password/forgot', { email: forgotEmail.value }))).message; } catch {} }
</script>
