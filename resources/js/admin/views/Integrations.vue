<template>
  <div class="page-head"><div><h1>Intégrations</h1><p class="muted" style="margin:4px 0 0">Clés des services externes : cartes, paiements, SMS, notifications push, e-mail.</p></div></div>
  <div class="card stack" style="margin-bottom:16px">
    <p class="small" style="margin:0">Les secrets sont chiffrés en base, jamais réaffichés ni journalisés (seuls les 4 derniers caractères servent de repère). L’enregistrement exige votre mot de passe. Un service n’est <strong>actif</strong> qu’après un test de connexion réussi ; un fournisseur sans connecteur intégré reste « Configuré » et la fonction reste BLOQUÉE dans les applications.</p>
  </div>
  <p v-if="error" class="alert error">{{ error }} <Btn kind="t" sm @click="load">Réessayer</Btn></p>
  <div v-else-if="!ints.length" class="card muted">Chargement…</div>
  <div class="grid2">
    <section v-for="i in ints" :key="i.key" class="card stack" :aria-label="i.label">
      <div class="row between"><h2 style="margin:0;font-size:17px">{{ i.label }}</h2><Badge :s="i.status" /></div>
      <p class="small muted" style="margin:0">{{ i.help }}</p>
      <dl class="kv small">
        <dt>Fournisseur</dt><dd>{{ i.provider ? (i.providers[i.provider] || i.provider) : '—' }}<template v-if="i.mode"> · {{ i.mode === 'live' ? 'Production' : 'Test' }}</template></dd>
        <template v-for="f in i.public_fields.filter((f) => !f.only || f.only.includes(i.provider))" :key="f.key"><dt>{{ f.short || f.label }}</dt><dd>{{ f.value || '—' }}</dd></template>
        <template v-for="f in i.secret_fields" :key="f.key"><dt>{{ f.short || f.label }}</dt><dd>{{ f.set ? (f.hint || 'Enregistré') : 'Non renseigné' }}</dd></template>
        <dt>Dernier test</dt><dd>{{ i.last_test_at ? fmt.dt(i.last_test_at) : '—' }}<div v-if="i.last_test_result" class="muted">{{ i.last_test_result }}</div></dd>
        <template v-if="i.configured_at"><dt>Modifié</dt><dd>{{ fmt.dt(i.configured_at) }} · {{ i.configured_by }}</dd></template>
      </dl>
      <div v-if="can('settings.update')" class="row" style="gap:8px;flex-wrap:wrap">
        <Btn v-if="!i.server" kind="p" sm @click="edit(i)">Configurer</Btn>
        <Btn v-if="i.status !== 'not_configured' || i.server" kind="o" sm :loading="busy && testing === i.key" :disabled="!i.testable && !i.server" @click="test(i)">{{ i.testable || i.server ? 'Tester la connexion' : 'Test indisponible (connecteur à intégrer)' }}</Btn>
        <Btn v-if="i.send_test && i.status === 'active'" kind="o" sm @click="openSms">Diagnostic, SMS test et journal</Btn>
        <Btn v-if="i.status === 'active'" kind="r" sm @click="disable(i)">Désactiver</Btn>
      </div>
    </section>
  </div>

  <Modal v-if="f" :title="'Configurer — ' + f.label" wide @close="f = null">
    <form class="stack" autocomplete="off" @submit.prevent="save">
      <Field v-model="f.provider" label="Fournisseur" required :options="Object.entries(f.providers).map(([value, label]) => ({ value, label }))" :error="errors.provider" />
      <Field v-if="f.modes" v-model="f.mode" label="Environnement" required :options="[{ value: 'test', label: 'Test (sandbox)' }, { value: 'live', label: 'Production' }]" :error="errors.mode" />
      <Field v-for="p in f.public_fields.filter((p) => !p.only || p.only.includes(f.provider))" :key="p.key" v-model="f.public[p.key]" :label="p.label" :required="p.required" :error="errors['public.' + p.key]" />
      <div v-for="p in f.secret_fields" :key="p.key" class="stack" style="gap:4px">
        <Field v-model="f.secret[p.key]" :label="p.label" :type="p.multiline ? 'textarea' : 'password'" :rows="6" autocomplete="new-password" :required="p.required && !p.set"
          :help="p.set ? 'Enregistré (' + (p.hint || '••••') + '). Laisser vide pour conserver.' : 'Non renseigné.'" :error="errors['secret.' + p.key]" />
        <label v-if="p.set && !p.required" class="check small"><input v-model="f.clear" type="checkbox" :value="p.key" />Effacer ce secret</label>
      </div>
      <Field v-model="f.password" label="Votre mot de passe (confirmation)" type="password" autocomplete="current-password" required :error="errors.password" />
    </form>
    <template #foot><Btn kind="o" @click="f = null">Annuler</Btn><Btn kind="p" :loading="busy" @click="save">Enregistrer</Btn></template>
  </Modal>
  <Modal v-if="sms" title="SMS : diagnostic, test et journal" wide @close="sms = null">
    <section class="stack" style="margin-bottom:16px" aria-label="Diagnostic SMS">
      <div class="row between"><h3 style="margin:0;font-size:15px">Diagnostic</h3><Btn kind="t" sm :loading="sms.diagBusy" @click="loadDiag">Relancer</Btn></div>
      <p v-if="!sms.diag" class="small muted" style="margin:0">Analyse en cours…</p>
      <template v-else>
        <div :class="['alert', 'alert-' + ({ ok: 'success', warn: 'warn', fail: 'error' }[sms.diag.verdict.state] || 'info')]" style="margin:0">
          <strong>{{ sms.diag.verdict.title }}</strong>
          <ul v-if="sms.diag.verdict.actions.length" style="margin:6px 0 0;padding-left:18px"><li v-for="a in sms.diag.verdict.actions" :key="a">{{ a }}</li></ul>
        </div>
        <ul class="small" style="list-style:none;margin:0;padding:0">
          <li v-for="c in sms.diag.checks" :key="c.label" class="row" style="gap:8px;align-items:flex-start;padding:6px 0;border-bottom:1px solid var(--line, #eee)">
            <span :aria-label="STATE[c.state].t" :style="{ color: STATE[c.state].c, fontWeight: 700, minWidth: '18px' }">{{ STATE[c.state].i }}</span>
            <span style="flex:1"><strong>{{ c.label }}</strong> — {{ c.detail }}</span>
          </li>
        </ul>
      </template>
    </section>
    <form class="stack" autocomplete="off" @submit.prevent="sendSms">
      <p class="small muted" style="margin:0">{{ sms.provider === 'chapchapsend' ? 'Un crédit ChapChapSend est débité (template de test de la configuration). Passerelle personnelle : le SMS part de la SIM du téléphone passerelle.' : 'Un SMS est décompté du forfait Orange.' }} Le numéro est masqué dans le journal.</p>
      <Field v-model="sms.phone" label="Numéro du destinataire" type="tel" required help="Côte d’Ivoire, ex. 07 00 00 00 00" :error="errors.phone" />
      <p v-if="sms.result" :class="['alert', sms.result.ok ? 'alert-success' : 'alert-error']" style="margin:0">{{ sms.result.message }}</p>
    </form>
    <div class="stack" style="margin-top:16px">
      <div class="row between"><h3 style="margin:0;font-size:15px">Derniers SMS</h3><Btn kind="t" sm @click="loadSmsLog">Actualiser</Btn></div>
      <p v-if="!sms.log.length" class="small muted" style="margin:0">Aucun SMS.</p>
      <table v-else class="small" style="width:100%">
        <thead><tr><th align="left">Date</th><th align="left">Numéro</th><th align="left">Usage</th><th align="left">Envoi</th><th align="left">Réception ({{ sms.provider === 'chapchapsend' ? 'statut ChapChapSend' : 'accusé Orange' }})</th></tr></thead>
        <tbody><tr v-for="m in sms.log" :key="m.id">
          <td>{{ fmt.dt(m.created_at) }}</td><td>{{ m.to_masked }}</td><td>{{ m.purpose }}</td>
          <td>{{ m.status === 'sent' ? 'Accepté' : 'Refusé' }}<div v-if="m.error" class="muted">{{ m.error }}</div></td>
          <td>{{ m.status !== 'sent' ? '—' : (DR[m.delivery_status] || 'En attente d’accusé') }}
            <div v-if="m.status === 'sent' && m.delivery_status !== 'DeliveredToTerminal' && m.delivery_status !== 'ReportedNotReceived' && m.delivery_status !== 'DeliveryImpossible'"><Btn kind="t" sm @click="notReceived(m)">Signaler non reçu</Btn></div>
            <div v-if="m.provider_id" class="muted">réf. {{ m.provider_id }}</div></td>
        </tr></tbody>
      </table>
      <template v-if="sms.dr_url"><p class="small muted" style="margin:0">Accusés de réception : sur developer.orange.com › My apps › DoniGo › Configure (API SMS) › « Configure Callback », coller cette URL dans l’e-mail pré-rempli et l’envoyer. Ne pas la publier.</p>
      <div class="row" style="gap:8px"><code class="small" style="word-break:break-all;flex:1">{{ sms.dr_url || '…' }}</code><Btn kind="o" sm :disabled="!sms.dr_url" @click="copyDr">Copier</Btn></div></template>
      <p v-else-if="sms.provider === 'chapchapsend'" class="small muted" style="margin:0">Statuts relus chez ChapChapSend à chaque actualisation (3 derniers jours).</p>
    </div>
    <template #foot><Btn kind="o" @click="sms = null">Fermer</Btn><Btn kind="p" :loading="busy" @click="sendSms">Envoyer</Btn></template>
  </Modal>
  <Confirm v-if="off" title="Désactiver le service ?" confirm-label="Désactiver" :busy="busy" @close="off = null" @confirm="doDisable">
    <p>« {{ off.label }} » ne sera plus utilisé par les applications jusqu’à un nouveau test réussi. Les clés restent enregistrées.</p>
  </Confirm>
