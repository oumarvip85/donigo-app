<template>
  <div class="auth-page">
    <form class="auth-card" novalidate @submit.prevent="accept">
      <div class="brand" style="padding:0"><img class="brand-logo" src="/logo/donigo-horizontal-couleur.svg" :alt="session.brand" width="146" height="40" /></div>
      <h1 style="font-size:22px">Invitation</h1>
      <div v-if="loading" class="skel" style="height:80px"></div>
      <div v-else-if="err" class="alert alert-error" role="alert">{{ err }}</div>
      <div v-else-if="done" class="stack">
        <div class="alert alert-success">Compte activé.</div>
        <a v-if="done === 'platform'" class="btn btn-p" href="/admin/connexion">Se connecter à l'administration</a>
        <a v-else-if="done === 'tenant'" class="btn btn-p" href="/pro/connexion">Se connecter à la gestion logistique</a>
        <p v-else class="muted">Compte livreur créé. Installez l'application Donigo Livreur sur votre téléphone (<a href="/#applications">téléchargement</a>) puis connectez-vous avec cet e-mail et ce mot de passe.</p>
      </div>
      <template v-else>
        <p class="muted">Vous êtes invité(e) en tant que <strong>{{ inv.role }}</strong> ({{ inv.email }}). Lien valable jusqu'au {{ fmt.dt(inv.expires_at) }}.</p>
        <Field v-model="f.name" label="Nom complet" required autocomplete="name" :error="errors.name" />
        <Field v-model="f.password" label="Mot de passe" type="password" required autocomplete="new-password" help="12 caractères minimum, majuscules, minuscules et chiffres." :error="errors.password" />
        <Field v-model="f.password_confirmation" label="Confirmer le mot de passe" type="password" required autocomplete="new-password" />
        <Btn kind="p" type="submit" :loading="busy">Activer mon compte</Btn>
      </template>
    </form>
  </div>
</template>

<script setup>
import { ref, reactive, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { get, post, fmt } from '../api.js';
import { session, Btn, Field, useAction } from '../ui.js';

const route = useRoute();
const loading = ref(true), err = ref(''), inv = ref(null), done = ref('');
const f = reactive({ name: '', password: '', password_confirmation: '' });
const { busy, errors, run } = useAction();
async function accept() { try { const r = await run(() => post('/invitations/' + route.params.token + '/accept', f)); done.value = r.scope; } catch (e) { if (e.status === 410) err.value = e.message; } }
onMounted(async () => { try { inv.value = await get('/invitations/' + route.params.token); } catch (e) { err.value = e.message; } finally { loading.value = false; } });
</script>
