<template>
  <div v-if="error" class="card empty" role="alert"><p>{{ error }}</p><Btn kind="o" @click="load">Réessayer</Btn></div>
  <div v-else-if="!s" class="skel" style="height:300px"></div>
  <template v-else>
    <Tabs v-model="tab" :tabs="tabs" label="Sections des paramètres" />
    <section class="card stack">
      <template v-if="tab === 'general'">
        <div class="grid g3"><Field v-model="s.general.display_name" label="Nom affiché de l'entité" :placeholder="company.name" :error="errors.display_name" />
          <Field :model-value="s.general.timezone" label="Fuseau horaire" disabled help="Fixé par la plateforme." /><Field :model-value="s.general.currency" label="Devise" disabled help="F CFA (XOF)." />
          <Field v-model="s.general.support_email" label="E-mail d'assistance" type="email" :error="errors.support_email" /><Field v-model="s.general.support_phone" label="Téléphone d'assistance" placeholder="+225XXXXXXXXXX" :error="errors.support_phone" /></div>
      </template>
      <template v-if="tab === 'hours'">
        <p class="small muted" style="margin:0">Horaires d'activité : les nouveaux créneaux proposés respectent ces plages.</p>
        <div v-for="(l, k) in DAYS" :key="k" class="row" style="align-items:end">
          <strong style="width:90px">{{ l }}</strong><Switch :model-value="!s.hours[k].closed" :label="s.hours[k].closed ? 'Fermé' : 'Ouvert'" @update:model-value="(v) => (s.hours[k].closed = !v)" />
          <template v-if="!s.hours[k].closed"><Field v-model="s.hours[k].open" label="Ouverture" type="time" :error="errors[k + '.open']" /><Field v-model="s.hours[k].close" label="Fermeture" type="time" :error="errors[k + '.close']" /></template>
        </div>
      </template>
      <template v-if="tab === 'pickup'">
        <p class="small muted" style="margin:0">Créneaux de collecte proposés aux commerçants (dans les horaires d'activité). Capacité = nombre de lots ou envois réservables par créneau.</p>
        <div v-if="!s.pickup.windows.length" class="alert alert-info">Aucun créneau : les commerçants ne peuvent pas confirmer de lot tant qu'aucun créneau n'est défini.</div>
        <div v-for="(w, i) in s.pickup.windows" :key="i" class="row" style="align-items:end">
          <Field v-model="w.start" label="Début" type="time" :error="errors['windows.' + i + '.start']" /><Field v-model="w.end" label="Fin" type="time" :error="errors['windows.' + i + '.end']" />
          <Field v-model="w.capacity" label="Capacité" type="number" min="1" max="1000" :error="errors['windows.' + i + '.capacity']" />
          <Btn kind="t" sm :aria-label="'Retirer le créneau ' + (i + 1)" @click="s.pickup.windows.splice(i, 1)">Retirer</Btn>
        </div>
        <div><Btn kind="o" sm :disabled="s.pickup.windows.length >= 12" @click="s.pickup.windows.push({ start: '09:00', end: '12:00', capacity: 10 })">Ajouter un créneau</Btn></div>
        <div class="grid g2"><Field v-model="s.pickup.days_ahead" label="Réservable jusqu'à (jours)" type="number" min="1" max="60" :error="errors.days_ahead" />
          <Field v-model="s.pickup.lead_minutes" label="Délai minimal avant le créneau (min)" type="number" min="0" max="1440" :error="errors.lead_minutes" /></div>
      </template>
      <template v-if="tab === 'dispatch'">
        <div class="grid g3">
          <Field v-model="s.dispatch.max_active_per_courier" label="Missions actives max. par livreur" type="number" min="1" max="20" :error="errors.max_active_per_courier" />
          <Field v-model="s.dispatch.gps_stale_minutes" label="GPS obsolète après (min)" type="number" min="1" :error="errors.gps_stale_minutes" />
          <Field v-model="s.dispatch.late_after_minutes" label="Alerte retard après (min)" type="number" min="0" :error="errors.late_after_minutes" />
          <Field v-model="s.dispatch.claim_due_hours" label="Délai de traitement réclamation (h)" type="number" min="1" :error="errors.claim_due_hours" />
        </div>
        <Switch v-model="s.dispatch.require_available" label="Attribuer uniquement aux livreurs déclarés disponibles" />
      </template>
      <template v-if="tab === 'pay'">
        <div class="alert alert-warn">Changement sensible : s'applique aux livraisons futures uniquement ; les gains déjà enregistrés ne changent pas.</div>
        <div class="grid g2"><Field v-model="s.courier_pay.mode" label="Rémunération des livreurs" :options="[{ value: 'none', label: 'Non calculée par la plateforme' }, { value: 'fixed', label: 'Montant fixe par livraison' }, { value: 'percent', label: 'Pourcentage du prix de transport' }]" />
          <Field v-if="s.courier_pay.mode !== 'none'" v-model="s.courier_pay.value" :label="s.courier_pay.mode === 'fixed' ? 'Montant (F CFA)' : 'Pourcentage en points de base (100 = 1 %)'" type="number" min="0" :error="errors.value" /></div>
      </template>
      <template v-if="tab === 'requirements'">
        <p class="small muted" style="margin:0">Pièces exigées par la plateforme pour approuver un livreur, par véhicule (s'applique à toutes les inscriptions).</p>
        <div v-for="(l, v) in VEH" :key="v" class="row"><strong style="width:90px">{{ l }}</strong>
          <label v-for="(dl, dk) in DOCS" :key="dk" class="row small" style="gap:6px"><input v-model="s.courier_requirements[v]" type="checkbox" :value="dk" /> {{ dl }}</label></div>
      </template>
      <template v-if="tab === 'proof'">
        <div class="alert alert-warn">Changement sensible : s'applique aux nouveaux envois (politique figée dans chaque envoi).</div>
        <label v-for="(l, k) in PROOFS" :key="k" class="row" style="gap:8px"><input v-model="s.proof.delivery" type="checkbox" :value="k" /> {{ l }}</label>
        <p class="small muted">Le code de remise exige un canal SMS configuré et vérifié (fournisseur SMS : BLOQUÉ tant qu'il n'est pas configuré).</p>
      </template>
      <template v-if="tab === 'notifications'">
        <Switch v-model="s.notifications.inapp_incident" label="Notification in-app : nouvel incident" />
        <Switch v-model="s.notifications.inapp_claim" label="Notification in-app : nouvelle réclamation" />
        <Switch v-model="s.notifications.inapp_ticket" label="Notification in-app : nouveau ticket" />
        <Switch v-model="s.notifications.email_incident" label="E-mail : incident urgent (canal e-mail requis)" />
      </template>
      <template v-if="tab === 'security'">
        <div class="alert alert-warn">Changement sensible : la nouvelle durée s'applique aux prochaines requêtes de tous les membres.</div>
        <Field v-model="s.security.session_minutes" label="Déconnexion après inactivité (minutes)" type="number" min="15" max="1440" :error="errors.session_minutes" />
      </template>
      <div v-if="can('settings.update')" class="row"><Btn kind="o" @click="cancel">Annuler les modifications</Btn><Btn kind="p" :loading="busy" @click="SENSITIVE.includes(section) ? (confirm = true) : save()">Enregistrer</Btn></div>
      <p class="small muted">Version des paramètres : {{ s._version }}</p>
    </section>
    <Confirm v-if="confirm" title="Confirmer le changement sensible" :danger="false" :busy="busy" @close="confirm = false" @confirm="save"><p>Section « {{ tabs.find(t => t.value === tab).label }} » : la modification est journalisée avec l'ancienne et la nouvelle valeur.</p></Confirm>
  </template>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { get, put } from '../../admin/api.js';
import { can, Btn, Field, Switch, Tabs, Confirm, useAction } from '../../admin/ui.js';

const DAYS = { mon: 'Lundi', tue: 'Mardi', wed: 'Mercredi', thu: 'Jeudi', fri: 'Vendredi', sat: 'Samedi', sun: 'Dimanche' };
import { VEH, loadVehicles } from '../../admin/vehicles.js';
const DOCS = { identity: "Pièce d'identité", license: 'Permis', insurance: 'Assurance', vehicle: 'Carte grise', selfie: 'Photo du visage' };
const PROOFS = { photo: 'Photo de remise', otp: 'Code de remise (SMS)', signature: 'Signature' };
const MAP = { general: 'general', hours: 'hours', dispatch: 'dispatch', pay: 'courier_pay', requirements: 'courier_requirements', proof: 'proof', notifications: 'notifications', security: 'security', pickup: 'pickup' };
const SENSITIVE = ['courier_pay', 'security', 'proof'];
const tabs = computed(() => [{ value: 'general', label: 'Général' }, { value: 'hours', label: 'Horaires' }, { value: 'pickup', label: 'Collecte' }, { value: 'dispatch', label: 'Attribution et délais' }, { value: 'pay', label: 'Rémunération' }, { value: 'requirements', label: 'Exigences livreurs' }, { value: 'proof', label: 'Preuves' }, { value: 'notifications', label: 'Notifications' }, { value: 'security', label: 'Sécurité' }].filter((t) => t.value !== 'requirements' || company.value.network));
const s = ref(null), company = ref({}), error = ref(''), tab = ref('general'), confirm = ref(false);
const section = computed(() => MAP[tab.value]);
const { busy, errors, run } = useAction();
let orig = null;
function setData(d) { orig = JSON.stringify(d); s.value = JSON.parse(orig); }
async function load() { error.value = ''; try { const [r] = await Promise.all([get('/tenant/settings'), loadVehicles().catch(() => [])]); company.value = r.company; Object.keys(VEH).forEach((v) => { r.data.courier_requirements ??= {}; r.data.courier_requirements[v] ??= ['identity']; }); setData(r.data); } catch (e) { if (e.status !== 401) error.value = e.message; } }
function cancel() { s.value = JSON.parse(orig); }
async function save() {
  const body = { ...s.value[section.value], version: s.value._version, confirm: SENSITIVE.includes(section.value) };
  if (section.value === 'general') ['display_name', 'support_email', 'support_phone'].forEach((k) => { if (body[k] === '') body[k] = null; });
  try { setData((await run(() => put('/tenant/settings/' + section.value, body), { success: 'Paramètres enregistrés.', reload: load })).data); } catch {}
  confirm.value = false;
}
onMounted(load);
</script>
