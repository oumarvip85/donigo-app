<template>
  <div v-if="!net.online" class="offline" role="status">Hors connexion : les données affichées peuvent être anciennes. Vos saisies sont conservées.</div>
  <RouterView v-if="route.meta.public" />
  <div v-else-if="session.user" class="shell">
    <nav id="sidebar" :class="['sidebar', { open: menu }]" aria-label="Navigation principale">
      <div class="row between">
        <div class="brand"><img class="brand-logo" src="/logo/donigo-horizontal-couleur.svg" :alt="session.brand" width="117" height="32" /></div>
        <button v-if="menu" class="btn btn-i" aria-label="Fermer le menu" @click="menu = false"><Icon n="close" /></button>
      </div>
      <template v-for="sec in nav" :key="sec.label">
        <div v-if="sec.label && sec.items.some(i => can(i.perm))" class="nav-section">{{ sec.label }}</div>
        <template v-for="i in sec.items" :key="i.to">
          <RouterLink v-if="can(i.perm)" :to="i.to" class="nav-link" @click="menu = false">
            <span>{{ i.label }}</span><span v-if="i.count && counts[i.count]" class="nav-count">{{ counts[i.count] }}</span>
          </RouterLink>
        </template>
      </template>
      <div class="sidebar-foot stack">
        <div><strong>{{ session.user.name }}</strong><div class="muted small">{{ session.user.role }}</div></div>
        <Btn kind="o" sm :loading="leaving" @click="logout">Se déconnecter</Btn>
      </div>
    </nav>
    <div v-if="menu" class="overlay" style="z-index:54" @click="menu = false"></div>
    <div class="main">
      <header class="topbar">
        <button class="btn btn-i hamburger" aria-label="Ouvrir le menu" aria-controls="sidebar" :aria-expanded="menu" @click="menu = true"><Icon n="menu" /></button>
        <div class="title">
          <div class="crumbs"><RouterLink to="/admin/vue-ensemble">Administration</RouterLink><template v-if="route.meta.parent"> / <RouterLink :to="route.meta.parent[1]">{{ route.meta.parent[0] }}</RouterLink></template></div>
          <h1>{{ route.meta.title }}</h1>
        </div>
        <div class="search" role="search">
          <label for="gsearch" class="sr-only">Rechercher</label>
          <input id="gsearch" v-model="q" type="search" placeholder="Rechercher (partenaire, référence, ticket…)" autocomplete="off" @input="doSearch" @keydown.escape="results = []" />
          <div v-if="results.length" class="search-results">
            <RouterLink v-for="r in results" :key="r.to" :to="'/admin' + r.to" @click="results = []; q = ''"><span class="muted small">{{ r.type }}</span><br />{{ r.label }}</RouterLink>
          </div>
        </div>
        <div style="position:relative">
          <button class="btn btn-i" :aria-label="'Notifications, ' + unread + ' non lues'" @click="toggleNotif"><Icon n="bell" /><span v-if="unread" class="dot">{{ unread }}</span></button>
          <div v-if="notifOpen" class="search-results" style="right:0;left:auto;width:340px">
            <div class="row between" style="padding:10px 14px"><strong>Notifications</strong><Btn kind="t" sm @click="readAll">Tout marquer lu</Btn></div>
            <div v-if="!notifs.length" class="empty small">Aucune notification.</div>
            <RouterLink v-for="n in notifs" :key="n.id" :to="n.link || '/admin/vue-ensemble'" :style="n.read_at ? '' : 'background:var(--primary-soft)'" @click="readOne(n)">
              <strong>{{ n.title }}</strong><div class="small muted">{{ fmt.dt(n.created_at) }}</div>
            </RouterLink>
          </div>
        </div>
        <div class="muted small today" style="white-space:nowrap">{{ today }}</div>
      </header>
      <main class="content">
        <div v-if="route.meta.perm && !can(route.meta.perm)" class="card empty" role="alert">
          <h2>Accès refusé</h2><p>Votre rôle ne permet pas d'ouvrir cette page.</p><Btn kind="o" to="/admin/vue-ensemble">Retour à la vue d'ensemble</Btn>
        </div>
        <RouterView v-else :key="route.fullPath" />
      </main>
    </div>
  </div>
  <div v-if="toast.msg" :class="['toast', { error: toast.error }]" role="status" aria-live="polite">{{ toast.msg }}</div>