</template>

<script setup>
import { ref, onMounted } from 'vue';
import { get, post, fmt } from '../api.js';
import { can, notify, Btn, Badge, Field, Modal, Confirm, useAction } from '../ui.js';

const ints = ref([]), error = ref(''), f = ref(null), off = ref(null), testing = ref(''), sms = ref(null);
const { busy, errors, run } = useAction();
async function load() { error.value = ''; try { ints.value = (await get('/platform/settings')).integrations; } catch (e) { error.value = e.message; } }
function edit(i) {
  errors.value = {};
  f.value = { ...i, provider: i.provider || Object.keys(i.providers)[0], mode: i.mode || (i.modes ? 'test' : null), public: Object.fromEntries(i.public_fields.map((p) => [p.key, p.value || ''])), secret: Object.fromEntries(i.secret_fields.map((p) => [p.key, ''])), clear: [], password: '' };
}
async function save() {
  const x = f.value;
  try {
    const r = await run(() => post('/platform/integrations/' + x.key, { action: 'save', provider: x.provider, mode: x.mode, public: x.public, secret: x.secret, clear: x.clear, password: x.password }), { success: 'Intégration enregistrée. Lancez le test de connexion pour l’activer.' });
    ints.value = r.integrations; f.value = null;
  } catch { if (f.value) f.value.password = ''; }
}
async function test(i) {
  testing.value = i.key;
  try { const r = await run(() => post('/platform/integrations/' + i.key, { action: 'test' })); ints.value = r.integrations; const row = r.integrations.find((x) => x.key === i.key);
    notify(row.status === 'active' ? 'Test réussi : service actif.' : 'Test en échec : ' + (row.last_test_result || ''), row.status !== 'active'); } catch {} finally { testing.value = ''; }
}
const DR = { DeliveredToTerminal: 'Reçu par le téléphone', DeliveredToNetwork: 'Remis au réseau', MessageWaiting: 'En file d’attente', DeliveryUncertain: 'Incertain (autre réseau)', DeliveryImpossible: 'Non délivré', ReportedNotReceived: 'Signalé non reçu' };
async function notReceived(m) { try { const r = await post('/platform/integrations/sms/log/' + m.id + '/not-received', {}); sms.value.log = r.data; loadDiag(); } catch (e) { notify(e.message, true); } }
const STATE = { ok: { i: '✓', c: 'var(--success)', t: 'OK' }, warn: { i: '!', c: 'var(--warn)', t: 'Attention' }, fail: { i: '✕', c: 'var(--error)', t: 'Échec' }, info: { i: 'i', c: 'var(--info)', t: 'Info' } };
function openSms() { errors.value = {}; sms.value = { phone: '', result: null, log: [], dr_url: '', diag: null, diagBusy: false }; loadSmsLog(); loadDiag(); }
async function loadDiag() { if (!sms.value) return; sms.value.diagBusy = true; try { const r = await get('/platform/integrations/sms/diagnostic'); if (sms.value) sms.value.diag = r; } catch (e) { notify(e.message, true); } finally { if (sms.value) sms.value.diagBusy = false; } }
async function loadSmsLog() { try { const r = await get('/platform/integrations/sms/log'); if (sms.value) { sms.value.log = r.data; sms.value.dr_url = r.dr_url; sms.value.provider = r.provider; } } catch (e) { notify(e.message, true); } }
async function copyDr() { try { await navigator.clipboard.writeText(sms.value.dr_url); notify('URL copiée.'); } catch { notify('Copie impossible : sélectionnez le texte.', true); } }
async function sendSms() {
  try { const r = await run(() => post('/platform/integrations/sms/send-test', { phone: sms.value.phone })); sms.value.result = r; notify(r.ok ? 'SMS de test envoyé.' : 'Échec : ' + r.message, !r.ok); loadSmsLog(); loadDiag(); } catch {}
}
function disable(i) { off.value = i; }
async function doDisable() { try { const r = await run(() => post('/platform/integrations/' + off.value.key, { action: 'disable' }), { success: 'Service désactivé.' }); ints.value = r.integrations; } catch {} finally { off.value = null; } }
onMounted(load);
</script>
