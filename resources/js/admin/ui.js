// Composants transverses de la console (boutons, champs, tableaux, états, modales, badges).
import { defineComponent, h, ref, computed, watch, onMounted, onBeforeUnmount, reactive } from 'vue';
import { RouterLink } from 'vue-router';
import { get as apiGet, qs as apiQs } from './api.js';

export const session = reactive({ user: null, perms: [], brand: document.getElementById('app')?.dataset.brand || 'Livraison' });
export const can = (p) => session.perms.includes(p);

export const toast = reactive({ msg: '', error: false, t: null });
export function notify(msg, error = false) {
  clearTimeout(toast.t);
  toast.msg = msg; toast.error = error;
  toast.t = setTimeout(() => (toast.msg = ''), error ? 7000 : 4000);
}

const STATUS = {
  // partenaires
  draft: ['Brouillon', 'muted'], pending: ['En attente', 'warn'], needs_info: ['Compléments demandés', 'warn'], approved: ['Actif', 'success'],
  rejected: ['Refusé', 'error'], suspended: ['Suspendu', 'error'],
  // reversements
  prepared: ['Préparé', 'warn'], processing: ['En traitement', 'info'], paid: ['Versé', 'success'], cancelled: ['Annulé', 'muted'],
  // rapprochement
  reconciled: ['Rapproché', 'success'], discrepancy: ['Écart', 'error'],
  // litiges / tickets
  open: ['Ouvert', 'warn'], awaiting_info: ['Éléments demandés', 'info'], resolved: ['Résolu', 'success'],
  // diffusion
  scheduled: ['Programmée', 'info'], sending: ['Envoi en cours', 'info'], sent: ['Envoyée', 'success'], failed: ['Échec', 'error'],
  // santé
  ok: ['Opérationnel', 'success'], degraded: ['Dégradé', 'warn'], down: ['Indisponible', 'error'], unknown: ['Inconnu', 'muted'], partial: ['Partiel', 'warn'],
  // divers
  active: ['Actif', 'success'], disabled: ['Désactivé', 'muted'], expired: ['Expiré', 'muted'], exhausted: ['Épuisé', 'warn'], revoked: ['Révoqué', 'muted'],
  issued: ['Émise', 'info'], overdue: ['En retard', 'error'], not_configured: ['Non configuré', 'muted'], configured: ['Configuré, non vérifié', 'warn'],
  success: ['Succès', 'success'], failure: ['Échec', 'error'],
  // livraisons
  DRAFT: ['Brouillon', 'muted'], QUOTED: ['Devis', 'muted'], AWAITING_PAYMENT: ['En attente de paiement', 'warn'], CONFIRMED: ['Recherche livreur', 'warn'], SEARCHING: ['Recherche livreur', 'warn'],
  ASSIGNED: ['Assigné', 'info'], EN_ROUTE_PICKUP: ['En collecte', 'info'], ARRIVED_PICKUP: ['En collecte', 'info'], COLLECTED: ['Collecté', 'primary'], EN_ROUTE_DROPOFF: ['En livraison', 'primary'],
  ARRIVED_DROPOFF: ['En livraison', 'primary'], DELIVERED: ['Livré', 'success'], FAILED_ATTEMPT: ['Tentative échouée', 'warn'], RESCHEDULED: ['Relivraison programmée', 'info'],
  RETURN_PENDING: ['Retour en cours', 'warn'], RETURNING: ['Retour en cours', 'warn'], RETURNED: ['Retourné', 'muted'], CANCELLED: ['Annulé', 'error'],
  // priorités
  // console entreprise (D)
  in_progress: ['En cours', 'info'], requested: ['Demandé', 'warn'], remitted: ['Remis', 'info'], expected: ['Attendu', 'muted'], collected: ['Encaissé', 'warn'],
  correction: ['Correction demandée', 'warn'], on_hold: ['En attente', 'warn'], visible: ['Visible', 'success'], hidden: ['Masqué', 'muted'], restricted: ['Restreint', 'error'],
  assigned: ['Attribuée', 'info'], done: ['Terminée', 'success'], escalated: ['Escaladée', 'info'], superseded: ['Remplacée', 'muted'], settled: ['Reversé', 'success'], online: ['En ligne', 'success'], offline: ['Hors ligne', 'muted'],
  searching: ['Recherche', 'warn'], matched: ['Attribuée', 'success'],
  // livreurs (D43)
  submitted: ['Pièces déposées', 'info'], missing: ['Pièces manquantes', 'muted'], declined: ['Refusée', 'muted'], accepted: ['Acceptée', 'success'],
  low: ['Basse', 'muted'], normal: ['Normale', 'info'], high: ['Haute', 'warn'], urgent: ['Urgente', 'error'],
};
export const statusLabel = (s) => (STATUS[s] || [s])[0];

