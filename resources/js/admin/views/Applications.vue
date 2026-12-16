<template>
  <div class="page-head"><div><h1>Applications</h1><p class="muted" style="margin:4px 0 0">Fonctions, boutons, textes et bandeau d’information des applications mobiles. Les changements arrivent dans les applications au plus tard 5 minutes après. Une fonction désactivée est aussi refusée par le serveur, y compris pour les anciennes versions.</p></div>
    <Btn kind="o" sm @click="load">Actualiser</Btn></div>
  <p v-if="error" class="alert error">{{ error }} <Btn kind="t" sm @click="load">Réessayer</Btn></p>
  <div v-else-if="!d" class="card muted">Chargement…</div>
  <template v-else>
    <Tabs v-model="tab" label="Applications" :tabs="[...Object.entries(d.apps).map(([value, label]) => ({ value, label })), { value: 'common', label: 'Bandeau et contacts' }]" />
    <p class="small muted" style="margin:10px 0 0">Version {{ d.version }}<template v-if="changes.length"> · <strong>{{ changes.length }} modification(s) non enregistrée(s)</strong></template></p>
    <fieldset :disabled="!can('settings.update')" class="stack" style="border:0;padding:0;margin:12px 0 0;min-width:0">
      <template v-if="tab !== 'common'">
        <section class="card stack" aria-label="Fonctions" style="gap:14px">
          <h2 style="margin:0;font-size:17px">Fonctions</h2>
          <div v-for="f in list" :key="f.key" class="stack" style="gap:2px">
            <Switch v-model="v.features[f.key]" :label="f.label" />
            <span class="small muted" style="margin-left:52px">{{ f.help }}<template v-if="f.apps.length > 1"> Concerne aussi : {{ f.apps.filter((a) => a !== tab).map((a) => d.apps[a]).join(', ') }}.</template></span>
          </div>
        </section>

        <section class="card stack" aria-label="Boutons">
          <div><h2 style="margin:0;font-size:17px">Boutons</h2><p class="small muted" style="margin:4px 0 0">Libellé vide = libellé d’origine. La couleur du texte (blanc ou noir) est choisie automatiquement pour rester lisible ; une couleur trop peu contrastée est refusée.</p></div>
          <div v-for="b in buttons" :key="b.key" class="btn-cfg" :data-key="b.key">
            <div class="stack" style="gap:6px;min-width:0">
              <div class="row between" style="gap:10px;flex-wrap:wrap">
                <div><strong>{{ b.default_label }}</strong><div class="small muted">{{ b.where }}</div></div>
                <Switch v-if="b.hideable" v-model="v.buttons[b.key].visible" :label="'Afficher « ' + b.default_label + ' »'" />
                <span v-else class="small muted">Toujours affiché</span>
              </div>
              <Field v-model="v.buttons[b.key].label" :label="'Libellé'" :placeholder="b.default_label" :error="errors['buttons.' + b.key + '.label']" />
              <div class="stack" style="gap:6px">
                <span class="small"><strong>Couleur</strong></span>
                <div class="row" style="gap:6px;flex-wrap:wrap" role="radiogroup" :aria-label="'Couleur de « ' + b.default_label + ' »'">
                  <button v-for="c in d.palette" :key="c.hex" type="button" class="swatch" role="radio" :aria-checked="color(b) === c.hex ? 'true' : 'false'" :title="c.label" :aria-label="c.label" :style="{ background: c.hex }" @click="v.buttons[b.key].color = c.hex"></button>
                  <label class="row small" style="gap:6px">Autre <input type="color" :value="color(b)" :aria-label="'Autre couleur pour « ' + b.default_label + ' »'" @input="(e) => (v.buttons[b.key].color = e.target.value.toUpperCase())" /></label>
                  <Btn kind="t" sm :disabled="color(b) === b.default_color" @click="v.buttons[b.key].color = b.default_color">Couleur d’origine</Btn>
                </div>
                <p v-if="issue(b)" class="small" style="color:var(--error);margin:0" role="alert">{{ issue(b) }}</p>
                <p v-else-if="errors['buttons.' + b.key + '.color']" class="small" style="color:var(--error);margin:0" role="alert">{{ errors['buttons.' + b.key + '.color'][0] }}</p>
              </div>
            </div>
            <div class="preview" aria-label="Aperçu">
              <span class="small muted">Aperçu</span>
              <span v-if="b.hideable && !v.buttons[b.key].visible" class="small muted">Masqué</span>
              <span v-else class="pv" :style="previewStyle(b)">{{ v.buttons[b.key].label || b.default_label }}</span>
            </div>
          </div>
        </section>

        <section v-if="texts.length" class="card stack" aria-label="Textes">
          <div><h2 style="margin:0;font-size:17px">Textes</h2><p class="small muted" style="margin:4px 0 0">Vide = texte d’origine.</p></div>
          <Field v-for="t in texts" :key="t.key" v-model="v.texts[t.key]" :label="t.where + ' (' + t.max + ' caractères max.)'" :placeholder="t.default" :error="errors['texts.' + t.key]" />
        </section>
      </template>

      <template v-else>
        <section class="card stack" aria-label="Bandeau d’information">
          <div><h2 style="margin:0;font-size:17px">Bandeau d’information</h2><p class="small muted" style="margin:4px 0 0">Affiché en haut de l’accueil des applications choisies, par exemple « Service réduit ce dimanche ». L’utilisateur peut le fermer ; il réapparaît si le texte change.</p></div>
          <Switch v-model="v.banner.enabled" label="Afficher le bandeau" />
          <Field v-model="v.banner.text" label="Texte (200 caractères max.)" type="textarea" :rows="2" :error="errors['banner.text']" />
          <div class="grid g3">
            <Field v-model="v.banner.tone" label="Type" :options="Object.entries(d.tones).map(([value, label]) => ({ value, label }))" />
            <Field v-model="v.banner.until" label="Afficher jusqu’au (facultatif)" type="datetime-local" :error="errors['banner.until']" />
          </div>
          <div class="stack" style="gap:4px">
            <span class="small"><strong>Applications</strong></span>
            <div class="row" style="gap:16px;flex-wrap:wrap"><label v-for="(label, code) in d.apps" :key="code" class="check small"><input v-model="v.banner.apps" type="checkbox" :value="code" />{{ label }}</label></div>
            <p v-if="errors['banner.apps']" class="small" style="color:var(--error);margin:0">{{ errors['banner.apps'][0] }}</p>
          </div>
          <div v-if="v.banner.text" :class="['alert', 'alert-' + ({ warning: 'warn', success: 'success', info: 'info' }[v.banner.tone] || 'info')]" style="margin:0">{{ v.banner.text }}</div>
        </section>
        <section class="card stack" aria-label="Contacts de l’assistance">
          <div><h2 style="margin:0;font-size:17px">Contacts de l’assistance</h2><p class="small muted" style="margin:4px 0 0">Affichés dans les applications (boutons Appeler, WhatsApp, E-mail). Vide = valeur des Paramètres (identité) si elle existe.</p></div>
          <div class="grid g3">
            <Field v-model="v.contacts.phone" label="Téléphone" :placeholder="d.contacts.identity_phone || '+225XXXXXXXXXX'" :error="errors['contacts.phone']" />
            <Field v-model="v.contacts.whatsapp" label="WhatsApp" placeholder="+225XXXXXXXXXX" :error="errors['contacts.whatsapp']" />
            <Field v-model="v.contacts.email" label="E-mail" type="email" :placeholder="d.contacts.identity_email || ''" :error="errors['contacts.email']" />
          </div>
        </section>
      </template>

      <div v-if="can('settings.update')" class="row" style="gap:8px">
        <Btn kind="p" :disabled="!changes.length || hasIssue" @click="confirmSave = true">Enregistrer…</Btn>
        <Btn kind="o" :disabled="!changes.length" @click="reset">Annuler les modifications</Btn>
      </div>
    </fieldset>
  </template>

  <Confirm v-if="confirmSave" title="Modifier les applications" :danger="false" confirm-label="Confirmer et enregistrer" :busy="busy" @close="confirmSave = false" @confirm="save">
    <p>Ces changements s’appliquent à tous les utilisateurs des applications. Les demandes et courses déjà en cours continuent normalement. Le changement est journalisé.</p>
    <ul class="small"><li v-for="(c, i) in changes" :key="i">{{ c }}</li></ul>
  </Confirm>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { get, put } from '../api.js';
