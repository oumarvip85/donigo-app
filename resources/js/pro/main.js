import { createApp, h } from 'vue';
import { createRouter, createWebHistory } from 'vue-router';
import '../admin/styles.css';
import './pro.css';
import { get, setUnauthorizedHandler } from '../admin/api.js';
import { session } from '../admin/ui.js';
import App from './App.vue';

const v = (name) => () => import(`./views/${name}.vue`);
const r = (path, name, title, perm, parent, extra = {}) => ({ path: '/pro' + path, component: v(name), meta: { title, perm, parent }, ...extra });
const P = { missions: ['Missions', '/pro/missions'], couriers: ['Livreurs', '/pro/livreurs'], zones: ['Zones et tarifs', '/pro/zones'], merchants: ['Entreprises', '/pro/commercants'],
  claims: ['Réclamations', '/pro/reclamations'], refunds: ['Remboursements', '/pro/remboursements'], support: ['Assistance', '/pro/assistance'] };

const routes = [
  { path: '/pro/connexion', component: v('Login'), meta: { public: true, title: 'Connexion' } },
  { path: '/pro/inscription', component: v('Register'), meta: { public: true, title: 'Candidature entreprise de livraison' } },
  { path: '/pro/candidature', component: v('Application'), meta: { public: true, title: 'Ma candidature' } },
  { path: '/pro', redirect: '/pro/vue-ensemble' },
  r('/vue-ensemble', 'Dashboard', "Vue d'ensemble", 'dashboard.read'),
  r('/carte', 'LiveMap', 'Carte en direct', 'dashboard.read'),
  r('/missions', 'Missions', 'Missions', 'missions.read'),
  r('/missions/:id', 'MissionDetail', "Détail d'une mission", 'missions.read', P.missions),
  r('/missions/:id/attribution', 'Assign', "Attribution d'un livreur", 'missions.assign', P.missions),
  r('/incidents', 'Incidents', 'Incidents et exceptions', 'incidents.read'),
  r('/tournees', 'Tours', 'Tournées', 'tours.read'),
  r('/retours', 'Returns', "Retours à l'expéditeur", 'missions.read'),
  r('/livreurs', 'Couriers', 'Livreurs', 'couriers.read'),
  r('/livreurs/:id', 'CourierDetail', 'Fiche livreur', 'couriers.read', P.couriers),
  r('/livreurs/:id/verification', 'CourierVerify', 'Vérification livreur', 'couriers.verify', P.couriers),
  r('/zones', 'Zones', 'Zones et tarification', 'pricing.read'),
  r('/zones/tarifs', 'Tariff', 'Modifier les prix', 'pricing.read', P.zones),
  r('/services', 'Services', 'Niveaux de service', 'pricing.read'),
  r('/commercants', 'Merchants', 'Comptes professionnels', 'merchants.read'),
  r('/commercants/nouveau', 'MerchantForm', 'Nouveau commerçant', 'merchants.manage', P.merchants),
  r('/commercants/:id', 'MerchantDetail', 'Détail entreprise', 'merchants.read', P.merchants),
  r('/commercants/:id/conditions', 'MerchantForm', 'Dossier et conditions commerciales', 'merchants.manage', P.merchants),
  r('/expediteurs', 'Shippers', 'Expéditeurs particuliers', 'shippers.read'),
  r('/reclamations', 'Claims', 'Réclamations', 'claims.read'),
  r('/reclamations/:id', 'ClaimDetail', 'Détail réclamation', 'claims.read', P.claims),
  r('/remboursements', 'Refunds', 'Remboursements', 'refunds.read'),
  r('/remboursements/nouveau', 'RefundNew', 'Nouveau remboursement', 'refunds.prepare', P.refunds),
  r('/remboursements/:id', 'RefundDetail', 'Détail remboursement', 'refunds.read', P.refunds),
  r('/avis', 'Reviews', 'Notes et avis', 'reviews.read'),
  r('/assistance', 'Support', 'Assistance', 'tickets.read'),
  r('/assistance/:id', 'Support', 'Assistance', 'tickets.read', P.support),
  r('/reversements-livreurs', 'CourierPayouts', 'Reversements livreurs', 'payouts.read'),
  r('/cod', 'Cod', 'Encaissements à la livraison (COD)', 'cod.read'),
  r('/reversements-commercants', 'MerchantPayouts', 'Reversements aux commerçants', 'payouts.read'),
  r('/promotions', 'Promotions', 'Promotions', 'promotions.read'),
  r('/rapports', 'Reports', 'Rapports', 'reports.read'),
  r('/modeles', 'Templates', 'Modèles de messages', 'templates.read'),
  r('/equipe', 'Team', 'Équipe et rôles', 'team.read'),
  r('/journal', 'Audit', "Journal d'activité", 'audit.read'),
  r('/parametres', 'Settings', 'Paramètres logistiques', 'settings.read'),
  { path: '/pro/:pathMatch(.*)*', component: v('NotFound'), meta: { title: 'Page introuvable' } },
];

const router = createRouter({ history: createWebHistory(), routes, scrollBehavior: () => ({ top: 0 }) });

let checked = false;
router.beforeEach(async (to) => {
  if (to.meta.public) return true;
  if (!checked) {
    try { const res = await get('/tenant/me', { allow401: true }); session.user = res.user; session.perms = res.user.permissions; } catch { session.user = null; }
    checked = true;
  }
  if (!session.user) return { path: '/pro/connexion', query: { r: to.fullPath } };
  return true;
});
router.afterEach((to) => { document.title = (to.meta.title || 'Gestion logistique') + ' — ' + (session.user?.company?.name || session.brand); });

setUnauthorizedHandler(() => {
  session.user = null; session.perms = []; checked = true;
  if (!router.currentRoute.value.meta.public) router.push({ path: '/pro/connexion', query: { r: router.currentRoute.value.fullPath, expired: 1 } });
});

createApp({ render: () => h(App) }).use(router).mount(document.getElementById('app'));