export const Badge = defineComponent({
  props: { s: String, label: String },
  setup: (p) => () => {
    const [l, k] = STATUS[p.s] || [p.s || '—', 'muted'];
    return h('span', { class: 'badge b-' + k }, p.label || l);
  },
});

export const Btn = defineComponent({
  props: { kind: { type: String, default: 'o' }, loading: Boolean, disabled: Boolean, to: [String, Object], sm: Boolean, type: { type: String, default: 'button' }, label: String },
  emits: ['click'],
  setup(p, { slots, emit, attrs }) {
    return () => {
      const cls = ['btn', 'btn-' + p.kind, p.sm && 'sm'];
      if (p.to && !p.disabled) return h(RouterLink, { to: p.to, class: cls, 'aria-label': p.label, onClick: (e) => e.stopPropagation() }, slots.default);
      return h('button', { type: p.type, class: cls, disabled: p.disabled || p.loading, 'aria-busy': p.loading ? 'true' : undefined, 'aria-label': p.label, onClick: (e) => { e.stopPropagation(); emit('click', e); } },
        [p.loading ? h('span', { class: 'spinner', 'aria-hidden': 'true' }) : null, slots.default?.()]);
    };
  },
});

let fid = 0;
export const Field = defineComponent({
  props: { label: String, modelValue: [String, Number, null], type: { type: String, default: 'text' }, error: [String, Array], help: String, options: Array, required: Boolean, rows: Number, placeholder: String, autocomplete: String, inputmode: String, min: [String, Number], max: [String, Number], step: [String, Number], disabled: Boolean },
  emits: ['update:modelValue'],
  setup(p, { emit }) {
    const id = 'f' + ++fid;
    return () => {
      const err = Array.isArray(p.error) ? p.error[0] : p.error;
      const common = { id, value: p.modelValue ?? '', required: p.required, disabled: p.disabled, 'aria-invalid': err ? 'true' : undefined, 'aria-describedby': err ? id + 'e' : p.help ? id + 'h' : undefined,
        onInput: (e) => emit('update:modelValue', p.type === 'number' ? (e.target.value === '' ? null : Number(e.target.value)) : e.target.value) };
      let input;
      if (p.options) input = h('select', { ...common, onChange: common.onInput, onInput: undefined }, [h('option', { value: '' }, p.placeholder || '— Choisir —'), ...p.options.map((o) => h('option', { value: o.value, selected: String(o.value) === String(p.modelValue ?? '') }, o.label))]);
      else if (p.type === 'textarea') input = h('textarea', { ...common, rows: p.rows || 4, placeholder: p.placeholder });
      else input = h('input', { ...common, type: p.type, placeholder: p.placeholder, autocomplete: p.autocomplete, inputmode: p.inputmode, min: p.min, max: p.max, step: p.step });
      return h('div', { class: ['field', err && 'invalid'] }, [
        h('label', { for: id }, [p.label, p.required ? h('span', { 'aria-hidden': 'true', style: 'color:var(--error)' }, ' *') : null]),
        input,
        p.help && !err ? h('div', { class: 'help', id: id + 'h' }, p.help) : null,
        err ? h('div', { class: 'err', id: id + 'e', role: 'alert' }, err) : null,
      ]);
    };
  },
});

