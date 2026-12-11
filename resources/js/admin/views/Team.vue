<template>
  <div v-if="error" class="card"><DataTable :error="error" @retry="load" /></div>
  <template v-else>
    <div class="head-row">
      <p class="muted" style="margin:0">Membres de l'administration plateforme. Double authentification obligatoire. Tout changement de rôle déconnecte la personne concernée.</p>
      <div class="page-actions"><Btn v-if="can('team.manage')" kind="p" @click="inv = { email: '', name: '', role_id: '' }; link = ''">Inviter un membre</Btn></div>
    </div>
    <Tabs v-model="tab" label="Équipe" :tabs="[{ value: 'members', label: 'Membres' }, { value: 'roles', label: 'Rôles et autorisations' }]" />
    <template v-if="tab === 'members'">
      <section class="card">
        <DataTable :cols="cols" :rows="data?.members || []" :loading="loading" empty-text="Aucun membre.">
          <template #c-name="{ row }"><strong>{{ row.name }}</strong> <span v-if="row.is_self" class="badge b-info">Vous</span><div class="small muted">{{ row.email }}</div></template>
          <template #c-mfa="{ row }"><Badge :s="row.mfa ? 'active' : 'pending'" :label="row.mfa ? 'Activée' : 'À enrôler'" /></template>
          <template #c-status="{ row }"><Badge :s="row.status" /></template>
          <template #c-actions="{ row }">
            <template v-if="can('team.manage') && !row.is_self">
              <Btn v-if="row.status === 'active'" kind="t" sm @click="chg = { m: row, role_id: row.role_id }">Changer le rôle</Btn>
              <Btn v-if="row.status === 'active'" kind="r" sm @click="rev = row">Révoquer</Btn>
              <Btn v-else kind="g" sm @click="member(row, 'reactivate')">Réactiver</Btn>
            </template>
          </template>
        </DataTable>
      </section>
      <section v-if="data?.invitations.length" class="card">
        <h2>Invitations en attente</h2>
        <DataTable :cols="[{ key: 'email', label: 'E-mail' }, { key: 'role', label: 'Rôle' }, { key: 'expires_at', label: 'Expire le', fmt: fmt.dt }, { key: 'actions', label: '' }]" :rows="data.invitations">
          <template #c-actions="{ row }"><Btn v-if="can('team.manage')" kind="t" sm @click="revokeInv(row)">Révoquer</Btn></template>
        </DataTable>
      </section>
    </template>
    <section v-else class="card stack">
      <div class="row between"><h2 style="margin:0">Matrice des autorisations</h2><Btn v-if="can('team.manage')" kind="o" @click="role = { name: '', permissions: [] }">Créer un rôle personnalisé</Btn></div>
      <div class="table-wrap">
        <table class="t">
          <thead><tr><th scope="col">Autorisation</th><th v-for="r in data?.roles" :key="r.id" scope="col" class="right">{{ r.name }}<Btn v-if="!r.system && can('team.manage')" kind="t" sm @click="role = { id: r.id, name: r.name, permissions: [...r.permissions] }">Modifier</Btn></th></tr></thead>
          <tbody><tr v-for="p in data?.permissions" :key="p.key"><td>{{ p.label }} <span class="muted small">{{ p.key }}</span></td><td v-for="r in data.roles" :key="r.id" class="right">{{ r.permissions.includes(p.key) ? '✔' : '—' }}</td></tr></tbody>
        </table>
      </div>
    </section>
  </template>

  <Modal v-if="inv" title="Inviter un membre" @close="inv = null">
    <Field v-model="inv.email" label="E-mail" type="email" required :error="errors.email" />
    <Field v-model="inv.name" label="Nom (facultatif)" />
    <Field v-model="inv.role_id" label="Rôle" required :options="(data?.roles || []).map((r) => ({ value: r.id, label: r.name }))" :error="errors.role_id" />
    <div v-if="link" class="alert alert-info stack"><span>{{ mailed ? 'Invitation envoyée par e-mail.' : "Envoi d'e-mail non configuré : transmettez ce lien par un canal sûr." }}</span><code style="word-break:break-all">{{ link }}</code><Btn kind="o" sm @click="copy">Copier</Btn></div>
    <template #foot><Btn kind="o" @click="inv = null">Fermer</Btn><Btn v-if="!link" kind="p" :loading="busy" @click="invite">Inviter</Btn></template>
  </Modal>
  <Modal v-if="chg" :title="'Rôle de ' + chg.m.name" @close="chg = null">
    <Field v-model="chg.role_id" label="Nouveau rôle" :options="(data?.roles || []).map((r) => ({ value: r.id, label: r.name }))" />
    <p class="small muted">La personne sera déconnectée et retrouvera ses nouveaux droits à la prochaine connexion.</p>
    <template #foot><Btn kind="o" @click="chg = null">Annuler</Btn><Btn kind="p" :loading="busy" :disabled="chg.role_id === chg.m.role_id" @click="member(chg.m, 'change_role', chg.role_id)">Appliquer</Btn></template>
  </Modal>
  <Confirm v-if="rev" :title="'Révoquer l\'accès de ' + rev.name + ' ?'" confirm-label="Révoquer" :busy="busy" @close="rev = null" @confirm="member(rev, 'revoke')">
    <p>Ses sessions ouvertes sont immédiatement invalidées.</p>
  </Confirm>
  <Modal v-if="role" :title="role.id ? 'Modifier le rôle' : 'Nouveau rôle'" wide @close="role = null">
    <Field v-model="role.name" label="Nom" required :error="errors.name" />
    <p class="small muted">Vous ne pouvez accorder que des autorisations que vous détenez.</p>
    <div class="grid g2"><label v-for="p in data.permissions" :key="p.key" class="check"><input v-model="role.permissions" type="checkbox" :value="p.key" :disabled="!can(p.key)" />{{ p.label }}</label></div>
    <div v-if="errors.permissions" class="err">{{ errors.permissions[0] }}</div>
    <template #foot><Btn kind="o" @click="role = null">Annuler</Btn><Btn kind="p" :loading="busy" @click="saveRole">Enregistrer</Btn></template>
  </Modal>
