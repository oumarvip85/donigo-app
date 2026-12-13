<template>
  <div class="auth-page">
    <form class="auth-card" novalidate @submit.prevent="submit">
      <div class="brand" style="padding:0"><img class="brand-logo" src="/logo/donigo-horizontal-couleur.svg" :alt="session.brand" width="146" height="40" /></div>
      <h1 style="font-size:22px">Installation : compte propriétaire</h1>
      <div v-if="done" class="stack"><div class="alert alert-success">Compte propriétaire créé. Connectez-vous : la double authentification sera configurée à la première connexion.</div><a class="btn btn-p" href="/admin/connexion">Se connecter</a></div>
      <template v-else>
        <p class="muted small" style="margin:0">Utilisable une seule fois, tant qu'aucun propriétaire n'existe. Le jeton d'installation est défini sur le serveur.</p>
        <Field v-model="token" label="Jeton d'installation" type="password" required autocomplete="off" />
        <Field v-model="f.name" label="Nom complet" required autocomplete="name" :error="errors.name" />
        <Field v-model="f.email" label="E-mail" type="email" required autocomplete="username" :error="errors.email" />
        <Field v-model="f.password" label="Mot de passe" type="password" required autocomplete="new-password" help="12 caractères minimum, majuscules, minuscules et chiffres." :error="errors.password" />
        <Field v-model="confirm" label="Confirmer le mot de passe" type="password" required autocomplete="new-password" :error="mismatch ? 'Les mots de passe diffèrent.' : ''" />
        <Btn kind="p" type="submit" :loading="busy" :disabled="!token || mismatch">Créer le compte</Btn>
      </template>
    </form>
  </div>
</template>

<script setup>
import { ref, reactive, computed } from 'vue';
import { api } from '../api.js';
import { session, Btn, Field, useAction } from '../ui.js';

const token = ref(''), confirm = ref(''), done = ref(false);
const f = reactive({ name: '', email: '', password: '' });
const mismatch = computed(() => confirm.value !== '' && confirm.value !== f.password);
const { busy, errors, run } = useAction();
async function submit() { try { await run(() => api('POST', '/setup/owner', f, { headers: { 'X-Setup-Token': token.value } })); done.value = true; } catch {} }
</script>
