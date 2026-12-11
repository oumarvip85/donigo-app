<template>
  <div v-if="error" class="card"><DataTable :error="error" @retry="load" /></div>
  <div v-else-if="!s" class="card"><div class="skel" style="height:240px"></div></div>
  <template v-else>
    <Tabs v-model="tab" label="Sections" :tabs="TABS" />
    <fieldset :disabled="!can('settings.update')" style="border:0;padding:0;margin:0" class="stack">
      <section v-if="tab === 'identity'" class="card stack">
        <h2>Identité</h2>
        <div class="row"><img v-if="s.identity.value.logo_url" :src="s.identity.value.logo_url + '?v=' + s.identity.version" alt="Logo actuel" style="height:48px;border-radius:8px" />
          <label v-if="can('settings.update')" class="btn btn-o sm" style="cursor:pointer"><input type="file" accept="image/png,image/jpeg" class="sr-only" @change="logo" />Changer le logo (PNG/JPG, 1 Mo)</label></div>
        <div class="grid g3">
          <Field v-model="v.identity.brand_name" label="Nom de la marque" required :error="errors.brand_name" />
          <Field v-model="v.identity.support_email" label="E-mail d'assistance" type="email" :error="errors.support_email" />
          <Field v-model="v.identity.support_phone" label="Téléphone d'assistance" placeholder="+2250700000000" :error="errors.support_phone" />
        </div>
        <div><Btn kind="p" :loading="busy" @click="save('identity')">Enregistrer</Btn></div>
      </section>
      <section v-if="tab === 'localization'" class="card stack">
        <h2>Localisation</h2>
        <p class="muted small" style="margin:0">Langue français (Côte d'Ivoire), devise F CFA (XOF, sans décimales), fuseau Africa/Abidjan (GMT), indicatif +225 : fixés pour cette version.</p>
        <Field v-model="citiesText" label="Villes desservies" type="textarea" :rows="3" help="Une par ligne." :error="errors.cities" />
        <div><Btn kind="p" :loading="busy" @click="save('localization')">Enregistrer</Btn></div>
      </section>
      <section v-if="tab === 'finance'" class="card stack">
        <h2>Finance</h2>
        <div class="grid g3">
          <Field v-model="v.finance.payout_min_xof" label="Reversement minimum (F CFA)" type="number" min="0" :error="errors.payout_min_xof" />
          <Field v-model="v.finance.invoice_due_days" label="Échéance des factures (jours)" type="number" min="1" :error="errors.invoice_due_days" />
          <Field v-model="commissionPct" label="Commission par défaut (%)" type="number" min="0" max="50" step="0.01" help="Vide = celle de l'offre." :error="errors.default_commission_bps" />
        </div>
        <p class="small muted">Validation à deux personnes des reversements : toujours active.</p>
        <div><Btn kind="p" @click="sensitive = 'finance'">Enregistrer…</Btn></div>
      </section>
      <section v-if="tab === 'security'" class="card stack">
        <h2>Sécurité</h2>
        <div class="grid g3">
          <Field v-model="v.security.session_idle_minutes" label="Inactivité avant déconnexion (min)" type="number" min="5" max="240" :error="errors.session_idle_minutes" />
          <Field v-model="v.security.invitation_ttl_hours" label="Validité des invitations (h)" type="number" min="1" max="336" :error="errors.invitation_ttl_hours" />
          <Field v-model="v.security.password_min_length" label="Longueur min. du mot de passe" type="number" min="12" max="64" :error="errors.password_min_length" />
        </div>
        <p class="small muted">Double authentification obligatoire pour l'administration : toujours active.</p>
        <div><Btn kind="p" @click="sensitive = 'security'">Enregistrer…</Btn></div>
      </section>
      <section v-if="tab === 'partners'" class="card stack">
        <h2>Dossiers partenaires</h2>
        <h3>Contrôles avant approbation</h3>
        <div v-for="(l, k) in v.partners.checklist" :key="k"><Field v-model="v.partners.checklist[k]" :label="'Contrôle ' + k" /></div>
        <div class="row"><Field v-model="newCheck" label="Ajouter un contrôle" /><Btn kind="o" sm :disabled="!newCheck.trim()" @click="v.partners.checklist['c_' + Date.now().toString(36)] = newCheck.trim(); newCheck = ''">Ajouter</Btn></div>
        <h3>Pièces demandées</h3>
        <div v-for="(t, k) in v.partners.document_types" :key="k" class="row"><Field v-model="t.label" :label="'Pièce ' + k" /><label class="check"><input v-model="t.required" type="checkbox" />Obligatoire</label></div>
        <div class="row"><Field v-model="newDoc" label="Ajouter une pièce" /><Btn kind="o" sm :disabled="!newDoc.trim()" @click="v.partners.document_types['d_' + Date.now().toString(36)] = { label: newDoc.trim(), required: false }; newDoc = ''">Ajouter</Btn></div>
        <div><Btn kind="p" :loading="busy" @click="save('partners')">Enregistrer</Btn></div>
      </section>
    </fieldset>
    <Confirm v-if="sensitive" title="Changement sensible" :danger="false" confirm-label="Confirmer et enregistrer" :busy="busy" @close="sensitive = ''" @confirm="save(sensitive, true)">
      <p>Ce réglage affecte {{ sensitive === 'finance' ? 'les montants et reversements' : 'la sécurité des accès' }} de toute la plateforme. Le changement est journalisé.</p>
    </Confirm>
  </template>
</template>

<script setup>
import { ref, reactive, onMounted } from 'vue';
import { get, post, put, fmt } from '../api.js';
import { can, notify, Btn, Badge, Field, Tabs, Modal, Confirm, DataTable, useAction } from '../ui.js';

const TABS = [{ value: 'identity', label: 'Identité' }, { value: 'localization', label: 'Localisation' }, { value: 'finance', label: 'Finance' }, { value: 'security', label: 'Sécurité' }, { value: 'partners', label: 'Dossiers partenaires' }];
const tab = ref('identity'), s = ref(null), error = ref('');
const v = reactive({}), citiesText = ref(''), commissionPct = ref(null), newCheck = ref(''), newDoc = ref(''), sensitive = ref('');
const { busy, errors, run } = useAction();
function apply(r) {
  s.value = r.sections;
  Object.keys(r.sections).forEach((k) => (v[k] = JSON.parse(JSON.stringify(r.sections[k].value))));
  citiesText.value = (v.localization.cities || []).join('\n');
  commissionPct.value = v.finance.default_commission_bps === null ? null : v.finance.default_commission_bps / 100;
}
async function load() { error.value = ''; try { apply(await get('/platform/settings')); } catch (e) { error.value = e.message; } }
async function save(section, confirmed = false) {
  const body = { ...v[section], version: s.value[section].version, confirm_sensitive: confirmed };
  if (section === 'identity') { delete body.logo_url; delete body.logo_path; }
  if (section === 'localization') body.cities = citiesText.value.split('\n').map((x) => x.trim()).filter(Boolean);
  if (section === 'finance') body.default_commission_bps = commissionPct.value === null || commissionPct.value === '' ? null : Math.round(commissionPct.value * 100);
  try { apply(await run(() => put('/platform/settings/' + section, body), { success: 'Paramètres enregistrés.', reload: load })); } catch {} finally { sensitive.value = ''; }
}
async function logo(e) {
  const f = e.target.files[0]; e.target.value = ''; if (!f) return;
  const fd = new FormData(); fd.append('file', f);
  try { apply(await run(() => post('/platform/settings/logo', fd), { success: 'Logo mis à jour.' })); } catch {}
}
onMounted(load);
</script>
