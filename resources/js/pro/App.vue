<template>
  <div v-if="!net.online" class="offline" role="status">Hors connexion : les données affichées peuvent être anciennes. Vos saisies sont conservées.</div>
  <RouterView v-if="route.meta.public" />
  <div v-else-if="session.user" class="shell">
    <nav id="sidebar" :class="['sidebar', { open: menu }]" aria-label="Navigation principale">
      <div class="row between">
        <div class="brand"><span class="logo" aria-hidden="true">{{ company.name?.charAt(0) }}</span>{{ company.name }}</div>
        <button v-if="menu" class="btn btn-i" aria-label="Fermer le menu" @click="menu = false"><Icon n="close" /></button>
      </div>
      <template v-for="sec in nav" :key="sec.label">
        <div v-if="sec.label && sec.items.some(i => can(i.perm))" class="nav-section">{{ sec.label }}</div>
        <template v-for="i in sec.items" :key="i.to">
          <RouterLink v-if="can(i.perm)" :to="i.to" class="nav-link" @click="menu = false">
            <span>{{ i.label }}</span><span v-if="i.count && todo[i.count]" class="nav-count">{{ todo[i.count] }}</span>
          </RouterLink>
        </template>
      </template>
      <div class="sidebar-foot stack">
        <div><strong>{{ session.user.name }}</strong><div class="muted small">{{ session.user.role }}</div></div>
        <Field v-if="session.user.companies.length > 1" v-model="switchTo" label="Changer d'entreprise" :options="session.user.companies.filter(c => c.id !== company.id).map(c => ({ value: c.id, label: c.name }))" @update:model-value="switchCompany" />
        <Btn kind="o" sm :loading="leaving" @click="logout">Se déconnecter</Btn>
      </div>
    </nav>
    <div v-if="menu" class="overlay" style="z-index:54" @click="menu = false"></div>
    <div class="main">
      <header class="topbar">
        <button class="btn btn-i hamburger" aria-label="Ouvrir le menu" aria-controls="sidebar" :aria-expanded="menu" @click="menu = true"><Icon n="menu" /></button>
        <div class="title">
          <div class="crumbs"><RouterLink to="/pro/vue-ensemble">{{ company.name }}</RouterLink><template v-if="route.meta.parent"> / <RouterLink :to="route.meta.parent[1]">{{ route.meta.parent[0] }}</RouterLink></template></div>
          <h1>{{ route.meta.title }}</h1>
        </div>
        <div class="search" role="search">
          <label for="gsearch" class="sr-only">Rechercher</label>
          <input id="gsearch" v-model="q" type="search" placeholder="Rechercher (référence, livreur, incident…)" autocomplete="off" @input="doSearch" @keydown.escape="results = []" />
          <div v-if="results.length" class="search-results">
            <RouterLink v-for="r in results" :key="r.to" :to="'/pro' + r.to" @click="results = []; q = ''"><span class="muted small">{{ r.type }}</span><br />{{ r.label }}</RouterLink>
          </div>
          <div v-else-if="q.length > 1 && searched" class="search-results"><div class="empty small">Aucun résultat.</div></div>
        </div>
        <div style="position:relative">
          <button class="btn btn-i" :aria-label="'Notifications, ' + unread + ' non lues'" :aria-expanded="notifOpen" @click="notifOpen = !notifOpen"><Icon n="bell" /><span v-if="unread" class="dot">{{ unread }}</span></button>
          <div v-if="notifOpen" class="search-results" style="right:0;left:auto;width:340px">
            <div class="row between" style="padding:10px 14px"><strong>Notifications</strong><Btn kind="t" sm @click="readAll">Tout marquer lu</Btn></div>
            <div v-if="!notifs.length" class="empty small">Aucune notification.</div>
            <RouterLink v-for="n in notifs" :key="n.id" :to="n.link || '/pro/vue-ensemble'" :style="n.read_at ? '' : 'background:var(--primary-soft)'" @click="readOne(n)">
              <strong>{{ n.title }}</strong><div v-if="n.body" class="small">{{ n.body }}</div><div class="small muted">{{ fmt.dt(n.created_at) }}</div>
            </RouterLink>
          </div>
        </div>
        <div class="muted small today" style="white-space:nowrap">{{ today }}</div>
      </header>
      <main class="content">
        <div v-if="company.status === 'suspended'" class="alert alert-warn" role="status">Entreprise suspendue par la plateforme : mode continuité. Les nouvelles missions sont bloquées ; le suivi des missions actives, incidents, encaissements et reversements reste possible.</div>
        <div v-if="route.meta.perm && !can(route.meta.perm)" class="card empty" role="alert">
          <h2>Accès refusé</h2><p>Votre rôle ne permet pas d'ouvrir cette page.</p><Btn kind="o" to="/pro/vue-ensemble">Retour à la vue d'ensemble</Btn>
        </div>
        <RouterView v-else :key="route.path" />
      </main>
    </div>
  </div>
  <div v-if="toast.msg" :class="['toast', { error: toast.error }]" role="status" aria-live="polite">{{ toast.msg }}</div>
