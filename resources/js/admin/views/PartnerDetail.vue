<template>
  <div v-if="error" class="card"><DataTable :error="error" @retry="load" /></div>
  <div v-else-if="!c" class="card"><div class="skel" style="height:220px"></div></div>
  <template v-else>
    <div class="head-row">
      <div><h2 style="margin:0">{{ c.trade_name }} <Badge :s="c.status" /></h2><div class="muted">{{ c.legal_name }} · {{ c.city }}</div></div>
      <div class="page-actions">
        <Btn v-if="can('partners.create') && c.status !== 'rejected'" kind="o" :to="'/admin/partenaires/' + c.id + '/dossier'">Modifier le dossier</Btn>
        <Btn v-if="c.status === 'pending' && can('partners.approve')" kind="p" :to="'/admin/partenaires/' + c.id + '/approbation'">Examiner</Btn>
        <Btn v-if="c.status === 'approved' && c.source !== 'self' && can('partners.invite')" kind="p" @click="inv = { email: c.contact_email }">Inviter le responsable</Btn>
        <Btn v-if="c.status === 'approved' && !c.suspension?.scheduled && can('partners.suspend')" kind="r" :to="'/admin/partenaires/' + c.id + '/suspension'">Suspendre</Btn>
        <Btn v-if="(c.status === 'suspended' || c.suspension?.scheduled) && can('partners.suspend')" kind="g" @click="react = { reason: '' }">{{ c.status === 'suspended' ? 'Réactiver' : 'Annuler la suspension programmée' }}</Btn>
      </div>
    </div>
    <div v-if="c.suspension" class="alert alert-warn">
      <strong>{{ c.suspension.scheduled ? 'Suspension programmée le ' + fmt.dt(c.suspension.effective_at) : 'Suspendu depuis le ' + fmt.dt(c.suspended_at) }}</strong>
      — {{ c.suspension.reason }}<br />Continuité : {{ c.suspension.continuity_plan }}<span v-if="c.suspension.until"> · Fin prévue : {{ fmt.dt(c.suspension.until) }}</span>
    </div>
    <div class="grid g4">
      <Kpi label="Livraisons (30 j)" :value="fmt.int(c.kpis.volume_30d)" />
      <Kpi label="Livreurs" :value="fmt.int(c.kpis.couriers)" />
      <Kpi label="Taux de réussite (30 j)" :value="c.kpis.on_time_rate === null ? '—' : fmt.pct(c.kpis.on_time_rate)" />
      <Kpi label="Chiffre livré (30 j)" :value="fmt.xof(c.kpis.revenue_30d_xof)" />
    </div>
    <Tabs v-model="tab" label="Sections de la fiche" :tabs="tabs" />
    <section v-if="tab === 'info'" class="card">
      <dl class="dl">
        <dt>RCCM</dt><dd>{{ c.registration_number || '—' }}</dd><dt>Compte contribuable</dt><dd>{{ c.tax_id || '—' }}</dd>
        <dt>Zones</dt><dd>{{ c.zones.join(', ') || '—' }}</dd><dt>Responsable</dt><dd>{{ c.contact_name }}</dd>
        <dt>E-mail</dt><dd>{{ c.contact_email }}</dd><dt>Téléphone</dt><dd>{{ c.contact_phone }}</dd>
        <dt>Facturation</dt><dd>{{ { subscription: 'Abonnement', commission: 'Commission', mixed: 'Mixte' }[c.billing_mode] }}</dd>
        <dt>Offre</dt><dd>{{ c.plan_version ? `${c.plan_version.name} (v${c.plan_version.version}) — ${fmt.xof(c.plan_version.price_xof)} · ${fmt.pct(c.commission_pct)}` : 'Aucune' }}</dd>
        <dt>Soumis le</dt><dd>{{ fmt.dt(c.submitted_at) }}</dd><dt>Approuvé le</dt><dd>{{ fmt.dt(c.approved_at) }}</dd>
      </dl>
      <h3 style="margin-top:20px">Invitations</h3>
      <div v-if="!c.invitations.length" class="muted">Aucune invitation envoyée.</div>
      <ul v-else><li v-for="(i, n) in c.invitations" :key="n">{{ i.email }} — {{ i.accepted_at ? 'acceptée le ' + fmt.dt(i.accepted_at) : i.revoked_at ? 'remplacée' : 'expire le ' + fmt.dt(i.expires_at) }}</li></ul>
    </section>
    <section v-if="tab === 'docs'" class="card stack">
      <h3>Contrôles</h3>
      <ul style="margin:0"><li v-for="(l, k) in c.checklist_items" :key="k">{{ c.checklist[k] ? '✔' : '✗' }} {{ l }}</li></ul>
      <h3>Pièces</h3>
      <div v-if="c.documents === null" class="muted">Accès aux pièces réservé.</div>
      <div v-else-if="!c.documents.length" class="muted">Aucune pièce.</div>
      <ul v-else style="margin:0"><li v-for="d in c.documents" :key="d.id">{{ c.document_types[d.type]?.label || d.type }} : <a :href="'/api/v1/platform/partners/' + c.id + '/documents/' + d.id" target="_blank" rel="noopener">{{ d.name }}</a> <span class="muted small">{{ fmt.size(d.size) }} · {{ fmt.dt(d.at) }}</span></li></ul>
    </section>
    <section v-if="tab === 'shipments'" class="card">
      <DataTable :cols="[{ key: 'reference', label: 'Référence' }, { key: 'status', label: 'État' }, { key: 'price_xof', label: 'Prix', right: true, fmt: fmt.xof }, { key: 'created_at', label: 'Créée le', fmt: fmt.dt }]" :rows="c.recent_shipments" row-key="public_id" empty-text="Aucune livraison.">
        <template #c-status="{ row }"><Badge :s="row.status" /></template>
      </DataTable>
      <Btn v-if="can('shipments.read')" kind="t" :to="'/admin/livraisons?company=' + c.id">Toutes ses livraisons</Btn>
    </section>
    <section v-if="tab === 'finance' && c.finance" class="card stack">
      <div class="grid g2"><Kpi label="Solde disponible" :value="fmt.xof(c.finance.available_xof)" /><Kpi label="Réservé (lots en cours)" :value="fmt.xof(c.finance.reserved_xof)" /></div>
      <DataTable :cols="[{ key: 'reference', label: 'Lot' }, { key: 'net_xof', label: 'Net', right: true, fmt: fmt.xof }, { key: 'status', label: 'État' }, { key: 'created_at', label: 'Créé le', fmt: fmt.dt }]" :rows="c.finance.batches" row-key="public_id" clickable empty-text="Aucun lot de reversement." @row="(r) => $router.push('/admin/reversements/' + r.public_id)">
        <template #c-status="{ row }"><Badge :s="row.status" /></template>
      </DataTable>
    </section>
    <section v-if="tab === 'history'" class="card">
      <ol class="timeline"><li v-for="(d, n) in c.decisions" :key="n"><strong>{{ decisionLabel(d.decision) }}</strong> — {{ d.actor || 'Système' }} · <span class="muted">{{ fmt.dt(d.at) }}</span><div v-if="d.reason" class="small">{{ d.reason }}</div></li></ol>
      <div v-if="!c.decisions.length" class="muted">Aucun événement.</div>
    </section>

    <Modal v-if="inv" title="Inviter le responsable" @close="inv = null; link = ''">
      <p class="muted">Lien personnel, à usage unique, expirant. Aucun mot de passe n'est transmis.</p>
      <Field v-model="inv.email" label="E-mail du responsable" type="email" required :error="errors.email" />
      <div v-if="link" class="alert alert-info stack">
        <span>{{ mailed ? 'Invitation envoyée par e-mail.' : "L'envoi d'e-mail n'est pas configuré : transmettez ce lien par un canal sûr." }}</span>
        <code style="word-break:break-all">{{ link }}</code><Btn kind="o" sm @click="copy">Copier le lien</Btn>
      </div>
      <template #foot><Btn kind="o" @click="inv = null; link = ''">Fermer</Btn><Btn v-if="!link" kind="p" :loading="busy" @click="invite">Générer l'invitation</Btn></template>
    </Modal>
    <Confirm v-if="react" :title="c.status === 'suspended' ? 'Réactiver le partenaire' : 'Annuler la suspension programmée'" :danger="false" :busy="busy" :disabled="react.reason.length < 5" @close="react = null" @confirm="reactivate">
      <Field v-model="react.reason" label="Motif" type="textarea" required :error="errors.reason" />
    </Confirm>
  </template>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { get, post, fmt } from '../api.js';