import { can, Btn, Switch, Tabs, Field, Confirm, useAction } from '../ui.js';

const d = ref(null), error = ref(''), tab = ref('expediteur'), confirmSave = ref(false);
const v = reactive({ features: {}, buttons: {}, texts: {}, banner: {}, contacts: {} });
let orig = '';
const { busy, errors, run } = useAction();
const list = computed(() => (d.value?.features || []).filter((f) => f.apps.includes(tab.value)));
const buttons = computed(() => (d.value?.buttons || []).filter((b) => b.app === tab.value));
const texts = computed(() => (d.value?.texts || []).filter((t) => t.app === tab.value));

// contraste WCAG, même calcul que le serveur
const lum = (hex) => { const c = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255).map((x) => (x <= 0.03928 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4)); return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]; };
const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)]; return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
const onColor = (bg) => (ratio(bg, '#FFFFFF') >= ratio(bg, '#191B26') ? '#FFFFFF' : '#191B26');
const color = (b) => v.buttons[b.key].color || b.default_color;
function issue(b) {
  const c = color(b);
  if (!/^#[0-9A-F]{6}$/i.test(c)) return 'Couleur invalide.';
  const r = b.style === 'outline' ? ratio(c, '#FFFFFF') : ratio(c, onColor(c));
  return r < 4.5 ? `Couleur trop peu contrastée (${r.toFixed(1).replace('.', ',')}:1, minimum 4,5:1) : le texte du bouton serait difficile à lire.` : '';
}
const hasIssue = computed(() => (d.value?.buttons || []).some((b) => issue(b)));
const previewStyle = (b) => { const c = color(b); return b.style === 'outline' ? { color: c, border: '2px solid ' + c, background: '#fff' } : { background: c, color: onColor(c) }; };

function snapshot() {
  return JSON.parse(JSON.stringify(v));
}
function fill(x) {
  v.features = Object.fromEntries(x.features.map((f) => [f.key, f.enabled]));
  v.buttons = Object.fromEntries(x.buttons.map((b) => [b.key, { visible: b.visible, label: b.label || '', color: b.color || b.default_color }]));
  v.texts = Object.fromEntries(x.texts.map((t) => [t.key, t.value || '']));
  v.banner = { ...x.banner, apps: [...x.banner.apps], until: x.banner.until ? x.banner.until.slice(0, 16) : '' };
  v.contacts = { phone: x.contacts.phone || '', whatsapp: x.contacts.whatsapp || '', email: x.contacts.email || '' };
}
function reset() { fill(d.value); errors.value = {}; }
const changes = computed(() => {
  if (!d.value || !orig) return [];
  const o = JSON.parse(orig), out = [], app = (a) => d.value.apps[a];
  d.value.features.forEach((f) => v.features[f.key] !== o.features[f.key] && out.push(`${f.label} (${app(f.apps[0])}) : ${v.features[f.key] ? 'activée' : 'désactivée'}`));
  d.value.buttons.forEach((b) => {
    const n = v.buttons[b.key], p = o.buttons[b.key];
    if (n.visible !== p.visible) out.push(`Bouton « ${b.default_label} » (${app(b.app)}) : ${n.visible ? 'affiché' : 'masqué'}`);
    if (n.label !== p.label) out.push(`Bouton « ${b.default_label} » (${app(b.app)}) : libellé « ${n.label || b.default_label} »`);
    if (n.color !== p.color) out.push(`Bouton « ${b.default_label} » (${app(b.app)}) : couleur ${n.color}`);
  });
  d.value.texts.forEach((t) => v.texts[t.key] !== o.texts[t.key] && out.push(`Texte « ${t.where} » (${app(t.app)}) : « ${v.texts[t.key] || t.default} »`));
  if (JSON.stringify(v.banner) !== JSON.stringify(o.banner)) out.push(v.banner.enabled ? `Bandeau : « ${v.banner.text} »` : 'Bandeau : masqué');
  if (JSON.stringify(v.contacts) !== JSON.stringify(o.contacts)) out.push('Contacts de l’assistance modifiés');
  return out;
});
async function load() {
  error.value = '';
  try { d.value = (await get('/platform/apps-config')).data; fill(d.value); orig = JSON.stringify(snapshot()); } catch (e) { error.value = e.message; }
}
async function save() {
  const body = {
    features: { ...v.features },
    buttons: Object.fromEntries(Object.entries(v.buttons).map(([k, b]) => [k, { visible: b.visible, label: b.label.trim() || null, color: b.color }])),
    texts: Object.fromEntries(Object.entries(v.texts).map(([k, t]) => [k, t.trim() || null])),
    banner: { ...v.banner, text: v.banner.text || null, until: v.banner.until ? new Date(v.banner.until).toISOString() : null },
    contacts: { phone: v.contacts.phone || null, whatsapp: v.contacts.whatsapp || null, email: v.contacts.email || null },
    version: d.value.version, confirm_sensitive: true,
  };
  try { await run(() => put('/platform/settings/apps', body), { success: 'Applications mises à jour.', reload: load }); await load(); } catch {} finally { confirmSave.value = false; }
}
onMounted(load);
</script>

<style scoped>
.btn-cfg { display: grid; grid-template-columns: minmax(0, 1fr) 220px; gap: 16px; padding: 14px 0; border-top: 1px solid var(--border); }
.btn-cfg:first-of-type { border-top: 0; }
.swatch { width: 28px; height: 28px; border-radius: 50%; border: 2px solid #fff; box-shadow: 0 0 0 1px var(--border); cursor: pointer; }
.swatch[aria-checked='true'] { box-shadow: 0 0 0 3px var(--primary); }
.preview { display: flex; flex-direction: column; gap: 8px; align-items: flex-start; justify-content: center; }
.pv { display: inline-flex; align-items: center; justify-content: center; min-height: 44px; padding: 0 18px; border-radius: 999px; font-weight: 800; max-width: 100%; }
input[type='color'] { width: 34px; height: 28px; padding: 0; border: 1px solid var(--border); border-radius: 6px; background: #fff; }
@media (max-width: 720px) { .btn-cfg { grid-template-columns: 1fr; } }
</style>
