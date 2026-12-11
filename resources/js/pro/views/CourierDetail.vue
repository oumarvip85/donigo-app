<template>
  <div v-if="error" class="card empty" role="alert"><p>{{ error }}</p><Btn kind="o" @click="load">Réessayer</Btn></div>
  <div v-else-if="!c" class="skel" style="height:300px"></div>
  <template v-else>
    <div class="head-row">
      <div class="row"><span class="logo" style="width:48px;height:48px;border-radius:50%;background:var(--primary-soft);color:var(--plum);display:grid;place-items:center;font-weight:700;font-size:20px">{{ c.name?.charAt(0) }}</span>
        <div><h2 style="margin:0">{{ c.name }}</h2><div class="small muted">ID {{ c.id }}</div></div><Badge :s="c.status" /><Badge :s="c.online ? 'online' : 'offline'" /></div>
      <div class="page-actions">
        <Btn v-if="can('couriers.verify') && ['pending', 'rejected'].includes(c.status)" kind="p" :to="'/pro/livreurs/' + c.id + '/verification'">Vérifier le dossier</Btn>
        <Btn v-if="can('couriers.verify') && c.status === 'approved'" kind="o" :to="'/pro/livreurs/' + c.id + '/verification'">Documents</Btn>
        <Btn v-if="can('couriers.suspend') && c.status === 'approved'" kind="o" style="color:var(--error)" @click="susp = 'suspend'">Suspendre</Btn>
        <Btn v-if="can('couriers.suspend') && c.status === 'suspended'" kind="g" @click="susp = 'reactivate'">Réactiver</Btn>
      </div>
    </div>
    <div v-if="c.status === 'suspended'" class="alert alert-error">Suspendu le {{ fmt.dt(c.suspended_at) }} : {{ c.suspension_reason }}. Aucune nouvelle mission ne lui est proposée ; son historique est conservé.</div>
    <Tabs v-model="tab" :tabs="tabs" label="Sections de la fiche" />
    <template v-if="tab === 'general'">
      <div class="grid g4">
        <Kpi label="Ponctualité" :value="c.kpis.punctuality === null ? '—' : fmt.pct(c.kpis.punctuality)" hint="Livrées avant échéance / livrées avec échéance" />
        <Kpi label="Livraisons" :value="fmt.int(c.kpis.delivered)" />
        <Kpi label="Note moyenne" :value="c.rating ?? '—'" :hint="c.kpis.reviews + ' avis visibles'" />
        <Kpi v-if="c.kpis.earned_xof !== null" label="Gains cumulés / dus" :value="fmt.xof(c.kpis.earned_xof)" :hint="'Dû : ' + fmt.xof(c.kpis.due_xof)" />
      </div>
      <div class="grid g2">
        <section class="card"><h2>Profil</h2><dl class="dl"><dt>Téléphone</dt><dd>{{ c.phone || '—' }}</dd><dt>E-mail</dt><dd>{{ c.email || '—' }}</dd><dt>Inscrit le</dt><dd>{{ fmt.date(c.joined_at) }}</dd><dt>Approuvé le</dt><dd>{{ fmt.date(c.approved_at) }}</dd><dt>Dernière position</dt><dd>{{ fmt.dt(c.last_seen) }}</dd><dt>Missions actives</dt><dd>{{ c.active_missions }}</dd></dl></section>
        <section class="card"><h2>Véhicule et zone</h2><dl class="dl"><dt>Véhicule</dt><dd>{{ VEH[c.vehicle] || '—' }}</dd><dt>Zone</dt><dd>{{ c.zone || '—' }}</dd><dt>Pièces exigées</dt><dd>{{ c.required_documents.map(t => c.doc_types[t]).join(', ') }}</dd><dt>Dossier</dt><dd><Badge :s="c.documents_status" /></dd></dl></section>
      </div>
      <section class="card stack" aria-label="Demandes ouvertes"><h2 style="margin:0">Demandes ouvertes (particuliers et commerçants)</h2>
        <p class="small muted" style="margin:0">{{ c.independent ? 'Livreur indépendant : les demandes ouvertes sont sa seule source de missions.' : 'Sans votre autorisation, ce livreur salarié ne reçoit pas les demandes des particuliers et commerçants hors de vos clients.' }}<template v-if="c.marketplace_at"> Dernier changement : {{ fmt.dt(c.marketplace_at) }}.</template></p>
        <Switch :model-value="!!c.marketplace" :disabled="!can('couriers.verify') || busy || (c.status !== 'approved' && !c.marketplace)" label="Autoriser les demandes ouvertes" @update:model-value="market" />
        <p v-if="c.status !== 'approved' && !c.marketplace" class="small muted" style="margin:0">Validez d’abord le dossier du livreur.</p>
      </section>
      <section class="card"><h2>Journal des décisions</h2><div v-if="!c.decisions.length" class="muted">Aucune décision.</div>
        <ul class="timeline"><li v-for="(x, i) in c.decisions" :key="i"><strong>{{ DEC[x.decision] || x.decision }}</strong> <span class="small muted">· {{ x.actor || 'Système' }} · {{ fmt.dt(x.at) }}</span><div v-if="x.reason" class="small">{{ x.reason }}</div></li></ul></section>
    </template>
    <section v-if="tab === 'documents'" class="card stack">
      <div v-if="!c.documents.length" class="muted">Aucun document déposé.</div>
      <div v-for="x in c.documents" :key="x.id" class="row between"><span><strong>{{ x.label }}</strong> · {{ x.name }} <span class="small muted">{{ fmt.size(x.size) }} · {{ fmt.dt(x.at) }}</span></span><Badge :s="x.status" /></div>
      <Btn v-if="can('couriers.verify')" kind="o" :to="'/pro/livreurs/' + c.id + '/verification'">Ouvrir la vérification</Btn>
    </section>
    <section v-if="tab === 'missions'" class="card">
      <DataTable :cols="mcols" :rows="c.recent" clickable empty-text="Aucune mission." @row="(r) => router.push('/pro/missions/' + r.id)">
        <template #c-status="{ row }"><Badge :s="row.status" :label="row.status_label" /></template><template #c-created_at="{ row }">{{ fmt.dt(row.created_at) }}</template>
      </DataTable>
    </section>
    <section v-if="tab === 'payments'" class="card stack">
      <dl v-if="c.payout_account" class="dl"><dt>Compte de versement</dt><dd>{{ c.payout_account.method }} · {{ c.payout_account.masked }} <Badge :s="c.payout_account.verified ? 'approved' : 'pending'" :label="c.payout_account.verified ? 'Vérifié' : 'Non vérifié'" /></dd></dl>
      <p v-else class="muted">Aucun compte de versement déclaré par le livreur.</p>
      <DataTable :cols="pcols" :rows="c.payouts" row-key="public_id" empty-text="Aucun reversement.">
        <template #c-status="{ row }"><Badge :s="row.status" /></template><template #c-paid_at="{ row }">{{ fmt.dt(row.paid_at) }}</template>
      </DataTable>
      <Btn kind="t" to="/pro/reversements-livreurs">Voir reversements</Btn>
    </section>
    <Modal v-if="susp" :title="susp === 'suspend' ? 'Suspendre ' + c.name : 'Réactiver ' + c.name" @close="susp = ''">
      <div v-if="susp === 'suspend'" class="alert alert-warn">Le livreur ne recevra plus de missions. Ses missions actives restent à réattribuer ; son historique et ses gains sont conservés.</div>
      <Field v-model="reason" label="Motif (10 caractères minimum)" type="textarea" required :error="errors.reason" />
      <template #foot><Btn kind="o" @click="susp = ''">Annuler</Btn><Btn :kind="susp === 'suspend' ? 'r' : 'g'" :loading="busy" @click="suspend">Confirmer</Btn></template>
    </Modal>
  </template>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { get, post, fmt } from '../../admin/api.js';
