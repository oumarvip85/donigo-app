<template>
  <div class="auth-page">
    <form class="auth-card" novalidate @submit.prevent="reset">
      <div class="brand" style="padding:0"><img class="brand-logo" src="/logo/donigo-horizontal-couleur.svg" :alt="session.brand" width="146" height="40" /></div>
      <h1 style="font-size:22px">Nouveau mot de passe</h1>
      <div v-if="msg" class="stack"><div class="alert alert-success">{{ msg }}</div><a class="btn btn-p" href="/pro/connexion">Gestion logistique</a><a class="btn btn-o" href="/admin/connexion">Administration plateforme</a></div>
      <template v-else>
        <Field v-model="f.email" label="E-mail" type="email" required autocomplete="username" :error="errors.email" />
        <Field v-model="f.password" label="Nouveau mot de passe" type="password" required autocomplete="new-password" help="12 caractères minimum, majuscules, minuscules et chiffres." :error="errors.password" />
        <Field v-model="f.password_confirmation" label="Confirmer" type="password" required autocomplete="new-password" />
        <Btn kind="p" type="submit" :loading="busy">Enregistrer</Btn>
      </template>
    </form>
  </div>
</template>

<script setup>
import { ref, reactive } from 'vue';
import { useRoute } from 'vue-router';
import { post } from '../api.js';
import { session, Btn, Field, useAction } from '../ui.js';

const route = useRoute();
const f = reactive({ email: route.query.email || '', password: '', password_confirmation: '' });
const msg = ref('');
const { busy, errors, run } = useAction();
async function reset() { try { msg.value = (await run(() => post('/auth/password/reset', { ...f, token: route.params.token }))).message; } catch {} }
</script>
