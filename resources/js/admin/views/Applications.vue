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
            <div class="row between" style="gap:10px;flex-wrap:wrap">
              <Switch v-model="v.features[f.key]" :label="f.label" />
              <label v-if="v.features[f.key]" class="row small" style="gap:6px">Public
                <select v-model="v.audience[f.key]" :aria-label="'Public de « ' + f.label + ' »'"><option value="all">Tout le monde</option><option value="testers">Comptes de test uniquement (essai)</option><option value="cities">Villes choisies</option></select>
              </label>
            </div>
            <fieldset v-if="v.features[f.key] && v.audience[f.key] === 'cities'" class="row small" style="margin:4px 0 0 52px;gap:10px;flex-wrap:wrap;border:0;padding:0">
              <legend class="small muted" style="padding:0;margin-bottom:4px">Villes ouvertes (+ comptes de test) — liste dans Paramètres → Localisation</legend>
              <label v-for="c in d.cities || []" :key="c" class="row" style="gap:4px"><input type="checkbox" :value="c" v-model="v.audienceCities[f.key]" :aria-label="c + ' pour « ' + f.label + ' »'" />{{ c }}</label>
              <span v-if="!v.audienceCities[f.key]?.length" class="small" style="color:#B42318">Choisissez au moins une ville.</span>
            </fieldset>
            <span class="small muted" style="margin-left:52px">{{ f.help }}<template v-if="f.apps.length > 1"> Concerne aussi : {{ f.apps.filter((a) => a !== tab).map((a) => d.apps[a]).join(', ') }}.</template></span>
          </div>
        </section>

        <section class="card stack" aria-label="Version et maintenance">
          <div><h2 style="margin:0;font-size:17px">Version et maintenance</h2><p class="small muted" style="margin:4px 0 0">Numéro de version = version code Android (ex. 158 pour l’APK 158). Version minimale : les versions plus anciennes sont bloquées sur un écran « Mise à jour nécessaire » et refusées par le serveur. Les applications publiées avant ce contrôle (157 et moins) n’envoient pas leur numéro : elles sont aussi bloquées dès qu’un minimum est fixé. Vérifiez que la version demandée est déjà publiée sur la page de téléchargement.</p></div>
          <div class="grid2">
            <Field v-model="v.update[tab].min_build" type="number" label="Version minimale (0 = aucune)" :error="errors['update.' + tab + '.min_build']" />
            <Field v-model="v.update[tab].recommended_build" type="number" label="Version conseillée (bandeau, 0 = aucune)" :error="errors['update.' + tab + '.recommended_build']" />
          </div>
          <Field v-model="v.update[tab].message" label="Message de mise à jour (facultatif)" :placeholder="'Une nouvelle version de l’application est nécessaire…'" :error="errors['update.' + tab + '.message']" />
          <p class="small muted" style="margin:0">Lien de téléchargement : {{ d.update[tab].url }}</p>
          <hr style="border:0;border-top:1px solid var(--border);margin:4px 0" />
          <Switch v-model="v.maintenance[tab].enabled" :label="'Mettre « ' + d.apps[tab] + ' » en maintenance'" />
          <p v-if="v.maintenance[tab].enabled" class="alert alert-warn" style="margin:0">Pendant la maintenance, l’application affiche un écran d’attente et le serveur refuse ses demandes. Les comptes de test (onglet « Bandeau et contacts ») gardent l’accès pour vérifier.</p>
          <div class="grid2">
            <Field v-model="v.maintenance[tab].message" label="Message (facultatif)" placeholder="Application en maintenance. Merci de réessayer un peu plus tard." :error="errors['maintenance.' + tab + '.message']" />
            <Field v-model="v.maintenance[tab].until" type="datetime-local" label="Fin prévue (facultatif, réouverture automatique)" :error="errors['maintenance.' + tab + '.until']" />
          </div>
        </section>

        <section class="card stack" aria-label="Thème">
          <div class="row between" style="gap:10px;flex-wrap:wrap">
            <div><h2 style="margin:0;font-size:17px">Couleurs de l’application</h2><p class="small muted" style="margin:4px 0 0">Couleur principale (boutons, liens, éléments actifs) et fond des écrans. Les couleurs de sens (succès, erreur, alerte), le logo et l’icône ne changent pas. Contraste vérifié : une couleur illisible est refusée.</p></div>
            <Btn kind="o" sm :disabled="isDefaultTheme" @click="resetTheme">Couleurs d’origine</Btn>
          </div>
          <div class="theme-grid">
            <div class="stack" style="gap:14px;min-width:0">
              <div class="stack" style="gap:6px">
                <span class="small"><strong>Couleur principale</strong></span>
                <div class="row" style="gap:6px;flex-wrap:wrap" role="radiogroup" aria-label="Couleur principale">
                  <button v-for="c in d.palette" :key="c.hex" type="button" class="swatch" role="radio" :aria-checked="th.primary === c.hex ? 'true' : 'false'" :title="c.label" :aria-label="c.label" :style="{ background: c.hex }" @click="th.primary = c.hex"></button>
                  <label class="row small" style="gap:6px">Autre <input type="color" :value="th.primary" aria-label="Autre couleur principale" @input="(e) => (th.primary = e.target.value.toUpperCase())" /></label>
                </div>
                <p v-if="themeIssue.primary" class="small" style="color:var(--error);margin:0" role="alert">{{ themeIssue.primary }}</p>
                <p v-else-if="errors['theme.' + tab + '.primary']" class="small" style="color:var(--error);margin:0" role="alert">{{ errors['theme.' + tab + '.primary'][0] }}</p>
              </div>
              <div class="stack" style="gap:6px">
                <span class="small"><strong>Fond des écrans</strong></span>
                <div class="row" style="gap:6px;flex-wrap:wrap" role="radiogroup" aria-label="Fond des écrans">
                  <button v-for="c in d.bg_palette" :key="c.hex" type="button" class="swatch light" role="radio" :aria-checked="th.bg === c.hex ? 'true' : 'false'" :title="c.label" :aria-label="c.label" :style="{ background: c.hex }" @click="th.bg = c.hex"></button>
                  <label class="row small" style="gap:6px">Autre <input type="color" :value="th.bg" aria-label="Autre fond des écrans" @input="(e) => (th.bg = e.target.value.toUpperCase())" /></label>
                </div>
                <p v-if="themeIssue.bg" class="small" style="color:var(--error);margin:0" role="alert">{{ themeIssue.bg }}</p>
                <p v-else-if="errors['theme.' + tab + '.bg']" class="small" style="color:var(--error);margin:0" role="alert">{{ errors['theme.' + tab + '.bg'][0] }}</p>
              </div>
            </div>
            <div class="phone" aria-label="Aperçu de l’application" :style="{ background: th.bg }">
              <div class="ph-bar"><span>{{ d.apps[tab] }}</span><span class="ph-dot" :style="{ background: th.primary }"></span></div>
              <div class="ph-body">
                <strong style="color:#191B26">Titre d’écran</strong>
                <span style="color:#626777;font-size:12px">Texte secondaire sur le fond</span>
                <div class="ph-card">
                  <span class="ph-chip" :style="{ background: soft, color: th.primary }">En cours</span>
                  <span style="font-size:12px;color:#191B26">Carte blanche · <a :style="{ color: th.primary }">lien</a></span>
                  <span class="ph-input" :style="{ borderColor: th.primary }">Champ actif</span>
                  <span class="row" style="gap:6px;align-items:center;font-size:12px"><span class="ph-switch" :style="{ background: th.primary }"><i></i></span>Interrupteur</span>
                </div>
                <span class="ph-btn" :style="{ background: th.primary, color: '#fff' }">Bouton principal</span>
                <span class="ph-btn" :style="{ background: '#fff', color: th.primary, border: '2px solid ' + th.primary }">Bouton secondaire</span>
              </div>
            </div>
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
        <section class="card stack" aria-label="Comptes de test">
          <div><h2 style="margin:0;font-size:17px">Comptes de test</h2><p class="small muted" style="margin:4px 0 0">Un e-mail ou un téléphone (+225…) par ligne, 50 au maximum. Ces comptes voient les fonctions en essai et gardent l’accès pendant une maintenance.</p></div>
          <Field v-model="v.testersText" type="textarea" :rows="4" label="Comptes" placeholder="test@exemple.ci&#10;+2250700000000" :error="testersError" />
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
const v = reactive({ features: {}, buttons: {}, texts: {}, banner: {}, contacts: {}, theme: {}, audience: {}, audienceCities: {}, update: {}, maintenance: {}, testersText: '' });
const testersList = computed(() => v.testersText.split(/[\n,;]+/).map((x) => x.trim()).filter(Boolean));
const testersError = computed(() => {
  const k = Object.keys(errors.value).find((x) => x.startsWith('testers'));
  return k ? 'Contact invalide (ligne ' + (Number(k.split('.')[1]) + 1) + ') : e-mail ou +225 suivi de 10 chiffres.' : '';
});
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
const hasIssue = computed(() => (d.value?.buttons || []).some((b) => issue(b)) || Object.values(v.theme).some((t) => Object.keys(themeIssues(t)).length));
// thème de l'onglet courant (même contrôle que le serveur)
const th = computed(() => v.theme[tab.value] || { primary: '#4A1640', bg: '#F5F6FA' });
const mix = (hex, t) => '#' + [1, 3, 5].map((i) => Math.round(255 + (parseInt(hex.slice(i, i + 2), 16) - 255) * t).toString(16).padStart(2, '0')).join('').toUpperCase();
const soft = computed(() => (th.value.primary === d.value.theme_defaults.primary ? '#F1EBF0' : mix(th.value.primary, 0.09)));
const fmt = (r) => r.toFixed(1).replace('.', ',');
function themeIssues(t) {
  const e = {};
  if (!/^#[0-9A-F]{6}$/i.test(t.primary) || !/^#[0-9A-F]{6}$/i.test(t.bg)) return { primary: 'Couleur invalide.' };
  const rb = ratio(t.bg, '#626777');
  if (rb < 4.5) e.bg = `Fond trop foncé (${fmt(rb)}:1, minimum 4,5:1) : les textes gris seraient difficiles à lire. Choisissez un fond plus clair.`;
  const rp = Math.min(ratio(t.primary, '#FFFFFF'), ratio(t.primary, t.bg));
  if (rp < 4.5) e.primary = `Couleur principale trop claire (${fmt(rp)}:1, minimum 4,5:1) : le texte blanc des boutons et les liens seraient difficiles à lire. Choisissez une couleur plus foncée.`;
  return e;
}
const themeIssue = computed(() => themeIssues(th.value));
const isDefaultTheme = computed(() => th.value.primary === d.value.theme_defaults.primary && th.value.bg === d.value.theme_defaults.bg);
function resetTheme() { v.theme[tab.value] = { ...d.value.theme_defaults }; }
const previewStyle = (b) => { const c = color(b); return b.style === 'outline' ? { color: c, border: '2px solid ' + c, background: '#fff' } : { background: c, color: onColor(c) }; };

function toLocal(iso) { const t = new Date(iso); return new Date(t.getTime() - t.getTimezoneOffset() * 60000).toISOString().slice(0, 16); }
function snapshot() {
  return JSON.parse(JSON.stringify(v));
}
function fill(x) {
  v.features = Object.fromEntries(x.features.map((f) => [f.key, f.enabled]));
  v.buttons = Object.fromEntries(x.buttons.map((b) => [b.key, { visible: b.visible, label: b.label || '', color: b.color || b.default_color }]));
  v.texts = Object.fromEntries(x.texts.map((t) => [t.key, t.value || '']));
  v.banner = { ...x.banner, apps: [...x.banner.apps], until: x.banner.until ? x.banner.until.slice(0, 16) : '' };
  v.contacts = { phone: x.contacts.phone || '', whatsapp: x.contacts.whatsapp || '', email: x.contacts.email || '' };
  v.audience = Object.fromEntries(x.features.map((f) => [f.key, f.audience || 'all']));
  v.audienceCities = Object.fromEntries(x.features.map((f) => [f.key, [...(f.audience_cities || [])]]));
  v.update = Object.fromEntries(Object.keys(x.apps).map((a) => [a, { min_build: x.update[a].min_build, recommended_build: x.update[a].recommended_build, message: x.update[a].message || '' }]));
  v.maintenance = Object.fromEntries(Object.keys(x.apps).map((a) => [a, { enabled: x.maintenance[a].enabled, message: x.maintenance[a].message || '', until: x.maintenance[a].until ? toLocal(x.maintenance[a].until) : '' }]));
  v.testersText = (x.testers || []).join('\n');
  v.theme = Object.fromEntries(Object.keys(x.apps).map((a) => [a, { primary: x.theme[a]?.primary || x.theme_defaults.primary, bg: x.theme[a]?.bg || x.theme_defaults.bg }]));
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
  const aud = (k) => (v.audience[k] === 'testers' ? 'comptes de test uniquement (essai)' : v.audience[k] === 'cities' ? 'villes : ' + (v.audienceCities[k] || []).join(', ') : 'tout le monde');
  d.value.features.forEach((f) => (v.audience[f.key] !== o.audience[f.key] || (v.audience[f.key] === 'cities' && JSON.stringify(v.audienceCities[f.key]) !== JSON.stringify(o.audienceCities[f.key]))) && out.push(`${f.label} : ${aud(f.key)}`));
  if (v.testersText !== o.testersText) out.push(`Comptes de test : ${testersList.value.length}`);
  Object.keys(d.value.apps).forEach((a) => {
    const u = v.update[a], pu = o.update[a], m = v.maintenance[a], pm = o.maintenance[a];
    if (Number(u.min_build) !== Number(pu.min_build)) out.push(`⚠ Version minimale (${app(a)}) : ${Number(u.min_build) || 'aucune'}${Number(u.min_build) ? ' — les versions plus anciennes seront bloquées' : ''}`);
    if (Number(u.recommended_build) !== Number(pu.recommended_build)) out.push(`Version conseillée (${app(a)}) : ${Number(u.recommended_build) || 'aucune'}`);
    if (u.message !== pu.message) out.push(`Message de mise à jour (${app(a)}) modifié`);
    if (m.enabled !== pm.enabled) out.push(m.enabled ? `⚠ Maintenance (${app(a)}) : ACTIVÉE — application bloquée sauf comptes de test` : `Maintenance (${app(a)}) : terminée`);
    else if (m.message !== pm.message || m.until !== pm.until) out.push(`Maintenance (${app(a)}) : message ou fin modifiés`);
  });
  Object.keys(d.value.apps).forEach((a) => {
    const n = v.theme[a], p = o.theme[a];
    if (n.primary !== p.primary) out.push(`Couleur principale (${app(a)}) : ${n.primary}`);
    if (n.bg !== p.bg) out.push(`Fond des écrans (${app(a)}) : ${n.bg}`);
  });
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
    audience: { ...v.audience },
    audience_cities: Object.fromEntries(Object.entries(v.audience).filter(([, a]) => a === 'cities').map(([k]) => [k, [...(v.audienceCities[k] || [])]])),
    testers: testersList.value,
    update: Object.fromEntries(Object.entries(v.update).map(([a, u]) => [a, { min_build: Number(u.min_build) || 0, recommended_build: Number(u.recommended_build) || 0, message: u.message.trim() || null }])),
    maintenance: Object.fromEntries(Object.entries(v.maintenance).map(([a, m]) => [a, { enabled: m.enabled, message: m.message.trim() || null, until: m.until ? new Date(m.until).toISOString() : null }])),
    theme: Object.fromEntries(Object.entries(v.theme).map(([a, t]) => [a, { primary: t.primary, bg: t.bg }])),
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
.swatch.light { box-shadow: 0 0 0 1px #9aa0ae; }
.swatch.light[aria-checked='true'] { box-shadow: 0 0 0 3px var(--primary); }
.theme-grid { display: grid; grid-template-columns: minmax(0, 1fr) 260px; gap: 20px; align-items: start; }
.phone { border: 8px solid #191B26; border-radius: 26px; overflow: hidden; min-height: 380px; font-size: 13px; }
.ph-bar { display: flex; justify-content: space-between; align-items: center; background: #fff; color: #191B26; font-weight: 700; padding: 12px 14px; border-bottom: 1px solid #E1E4EC; }
.ph-dot { width: 12px; height: 12px; border-radius: 50%; }
.ph-body { display: flex; flex-direction: column; gap: 10px; padding: 14px; }
.ph-card { display: flex; flex-direction: column; gap: 8px; background: #fff; border: 1px solid #E1E4EC; border-radius: 12px; padding: 10px; }
.ph-chip { align-self: flex-start; border-radius: 999px; padding: 2px 10px; font-size: 11px; font-weight: 700; }
.ph-input { border: 2px solid; border-radius: 8px; padding: 6px 8px; font-size: 12px; color: #626777; background: #fff; }
.ph-switch { display: inline-flex; justify-content: flex-end; width: 30px; height: 18px; border-radius: 9px; padding: 2px; box-sizing: border-box; }
.ph-switch i { width: 14px; height: 14px; border-radius: 50%; background: #fff; }
.ph-btn { display: flex; justify-content: center; align-items: center; min-height: 40px; border-radius: 999px; font-weight: 800; }
@media (max-width: 720px) { .theme-grid { grid-template-columns: 1fr; } }
</style>