</template>

<script setup>
import { ref, onMounted } from 'vue';
import { get, post, put, del, fmt } from '../api.js';
import { can, notify, Btn, Badge, Field, Tabs, Modal, Confirm, DataTable, useLoad, useAction } from '../ui.js';

const { data, loading, error, load } = useLoad(() => get('/platform/team'));
const tab = ref('members');
const cols = [{ key: 'name', label: 'Membre' }, { key: 'role', label: 'Rôle' }, { key: 'mfa', label: 'Double authentification' }, { key: 'last_login_at', label: 'Dernière connexion', fmt: fmt.dt }, { key: 'status', label: 'État' }, { key: 'actions', label: 'Actions' }];
const inv = ref(null), link = ref(''), mailed = ref(false), chg = ref(null), rev = ref(null), role = ref(null);
const { busy, errors, run } = useAction();
async function invite() { try { const r = await run(() => post('/platform/team/invitations', inv.value)); link.value = r.data.link; mailed.value = r.data.mailed; load(); } catch {} }
async function copy() { try { await navigator.clipboard.writeText(link.value); notify('Lien copié.'); } catch { notify('Copie impossible.', true); } }
async function member(m, action, role_id) {
  try { data.value = await run(() => put('/platform/team/members/' + m.id, { action, role_id: role_id || null }), { success: 'Accès mis à jour.', reload: load }); } catch {} finally { chg.value = null; rev.value = null; }
}
async function revokeInv(i) { try { await run(() => del('/platform/team/invitations/' + i.id), { success: 'Invitation révoquée.' }); load(); } catch {} }
async function saveRole() {
  try { await run(() => (role.value.id ? put('/platform/team/roles/' + role.value.id, role.value) : post('/platform/team/roles', role.value)), { success: 'Rôle enregistré.' }); role.value = null; load(); } catch {}
}
onMounted(load);
</script>