export const Switch = defineComponent({
  props: { modelValue: Boolean, label: String, disabled: Boolean },
  emits: ['update:modelValue'],
  setup: (p, { emit }) => () => h('label', { class: 'row', style: 'gap:10px;cursor:pointer' }, [
    h('span', { class: 'switch' }, [h('input', { type: 'checkbox', role: 'switch', checked: p.modelValue, disabled: p.disabled, 'aria-label': p.label, onChange: (e) => emit('update:modelValue', e.target.checked) }), h('span')]),
    h('span', p.label),
  ]),
});

export const Chips = defineComponent({
  props: { modelValue: [String, Array, null], options: Array, multi: Boolean, label: String },
  emits: ['update:modelValue'],
  setup(p, { emit }) {
    const on = (v) => (p.multi ? (p.modelValue || []).includes(v) : (p.modelValue ?? '') === v);
    const toggle = (v) => {
      if (p.multi) { const cur = [...(p.modelValue || [])]; const i = cur.indexOf(v); i >= 0 ? cur.splice(i, 1) : cur.push(v); emit('update:modelValue', cur); }
      else emit('update:modelValue', on(v) && v !== '' ? '' : v);
    };
    return () => h('div', { class: 'chips', role: 'group', 'aria-label': p.label }, p.options.map((o) => h('button', { type: 'button', class: 'chip', 'aria-pressed': on(o.value) ? 'true' : 'false', onClick: () => toggle(o.value) }, o.label)));
  },
});

export const Kpi = defineComponent({
  props: { label: String, value: [String, Number, null], hint: String, loading: Boolean },
  setup: (p) => () => h('div', { class: 'card kpi' }, [h('div', { class: 'label' }, p.label), p.loading ? h('div', { class: 'skel', style: 'height:30px;width:60%;margin-top:10px' }) : h('div', { class: 'value' }, p.value ?? '—'), p.hint ? h('div', { class: 'hint' }, p.hint) : null]),
});