import { can, Btn, Kpi, Badge, Tabs, Field, Modal, DataTable, Switch, useLoad, useAction } from '../../admin/ui.js';

const route = useRoute(), router = useRouter();
const VEH = { foot: 'À pied', bike: 'Vélo', moto: 'Moto', car: 'Voiture', van: 'Fourgon' };
const DEC = { approved: 'Dossier approuvé', rejected: 'Dossier refusé', on_hold: 'Mis en attente', suspended: 'Suspendu', reactivated: 'Réactivé', document_approved: 'Pièce validée', document_correction: 'Correction demandée' };
const { data, error, load } = useLoad(() => get('/tenant/couriers/' + route.params.id));
const c = computed(() => data.value?.data);
const tab = ref('general');
const tabs = computed(() => [{ value: 'general', label: 'Général' }, { value: 'documents', label: 'Documents' }, { value: 'missions', label: 'Missions' }, ...(can('payouts.read') ? [{ value: 'payments', label: 'Paiements' }] : [])]);
const mcols = [{ key: 'reference', label: 'Référence' }, { key: 'destination', label: 'Destination' }, { key: 'status', label: 'Statut' }, { key: 'created_at', label: 'Créée' }];
const pcols = [{ key: 'reference', label: 'Lot' }, { key: 'net_xof', label: 'Net', right: true, fmt: fmt.xof }, { key: 'status', label: 'État' }, { key: 'paid_at', label: 'Versé le' }];
const susp = ref(''), reason = ref('');
const { busy, errors, run } = useAction();
async function suspend() { try { await run(() => post('/tenant/couriers/' + c.value.id + '/suspension', { action: susp.value, reason: reason.value }), { success: 'Statut mis à jour.' }); susp.value = ''; reason.value = ''; load(); } catch {} }
async function market(allowed) { try { await run(() => post('/tenant/couriers/' + c.value.id + '/marketplace', { allowed }), { success: allowed ? 'Demandes ouvertes autorisées.' : 'Demandes ouvertes désactivées.' }); load(); } catch {} }
onMounted(load);
</script>
