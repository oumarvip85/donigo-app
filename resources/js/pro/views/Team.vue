<template>
  <div class="head-row"><span></span>
    <div class="page-actions" v-if="can('team.manage')"><Btn kind="o" @click="roleForm = { id: null, name: '', permissions: [] }">Créer un rôle</Btn><Btn kind="p" @click="inv = { email: '', name: '', role_id: '' }; link = null">Inviter</Btn></div>
  </div>
  <div v-if="error" class="card empty" role="alert"><p>{{ error }}</p><Btn kind="o" @click="load">Réessayer</Btn></div>
  <template v-else>
    <Tabs v-model="tab" :tabs="[{ value: 'users', label: 'Utilisateurs' }, { value: 'roles', label: 'Rôles' }]" label="Équipe" />
    <section v-if="tab === 'users'" class="card stack">
      <DataTable :cols="cols" :rows="d?.members || []" :loading="!d" empty-text="Aucun membre.">
        <template #c-name="{ row }"><strong>{{ row.name }}</strong><span v-if="row.me" class="badge b-info" style="margin-left:6px">Vous</span></template>
        <template #c-status="{ row }"><Badge :s="row.status" /></template>
        <template #c-last_login_at="{ row }">{{ fmt.dt(row.last_login_at) }}</template>
        <template #c-actions="{ row }"><template v-if="can('team.manage') && !row.me">
          <Btn v-if="row.status === 'active'" kind="t" sm @click="mem = { ...row, newRole: row.role_id }">Modifier</Btn>
          <Btn v-if="row.status === 'active'" kind="t" sm style="color:var(--error)" @click="rev = row">Révoquer</Btn>
          <Btn v-else kind="t" sm @click="reactivate(row)">Réactiver</Btn></template></template>
      </DataTable>
      <div v-if="d?.invitations.length"><h3>Invitations en attente</h3>
        <div v-for="i in d.invitations" :key="i.id" class="row between small"><span>{{ i.email }} · {{ i.role }} · expire {{ fmt.dt(i.expires_at) }}</span><Btn v-if="can('team.manage')" kind="t" sm @click="revokeInv(i)">Annuler</Btn></div></div>
    </section>
    <section v-if="tab === 'roles' && d" class="card stack">
      <div class="table-wrap"><table class="t matrix"><thead><tr><th>Permission</th><th v-for="r in d.roles" :key="r.id">{{ r.name }}<div class="small muted">{{ r.system ? 'système' : 'personnalisé' }}</div></th></tr></thead>
        <tbody><template v-for="(perms, mod) in byModule" :key="mod"><tr><th :colspan="d.roles.length + 1" style="text-align:left;background:var(--bg)">{{ mod }}</th></tr>
          <tr v-for="p in perms" :key="p.key"><td>{{ p.label }}<div class="small muted">{{ p.key }}</div></td><td v-for="r in d.roles" :key="r.id">{{ has(r, p.key) ? '✓' : '—' }}<span class="sr-only">{{ has(r, p.key) ? 'accordée' : 'non accordée' }}</span></td></tr></template></tbody></table></div>
      <div v-if="can('team.manage')" class="row"><Btn v-for="r in d.roles.filter(x => !x.system)" :key="r.id" kind="t" sm @click="roleForm = { id: r.id, name: r.name, permissions: [...r.permissions] }">Modifier « {{ r.name }} »</Btn></div>
      <p class="small muted">Les rôles système ne sont pas modifiables ; vous ne pouvez accorder que des permissions que vous détenez.</p>
    </section>
  </template>
  <Modal v-if="inv" title="Inviter un membre" @close="inv = null">
    <template v-if="!link"><Field v-model="inv.name" label="Nom" required :error="errors.name" /><Field v-model="inv.email" label="E-mail" type="email" required :error="errors.email" /><Field v-model="inv.role_id" label="Rôle" :options="roleOpts" required :error="errors.role_id" /></template>
    <template v-else><div :class="['alert', link.mailed ? 'alert-success' : 'alert-warn']">{{ link.mailed ? 'Invitation envoyée par e-mail.' : 'E-mail non envoyé : transmettez ce lien par un canal sûr.' }}</div><Field :model-value="link.link" label="Lien (usage unique)" disabled /></template>
    <template #foot><Btn kind="o" @click="inv = null">Fermer</Btn><Btn v-if="!link" kind="p" :loading="busy" @click="invite">Inviter</Btn></template>
  </Modal>
  <Modal v-if="mem" :title="'Modifier ' + mem.name" @close="mem = null">
    <Field v-model="mem.newRole" label="Rôle" :options="roleOpts" />
    <p class="small muted">Le changement de rôle ferme les sessions actives du membre.</p>
    <template #foot><Btn kind="o" @click="mem = null">Annuler</Btn><Btn kind="p" :loading="busy" @click="updateMember(mem, { role_id: Number(mem.newRole) })">Enregistrer</Btn></template>
  </Modal>
  <Confirm v-if="rev" :title="'Révoquer ' + rev.name" :busy="busy" confirm-label="Révoquer" @close="rev = null" @confirm="updateMember(rev, { status: 'revoked' })"><p>L'accès est retiré immédiatement et ses sessions sont fermées. Le dernier administrateur ne peut pas être révoqué.</p></Confirm>
  <Modal v-if="roleForm" wide :title="roleForm.id ? 'Modifier le rôle' : 'Créer un rôle'" @close="roleForm = null">
    <Field v-model="roleForm.name" label="Nom du rôle" required :error="errors.name" />
    <div v-for="(perms, mod) in byModule" :key="mod" class="stack" style="gap:4px"><strong>{{ mod }}</strong>
      <label v-for="p in perms" :key="p.key" class="row small" style="gap:8px"><input v-model="roleForm.permissions" type="checkbox" :value="p.key" :disabled="!session.perms.includes(p.key)" /> {{ p.label }}</label></div>
    <template #foot><Btn kind="o" @click="roleForm = null">Annuler</Btn><Btn kind="p" :loading="busy" @click="saveRole">Enregistrer</Btn></template>
  </Modal>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { get, post, put, del, fmt } from '../../admin/api.js';
