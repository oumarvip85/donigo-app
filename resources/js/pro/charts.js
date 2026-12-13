// Graphiques SVG légers : une seule échelle, marques fines, survol + tableau accessible.
// Palette catégorielle validée (scripts/validate_palette.js, mode clair) : ordre fixe, jamais cyclé.
import { defineComponent, h, ref } from 'vue';

export const SERIES = ['#4A1640', '#B86E00', '#2458A6'];
export const OTHER = '#8A8F9C';
const nf = (n) => new Intl.NumberFormat('fr-FR').format(n ?? 0).replace(/ | /g, ' ');

function niceMax(v) {
  if (v <= 0) return 1;
  const p = Math.pow(10, Math.floor(Math.log10(v)));
  return [1, 2, 2.5, 5, 10].map((m) => m * p).find((m) => m >= v);
}

/** Courbe + aire (une série), crosshair + infobulle, tableau optionnel. */
export const LineChart = defineComponent({
  props: { points: Array, label: String, height: { type: Number, default: 220 }, fmt: { type: Function, default: nf }, everyLabel: { type: Number, default: 1 } },
  setup(p) {
    const hover = ref(null), table = ref(false);
    return () => {
      const pts = p.points || [];
      const W = 640, H = p.height, L = 40, R = 10, T = 12, B = 26;
      const max = niceMax(Math.max(0, ...pts.map((x) => x.y)));
      const xs = (i) => L + (pts.length <= 1 ? 0 : (i * (W - L - R)) / (pts.length - 1));
      const ys = (v) => T + (H - T - B) * (1 - v / max);
      const line = pts.map((x, i) => (i ? 'L' : 'M') + xs(i).toFixed(1) + ' ' + ys(x.y).toFixed(1)).join(' ');
      const area = pts.length ? line + ` L${xs(pts.length - 1)} ${ys(0)} L${xs(0)} ${ys(0)} Z` : '';
      const ticks = [0, max / 2, max];
      const move = (e) => {
        const r = e.currentTarget.getBoundingClientRect();
        const x = ((e.clientX - r.left) / r.width) * W;
        let i = Math.round(((x - L) / (W - L - R)) * (pts.length - 1));
        hover.value = Math.max(0, Math.min(pts.length - 1, i));
      };
      const hv = hover.value !== null ? pts[hover.value] : null;
      return h('div', { class: 'chart' }, [
        h('svg', { viewBox: `0 0 ${W} ${H}`, role: 'img', 'aria-label': p.label, onMousemove: move, onMouseleave: () => (hover.value = null) }, [
          ...ticks.map((t) => h('g', [h('line', { x1: L, x2: W - R, y1: ys(t), y2: ys(t), stroke: '#E1E4EC', 'stroke-width': 1 }), h('text', { x: L - 6, y: ys(t) + 4, 'text-anchor': 'end', 'font-size': 11, fill: '#626777' }, nf(t))])),
          ...pts.map((x, i) => (i % p.everyLabel === 0 ? h('text', { x: xs(i), y: H - 8, 'text-anchor': 'middle', 'font-size': 11, fill: '#626777' }, x.x) : null)),
          h('path', { d: area, fill: '#4A1640', 'fill-opacity': 0.12 }),
          h('path', { d: line, fill: 'none', stroke: '#4A1640', 'stroke-width': 2, 'stroke-linejoin': 'round' }),
          hv ? h('line', { x1: xs(hover.value), x2: xs(hover.value), y1: T, y2: ys(0), stroke: '#626777', 'stroke-dasharray': '3 3' }) : null,
          hv ? h('circle', { cx: xs(hover.value), cy: ys(hv.y), r: 5, fill: '#4A1640', stroke: '#fff', 'stroke-width': 2 }) : null,
        ]),
        hv ? h('div', { class: 'tip', style: { left: (xs(hover.value) / W) * 100 + '%', top: (ys(hv.y) / H) * 100 + '%' } }, [h('strong', hv.x), ' : ' + p.fmt(hv.y)]) : null,
        h('button', { type: 'button', class: 'btn btn-t sm', onClick: () => (table.value = !table.value) }, table.value ? 'Masquer le tableau' : 'Voir le tableau'),
        table.value ? h('div', { class: 'table-wrap' }, h('table', { class: 't' }, [h('thead', h('tr', [h('th', 'Période'), h('th', { class: 'right' }, 'Valeur')])), h('tbody', pts.map((x) => h('tr', [h('td', x.x), h('td', { class: 'right num' }, p.fmt(x.y))])))])) : null,
      ]);
    };
  },
});