import { can, notify, Btn, Badge, Kpi, Tabs, Field, Modal, Confirm, DataTable, useLoad, useAction } from '../ui.js';

const route = useRoute();
const { data, error, load } = useLoad(async () => (await get('/platform/partners/' + route.params.id)).data);
const c = data;
const tab = ref('info');
const tabs = computed(() => [{ value: 'info', label: 'Informations' }, { value: 'docs', label: 'Dossier' }, { value: 'shipments', label: 'Livraisons' }, ...(c.value?.finance ? [{ value: 'finance', label: 'Finance' }] : []), { value: 'history', label: 'Historique' }]);
const inv = ref(null), link = ref(''), mailed = ref(false), react = ref(null);
const { busy, errors, run } = useAction();
const LABELS = { submitted: 'Dossier soumis', approved: 'Approuvé', needs_info: 'Compléments demandés', rejected: 'Refusé', suspended: 'Suspendu', reactivated: 'Réactivé', suspension_scheduled: 'Suspension programmée', suspension_cancelled: 'Suspension annulée' };
const decisionLabel = (d) => LABELS[d] || d;
async function invite() {
  try { const r = await run(() => post('/platform/partners/' + c.value.id + '/invite', { email: inv.value.email })); link.value = r.data.link; mailed.value = r.data.mailed; load(); } catch {}
}
async function copy() { try { await navigator.clipboard.writeText(link.value); notify('Lien copié.'); } catch { notify('Copie impossible : sélectionnez le lien.', true); } }
async function reactivate() {
  try { c.value = (await run(() => post('/platform/partners/' + c.value.id + '/reactivate', { reason: react.value.reason, version: c.value.version }), { success: 'Partenaire réactivé.', reload: load })).data; react.value = null; } catch {}
}
onMounted(load);
</script>