</template>

<script setup>
import { ref, onMounted, onBeforeUnmount, computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { get, post, net, fmt } from './api.js';
import { session, can, toast, Btn, Icon } from './ui.js';

const route = useRoute();
const router = useRouter();
const menu = ref(false);
const leaving = ref(false);
const q = ref('');
const results = ref([]);
const unread = ref(0);
const notifs = ref([]);
const notifOpen = ref(false);
const counts = ref({});
const today = computed(() => new Date().toLocaleDateString('fr-FR', { timeZone: 'Africa/Abidjan', weekday: 'short', day: 'numeric', month: 'short' }));

const nav = [
  { label: '', items: [{ label: "Vue d'ensemble", to: '/admin/vue-ensemble', perm: 'dashboard.read' }] },
  { label: 'Partenaires', items: [{ label: 'Flottes', to: '/admin/partenaires', perm: 'partners.read' }, { label: 'Approbations', to: '/admin/approbations', perm: 'partners.read', count: 'approvals' }] },
  { label: 'Réseau', items: [{ label: 'Livreurs', to: '/admin/livreurs', perm: 'couriers.read' }, { label: 'Expéditeurs', to: '/admin/expediteurs', perm: 'shippers.read' }, { label: 'Livraisons', to: '/admin/livraisons', perm: 'shipments.read' }] },
  { label: 'Finance', items: [{ label: 'Offres', to: '/admin/offres', perm: 'plans.read' }, { label: 'Reversements', to: '/admin/reversements', perm: 'payouts.read' }, { label: 'Rapprochement', to: '/admin/rapprochement', perm: 'reconciliation.read' }] },
  { label: 'Assistance', items: [{ label: 'Litiges', to: '/admin/litiges', perm: 'disputes.read', count: 'disputes' }, { label: 'Tickets', to: '/admin/tickets', perm: 'tickets.read', count: 'tickets' }, { label: 'Diffusion', to: '/admin/diffusion', perm: 'broadcasts.read' }] },
  { label: 'Configuration', items: [
    { label: 'Véhicules et prix minimum', to: '/admin/vehicules-tarifs', perm: 'catalog.manage' }, { label: 'Tailles', to: '/admin/gabarits', perm: 'templates.read' }, { label: 'Promotions', to: '/admin/promotions', perm: 'promotions.read' }, { label: 'Équipe', to: '/admin/equipe', perm: 'team.read' },
    { label: 'Journal', to: '/admin/journal', perm: 'audit.read' }, { label: 'Système', to: '/admin/systeme', perm: 'system.read' }, { label: 'Paramètres', to: '/admin/parametres', perm: 'settings.read' }, { label: 'Applications', to: '/admin/applications', perm: 'settings.read' }, { label: 'Intégrations', to: '/admin/integrations', perm: 'settings.read' }, { label: 'Place de marché', to: '/admin/place-de-marche', perm: 'shipments.read' }, { label: 'Suivi en direct', to: '/admin/suivi-direct', perm: 'shipments.read' }] },
];

let st;
function doSearch() {
  clearTimeout(st);
  st = setTimeout(async () => { try { results.value = q.value.length > 1 ? (await get('/platform/search?q=' + encodeURIComponent(q.value))).data : []; } catch { results.value = []; } }, 250);
}
async function loadNotif() {
  if (!session.user) return;
  try {
    const r = await get('/platform/notifications'); unread.value = r.unread; notifs.value = r.data;
    if (can('dashboard.read')) { const d = await get('/platform/dashboard'); counts.value = d.alerts; }
  } catch {}
}
function toggleNotif() { notifOpen.value = !notifOpen.value; }
async function readAll() { await post('/platform/notifications/read'); loadNotif(); }
async function readOne(n) { notifOpen.value = false; if (!n.read_at) { await post('/platform/notifications/read', { id: n.id }); loadNotif(); } }
async function logout() {
  leaving.value = true;
  try { await post('/platform/logout'); } finally { session.user = null; session.perms = []; leaving.value = false; router.push('/admin/connexion'); }
}
let timer;
onMounted(() => { loadNotif(); timer = setInterval(loadNotif, 60000); });
onBeforeUnmount(() => clearInterval(timer));
</script>