/** Anneau : ≤ 3 catégories nommées + « Autre », légende + valeurs, segments séparés. */
export const Donut = defineComponent({
  props: { items: Array, label: String, fmt: { type: Function, default: nf } },
  setup(p) {
    const hover = ref(null);
    return () => {
      const sorted = [...(p.items || [])].filter((x) => x.value > 0);
      const main = sorted.slice(0, 3), rest = sorted.slice(3).reduce((a, x) => a + x.value, 0);
      const items = main.map((x, i) => ({ ...x, color: SERIES[i] })).concat(rest ? [{ label: 'Autre', value: rest, color: OTHER }] : []);
      const total = items.reduce((a, x) => a + x.value, 0);
      if (!total) return h('div', { class: 'empty small' }, 'Aucune donnée sur la période.');
      const R = 60, r = 40, C = 80;
      let a0 = -Math.PI / 2;
      const arcs = items.map((x, i) => {
        const a1 = a0 + (x.value / total) * Math.PI * 2 - (items.length > 1 ? 0.03 : 0);
        const large = a1 - a0 > Math.PI ? 1 : 0;
        const pt = (rad, a) => [C + rad * Math.cos(a), C + rad * Math.sin(a)];
        const d = items.length === 1
          ? `M${C - R} ${C} a${R} ${R} 0 1 0 ${2 * R} 0 a${R} ${R} 0 1 0 ${-2 * R} 0 M${C - r} ${C} a${r} ${r} 0 1 1 ${2 * r} 0 a${r} ${r} 0 1 1 ${-2 * r} 0`
          : `M${pt(R, a0)} A${R} ${R} 0 ${large} 1 ${pt(R, a1)} L${pt(r, a1)} A${r} ${r} 0 ${large} 0 ${pt(r, a0)} Z`;
        a0 = a1 + (items.length > 1 ? 0.03 : 0);
        return h('path', { d, fill: x.color, 'fill-rule': 'evenodd', opacity: hover.value === null || hover.value === i ? 1 : 0.45, onMouseenter: () => (hover.value = i), onMouseleave: () => (hover.value = null) }, [h('title', `${x.label} : ${p.fmt(x.value)} (${Math.round((100 * x.value) / total)} %)`)]);
      });
      const hv = hover.value !== null ? items[hover.value] : null;
      return h('div', { class: 'row', style: 'align-items:center;gap:16px' }, [
        h('svg', { viewBox: '0 0 160 160', width: 160, height: 160, role: 'img', 'aria-label': p.label }, [...arcs,
          h('text', { x: C, y: C - 2, 'text-anchor': 'middle', 'font-size': 18, 'font-weight': 700, fill: '#191B26' }, p.fmt(hv ? hv.value : total)),
          h('text', { x: C, y: C + 16, 'text-anchor': 'middle', 'font-size': 11, fill: '#626777' }, hv ? hv.label : 'Total')]),
        h('ul', { class: 'stack', style: 'list-style:none;padding:0;margin:0;gap:6px' }, items.map((x) => h('li', { class: 'legend' }, [h('span', [h('i', { style: { background: x.color } }), x.label]), h('strong', { class: 'num' }, `${p.fmt(x.value)} · ${Math.round((100 * x.value) / total)} %`)]))),
      ]);
    };
  },
});

/** Barres horizontales (une couleur, libellé + valeur directs). */
export const Bars = defineComponent({
  props: { items: Array, fmt: { type: Function, default: nf } },
  setup: (p) => () => {
    const max = Math.max(1, ...(p.items || []).map((x) => x.value));
    if (!p.items?.length) return h('div', { class: 'empty small' }, 'Aucune donnée sur la période.');
    return h('div', { class: 'stack', style: 'gap:8px' }, p.items.map((x) => h('div', { class: 'hbar', title: `${x.label} : ${p.fmt(x.value)}` }, [
      h('span', x.label), h('div', { class: 'track' }, h('div', { class: 'fill', style: { width: Math.max(2, (100 * x.value) / max) + '%' } })), h('span', { class: 'num right' }, p.fmt(x.value)),
    ])));
  },
});
