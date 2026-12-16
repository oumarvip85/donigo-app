import { createApp, h } from 'vue';
import { createRouter, createWebHistory } from 'vue-router';
import './styles.css';
import { get, setUnauthorizedHandler } from './api.js';
import { session } from './ui.js';
import App from './App.vue';

const v = (name) => () => import(`./views/${name}.vue`);
const el = document.getElementById('app');
const isPublic = el.dataset.space === 'public';

const routes = isPublic
  ? [
      { path: '/invitation/:token', component: v('Invitation'), meta: { public: true } },
      { path: '/reinitialisation/:token', component: v('ResetPassword'), meta: { public: true } },
      { path: '/installation', component: v('Setup'), meta: { public: true } },
    ]
  : [
      { path: '/admin/connexion', component: v('Login'), meta: { public: true, title: 'Connexion' } },
      { path: '/admin', redirect: '/admin/vue-ensemble' },
      { path: '/admin/vue-ensemble', component: v('Dashboard'), meta: { title: 'Vue générale plateforme', perm: 'dashboard.read' } },
      { path: '/admin/partenaires', component: v('Partners'), meta: { title: 'Partenaires logistiques / flottes', perm: 'partners.read' } },
      { path: '/admin/approbations', component: v('Partners'), props: { approvals: true }, meta: { title: 'Approbations partenaires', perm: 'partners.read' } },
      { path: '/admin/partenaires/nouveau', component: v('PartnerForm'), meta: { title: 'Nouveau dossier partenaire', perm: 'partners.create', parent: ['Partenaires', '/admin/partenaires'] } },
      { path: '/admin/partenaires/:id', component: v('PartnerDetail'), meta: { title: 'Détail partenaire', perm: 'partners.read', parent: ['Partenaires', '/admin/partenaires'] } },
      { path: '/admin/partenaires/:id/dossier', component: v('PartnerForm'), meta: { title: 'Dossier partenaire', perm: 'partners.create', parent: ['Partenaires', '/admin/partenaires'] } },
      { path: '/admin/partenaires/:id/approbation', component: v('PartnerReview'), meta: { title: 'Approbation partenaire', perm: 'partners.approve', parent: ['Approbations', '/admin/approbations'] } },
      { path: '/admin/partenaires/:id/suspension', component: v('PartnerSuspend'), meta: { title: 'Suspendre un partenaire', perm: 'partners.suspend', parent: ['Partenaires', '/admin/partenaires'] } },
      { path: '/admin/livreurs', component: v('Couriers'), meta: { title: 'Livreurs', perm: 'couriers.read' } },
      { path: '/admin/livreurs/:id', component: v('CourierDetail'), meta: { title: 'Fiche livreur', perm: 'couriers.read', parent: ['Livreurs', '/admin/livreurs'] } },
      { path: '/admin/expediteurs', component: v('Shippers'), meta: { title: 'Expéditeurs tous partenaires', perm: 'shippers.read' } },
      { path: '/admin/livraisons', component: v('Shipments'), meta: { title: 'Livraisons globales', perm: 'shipments.read' } },
      { path: '/admin/offres', component: v('Plans'), meta: { title: 'Offres et facturation', perm: 'plans.read' } },
      { path: '/admin/offres/nouvelle', component: v('PlanEditor'), meta: { title: 'Éditeur d\'offre', perm: 'plans.update', parent: ['Offres', '/admin/offres'] } },
      { path: '/admin/offres/:id', component: v('PlanEditor'), meta: { title: 'Éditeur d\'offre', perm: 'plans.update', parent: ['Offres', '/admin/offres'] } },
      { path: '/admin/reversements', component: v('Payouts'), meta: { title: 'Reversements plateforme', perm: 'payouts.read' } },
      { path: '/admin/reversements/:id', component: v('PayoutDetail'), meta: { title: 'Détail lot de reversements', perm: 'payouts.read', parent: ['Reversements', '/admin/reversements'] } },
      { path: '/admin/rapprochement', component: v('Reconciliation'), meta: { title: 'Facturation, commissions et rapprochement', perm: 'reconciliation.read' } },
      { path: '/admin/litiges', component: v('Disputes'), meta: { title: 'Litiges', perm: 'disputes.read' } },
      { path: '/admin/litiges/:id', component: v('DisputeDetail'), meta: { title: 'Détail litige', perm: 'disputes.read', parent: ['Litiges', '/admin/litiges'] } },
      { path: '/admin/tickets', component: v('Tickets'), meta: { title: 'Support global', perm: 'tickets.read' } },
      { path: '/admin/tickets/:id', component: v('TicketDetail'), meta: { title: 'Détail ticket', perm: 'tickets.read', parent: ['Tickets', '/admin/tickets'] } },
      { path: '/admin/diffusion', component: v('Broadcasts'), meta: { title: 'Diffusion de messages', perm: 'broadcasts.read' } },
      { path: '/admin/vehicules-tarifs', component: v('Catalog'), meta: { title: 'Véhicules et prix minimum', perm: 'catalog.manage' } },
      { path: '/admin/gabarits', component: v('Templates'), meta: { title: 'Gabarits de colis', perm: 'templates.read' } },
      { path: '/admin/promotions', component: v('Promotions'), meta: { title: 'Promotions globales', perm: 'promotions.read' } },
      { path: '/admin/equipe', component: v('Team'), meta: { title: 'Équipe et autorisations', perm: 'team.read' } },
      { path: '/admin/journal', component: v('Audit'), meta: { title: 'Journal global', perm: 'audit.read' } },
      { path: '/admin/systeme', component: v('System'), meta: { title: 'État du système', perm: 'system.read' } },
      { path: '/admin/parametres', component: v('Settings'), meta: { title: 'Paramètres plateforme', perm: 'settings.read' } },
      { path: '/admin/applications', component: v('Applications'), meta: { title: 'Applications', perm: 'settings.read' } },
      { path: '/admin/place-de-marche', component: v('Marketplace'), meta: { title: 'Place de marché', perm: 'shipments.read' } },
      { path: '/admin/suivi-direct', component: v('LiveTracking'), meta: { title: 'Suivi en direct', perm: 'shipments.read' } },
      { path: '/admin/integrations', component: v('Integrations'), meta: { title: 'Intégrations', perm: 'settings.read' } },
      { path: '/admin/:pathMatch(.*)*', component: v('NotFound'), meta: { title: 'Page introuvable' } },
    ];

const router = createRouter({ history: createWebHistory(), routes, scrollBehavior: () => ({ top: 0 }) });

let checked = false;
router.beforeEach(async (to) => {
  if (to.meta.public) return true;
  if (!checked) {
    try {
      const r = await get('/platform/me', { allow401: true });
      session.user = r.user; session.perms = r.user.permissions;
    } catch { session.user = null; }
    checked = true;
  }
  if (!session.user) return { path: '/admin/connexion', query: { r: to.fullPath } };
  return true;
});
router.afterEach((to) => { document.title = (to.meta.title || 'Administration') + ' — ' + session.brand; });

setUnauthorizedHandler(() => {
  session.user = null; session.perms = []; checked = true;
  if (!router.currentRoute.value.meta.public) router.push({ path: '/admin/connexion', query: { r: router.currentRoute.value.fullPath, expired: 1 } });
});

createApp({ render: () => h(App) }).use(router).mount(el);