</template>

<script setup>
import { ref, onMounted, onBeforeUnmount, computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { get, post, net, fmt } from '../admin/api.js';
import { session, can, toast, notify, Btn, Icon, Field } from '../admin/ui.js';

const route = useRoute();
const router = useRouter();
const menu = ref(false), leaving = ref(false), q = ref(''), results = ref([]), searched = ref(false);
const unread = ref(0), notifs = ref([]), notifOpen = ref(false), todo = ref({}), switchTo = ref('');
const company = computed(() => session.user?.company || {});
const today = computed(() => new Date().toLocaleDateString('fr-FR', { timeZone: 'Africa/Abidjan', weekday: 'short', day: 'numeric', month: 'short' }));

const nav = [
  { label: 'Opérations', items: [
    { label: "Vue d'ensemble", to: '/pro/vue-ensemble', perm: 'dashboard.read' }, { label: 'Carte en direct', to: '/pro/carte', perm: 'dashboard.read' },
    { label: 'Missions', to: '/pro/missions', perm: 'missions.read', count: 'unassigned' }, { label: 'Incidents', to: '/pro/incidents', perm: 'incidents.read', count: 'incidents' },
    { label: 'Tournées', to: '/pro/tournees', perm: 'tours.read' }] },
  { label: 'Flotte', items: [
    { label: 'Livreurs', to: '/pro/livreurs', perm: 'couriers.read', count: 'validations' }, { label: 'Zones et tarifs', to: '/pro/zones', perm: 'pricing.read' }, { label: 'Services', to: '/pro/services', perm: 'pricing.read' }] },
  { label: 'Clients', items: [
    { label: 'Entreprises', to: '/pro/commercants', perm: 'merchants.read', count: 'merchants' }, { label: 'Expéditeurs', to: '/pro/expediteurs', perm: 'shippers.read' },
    { label: 'Réclamations', to: '/pro/reclamations', perm: 'claims.read', count: 'claims' }, { label: 'Remboursements', to: '/pro/remboursements', perm: 'refunds.read' },
    { label: 'Retours', to: '/pro/retours', perm: 'missions.read' }, { label: 'Notes et avis', to: '/pro/avis', perm: 'reviews.read' }, { label: 'Assistance', to: '/pro/assistance', perm: 'tickets.read' }] },
  { label: 'Gestion', items: [
    { label: 'Reversements livreurs', to: '/pro/reversements-livreurs', perm: 'payouts.read' }, { label: 'Encaissements COD', to: '/pro/cod', perm: 'cod.read' },
    { label: 'Reversements commerçants', to: '/pro/reversements-commercants', perm: 'payouts.read' }, { label: 'Promotions', to: '/pro/promotions', perm: 'promotions.read' },
    { label: 'Rapports', to: '/pro/rapports', perm: 'reports.read' }, { label: 'Modèles de messages', to: '/pro/modeles', perm: 'templates.read' },
    { label: 'Équipe et rôles', to: '/pro/equipe', perm: 'team.read' }, { label: 'Journal', to: '/pro/journal', perm: 'audit.read' }, { label: 'Paramètres', to: '/pro/parametres', perm: 'settings.read' }] },
];

let st;
function doSearch() {
  clearTimeout(st); searched.value = false;
  st = setTimeout(async () => { try { results.value = q.value.length > 1 ? (await get('/tenant/search?q=' + encodeURIComponent(q.value))).data : []; } catch { results.value = []; } searched.value = true; }, 250);
}
async function loadNotif() {
  if (!session.user) return;
  try {
    const r = await get('/tenant/notifications'); unread.value = r.unread; notifs.value = r.data;
    if (can('dashboard.read')) todo.value = (await get('/tenant/dashboard')).todo;
  } catch {}
}
async function readAll() { await post('/tenant/notifications/read'); loadNotif(); }
async function readOne(n) { notifOpen.value = false; if (!n.read_at) { await post('/tenant/notifications/read', { id: n.id }); loadNotif(); } }
async function switchCompany(id) {
  if (!id) return;
  try { const r = await post('/auth/tenant/select', { company: id }); session.user = r.user; session.perms = r.user.permissions; notify('Entreprise : ' + r.user.company.name); router.replace('/pro/vue-ensemble'); loadNotif(); } catch (e) { notify(e.message, true); }
  switchTo.value = '';
}
async function logout() {
  leaving.value = true;
  try { await post('/tenant/logout'); } catch {} finally { session.user = null; session.perms = []; leaving.value = false; router.push('/pro/connexion'); }
}
let timer;
onMounted(() => { loadNotif(); timer = setInterval(loadNotif, 60000); });
onBeforeUnmount(() => clearInterval(timer));
</script>