import { session, can, Btn, Badge, Tabs, Field, Modal, Confirm, DataTable, useAction } from '../../admin/ui.js';

const d = ref(null), error = ref(''), tab = ref('users'), inv = ref(null), link = ref(null), mem = ref(null), rev = ref(null), roleForm = ref(null);
const { busy, errors, run } = useAction();
async function load() { error.value = ''; try { d.value = await get('/tenant/team'); } catch (e) { if (e.status !== 401) error.value = e.message; } }
const cols = [{ key: 'name', label: 'Nom' }, { key: 'email', label: 'E-mail' }, { key: 'role', label: 'Rôle' }, { key: 'status', label: 'État' }, { key: 'last_login_at', label: 'Dernière activité' }, { key: 'actions', label: '' }];
const roleOpts = computed(() => (d.value?.roles || []).filter((r) => r.rank <= d.value.my_rank).map((r) => ({ value: r.id, label: r.name })));
const byModule = computed(() => (d.value?.permissions || []).reduce((a, p) => ((a[p.module] ||= []).push(p), a), {}));
const has = (r, k) => r.permissions.includes(k) || r.permissions.includes('*');
async function invite() { try { link.value = (await run(() => post('/tenant/team/invitations', { ...inv.value, role_id: Number(inv.value.role_id) }))).data; load(); } catch {} }
async function revokeInv(i) { try { await run(() => del('/tenant/team/invitations/' + i.id), { success: 'Invitation annulée.' }); load(); } catch {} }
async function updateMember(m, body) { try { await run(() => put('/tenant/team/members/' + m.id, { ...body, confirm: true }), { success: 'Membre mis à jour.' }); mem.value = null; rev.value = null; load(); } catch { rev.value = null; } }
async function reactivate(m) { await updateMember(m, { status: 'active' }); }
async function saveRole() { const f = roleForm.value; try { await run(() => (f.id ? put('/tenant/team/roles/' + f.id, f) : post('/tenant/team/roles', f)), { success: 'Rôle enregistré.' }); roleForm.value = null; load(); } catch {} }
onMounted(load);
</script>