const icons = {
  box: 'M21 8l-9-5-9 5v8l9 5 9-5V8zM3 8l9 5 9-5M12 13v8',
  bell: 'M18 8a6 6 0 10-12 0c0 7-3 9-3 9h18s-3-2-3-9M13.7 21a2 2 0 01-3.4 0',
  menu: 'M3 6h18M3 12h18M3 18h18', close: 'M6 6l12 12M18 6L6 18', eye: 'M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12zM12 15a3 3 0 100-6 3 3 0 000 6z',
  dots: 'M12 6h.01M12 12h.01M12 18h.01', clip: 'M21 12l-9 9a6 6 0 01-8-8l9-9a4 4 0 016 6l-9 9a2 2 0 01-3-3l8-8', trash: 'M3 6h18M8 6V4h8v2M6 6l1 14h10l1-14',
  alert: 'M12 9v4M12 17h.01M10.3 3.9L1.8 18a2 2 0 001.7 3h17a2 2 0 001.7-3L13.7 3.9a2 2 0 00-3.4 0z', refresh: 'M23 4v6h-6M1 20v-6h6M3.5 9a9 9 0 0115-3.4L23 10M1 14l4.5 4.4A9 9 0 0020.5 15',
};
export const Icon = defineComponent({
  props: { n: String, size: { type: Number, default: 20 }, label: String },
  setup: (p) => () => h('svg', { width: p.size, height: p.size, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', 'stroke-width': 1.8, 'stroke-linecap': 'round', 'stroke-linejoin': 'round', role: p.label ? 'img' : undefined, 'aria-label': p.label, 'aria-hidden': p.label ? undefined : 'true' }, [h('path', { d: icons[p.n] || icons.box })]),
});

/** Liste générique : chargement (squelettes), vide, erreur + Réessayer, filtre sans résultat + Réinitialiser. */
export const DataTable = defineComponent({
  props: { cols: Array, rows: Array, loading: Boolean, error: String, filtered: Boolean, emptyText: String, rowKey: { type: String, default: 'id' }, clickable: Boolean },
  emits: ['retry', 'reset', 'row'],
  setup(p, { slots, emit }) {
    return () => {
      if (p.error) return h('div', { class: 'empty', role: 'alert' }, [h(Icon, { n: 'alert', size: 32 }), h('p', p.error), h(Btn, { kind: 'o', onClick: () => emit('retry') }, () => 'Réessayer')]);
      if (p.loading && !p.rows?.length) return h('div', { class: 'stack', 'aria-busy': 'true' }, [1, 2, 3, 4].map(() => h('div', { class: 'skel', style: 'height:36px' })));
      if (!p.rows?.length) return h('div', { class: 'empty' }, p.filtered
        ? [h('p', 'Aucun résultat pour ces filtres.'), h(Btn, { kind: 't', onClick: () => emit('reset') }, () => 'Réinitialiser les filtres')]
        : [h(Icon, { n: 'box', size: 40 }), h('p', p.emptyText || 'Aucun élément pour le moment.'), slots.empty?.()]);
      return h('div', { class: 'table-wrap' }, h('table', { class: 't cards' }, [
        h('thead', h('tr', p.cols.map((c) => h('th', { class: c.right && 'right', scope: 'col' }, c.label)))),
        h('tbody', p.rows.map((r) => h('tr', { key: r[p.rowKey], class: p.clickable && 'clickable', onClick: p.clickable ? () => emit('row', r) : undefined },
          p.cols.map((c) => h('td', { class: c.right && 'right', 'data-label': c.label }, slots['c-' + c.key] ? slots['c-' + c.key]({ row: r }) : (c.fmt ? c.fmt(r[c.key], r) : r[c.key] ?? '—')))))),
      ]));
    };
  },
});

export const Pager = defineComponent({
  props: { meta: Object },
  emits: ['page'],
  setup: (p, { emit }) => () => !p.meta || p.meta.last_page <= 1 ? null : h('div', { class: 'row between', style: 'margin-top:12px' }, [
    h('span', { class: 'muted small' }, `Page ${p.meta.page} sur ${p.meta.last_page} — ${p.meta.total} éléments`),
    h('div', { class: 'row' }, [h(Btn, { kind: 'o', sm: true, disabled: p.meta.page <= 1, onClick: () => emit('page', p.meta.page - 1) }, () => 'Précédent'), h(Btn, { kind: 'o', sm: true, disabled: p.meta.page >= p.meta.last_page, onClick: () => emit('page', p.meta.page + 1) }, () => 'Suivant')]),
  ]),
});

export const Modal = defineComponent({
  props: { title: String, wide: Boolean, drawer: Boolean },
  emits: ['close'],
  setup(p, { slots, emit }) {
    const box = ref(null);
    const key = (e) => { if (e.key === 'Escape') emit('close'); };
    onMounted(() => { document.addEventListener('keydown', key); setTimeout(() => box.value?.querySelector('input,select,textarea,button')?.focus(), 30); });
    onBeforeUnmount(() => document.removeEventListener('keydown', key));
    return () => h('div', { class: ['overlay', p.drawer && 'drawer-overlay'], onClick: (e) => e.target === e.currentTarget && emit('close') },
      h('div', { ref: box, class: [p.drawer ? 'drawer' : 'modal', p.wide && 'wide'], role: 'dialog', 'aria-modal': 'true', 'aria-label': p.title }, [
        h('div', { class: 'row between' }, [h('h2', { style: 'margin:0' }, p.title), h('button', { class: 'btn btn-i', 'aria-label': 'Fermer', onClick: () => emit('close') }, h(Icon, { n: 'close' }))]),
        slots.default?.(),
        slots.foot ? h('div', { class: 'modal-foot' }, slots.foot()) : null,
      ]));
  },
});

/** Exécute une action serveur : anti double clic, 409 relecture, 422 par champ, 403 accès refusé. */
export function useAction() {
  const busy = ref(false);
  const errors = ref({});
  async function run(fn, { success, reload } = {}) {
    if (busy.value) return;
    busy.value = true; errors.value = {};
    try {
      const r = await fn();
      if (success) notify(success);
      return r;
    } catch (e) {
      if (e.status === 422) { errors.value = e.fields || {}; notify(e.message, true); }
      else if (e.status === 409) { notify(e.message + ' Les données ont été relues.', true); reload && reload(); }
      else if (e.status === 403) notify('Accès refusé : ' + e.message, true);
      else if (e.status !== 401) notify(e.message, true);
      throw e;
    } finally { busy.value = false; }
  }
  return { busy, errors, run };
}

/** Chargement d'une ressource avec état. */
export function useLoad(fn) {
  const data = ref(null), loading = ref(true), error = ref('');
  async function load() {
    loading.value = true; error.value = '';
    try { data.value = await fn(); } catch (e) { if (e.status !== 401) error.value = e.status === 403 ? 'Accès refusé.' : e.message; } finally { loading.value = false; }
  }
  return { data, loading, error, load };
}

export const Confirm = defineComponent({
  props: { title: String, danger: { type: Boolean, default: true }, confirmLabel: { type: String, default: 'Confirmer' }, busy: Boolean, disabled: Boolean },
  emits: ['close', 'confirm'],
  setup: (p, { slots, emit }) => () => h(Modal, { title: p.title, onClose: () => emit('close') }, {
    default: () => slots.default?.(),
    foot: () => [h(Btn, { kind: 'o', onClick: () => emit('close') }, () => 'Annuler'), h(Btn, { kind: p.danger ? 'r' : 'g', loading: p.busy, disabled: p.disabled, onClick: () => emit('confirm') }, () => p.confirmLabel)],
  }),
});

export { computed, watch, ref, reactive, onMounted, h, defineComponent };

export const Tabs = defineComponent({
  props: { modelValue: String, tabs: Array, label: String },
  emits: ['update:modelValue'],
  setup: (p, { emit }) => () => h('div', { class: 'tabs', role: 'tablist', 'aria-label': p.label }, p.tabs.map((t) => h('button', { type: 'button', role: 'tab', 'aria-selected': p.modelValue === t.value ? 'true' : 'false', onClick: () => emit('update:modelValue', t.value) }, t.label))),
});

/** Liste paginée filtrée liée à l'URL d'API ; filters réactif ; reset ; recharge auto. */
export function useList(path, initial = {}) {
  const filters = reactive({ ...initial });
  const page = ref(1);
  const res = ref(null), loading = ref(true), error = ref('');
  let seq = 0, t;
  async function load() {
    const my = ++seq; loading.value = true; error.value = '';
    try {
      const r = await apiGet(path + apiQs({ ...filters, page: page.value }));
      if (my === seq) res.value = r;
    } catch (e) { if (my === seq && e.status !== 401) error.value = e.status === 403 ? 'Accès refusé.' : e.message; } finally { if (my === seq) loading.value = false; }
  }
  watch(filters, () => { clearTimeout(t); t = setTimeout(() => { page.value = 1; load(); }, 250); }, { deep: true });
  const filtered = computed(() => Object.keys(filters).some((k) => { const v = filters[k], i = initial[k]; return Array.isArray(v) ? v.length && JSON.stringify(v) !== JSON.stringify(i) : v !== '' && v !== null && v !== undefined && v !== i; }));
  function reset() { Object.assign(filters, initial); }
  function go(p) { page.value = p; load(); }
  onMounted(load);
  return { filters, page, res, loading, error, load, filtered, reset, go };
}
