import 'package:material_ui/material_ui.dart';

import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';

// ---------- B12 ----------
class TeamScreen extends StatefulWidget {
  const TeamScreen({super.key});
  @override
  State<TeamScreen> createState() => _TeamScreenState();
}

class _TeamScreenState extends State<TeamScreen> {
  final key = GlobalKey<LoaderState>();

  Future<void> invite(Map<String, String> roles) async {
    final r = await showDialog<Map>(
      context: context,
      builder: (c) => InviteDialog(roles: roles),
    );
    if (r == null || !mounted) return;
    key.currentState?.reload();
    final d = r['data'] as Map;
    if (d['mailed'] != true) {
      await showDialog(
        context: context,
        builder: (c) => AlertDialog(
          title: const Text('Invitation créée'),
          content: SelectableText(
            'L’e-mail n’a pas pu être envoyé. Transmettez ce lien à la personne invitée :\n\n${d['link']}',
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(c),
              child: const Text('Fermer'),
            ),
          ],
        ),
      );
    }
  }

  Future<void> role(Map m, Map<String, String> roles) async {
    String v = '${m['role_key']}';
    final ok = await showDialog<bool>(
      context: context,
      builder: (c) => StatefulBuilder(
        builder: (c, set) => AlertDialog(
          title: Text('Rôle de ${m['name']}'),
          content: Select<String>(
            'Rôle',
            items: roles,
            value: v,
            onChanged: (x) => set(() => v = x ?? v),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(c, false),
              child: const Text('Annuler'),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(c, true),
              child: const Text('Enregistrer'),
            ),
          ],
        ),
      ),
    );
    if (ok != true || v == m['role_key'] || !mounted) return;
    await act(
      context,
      () => context.session.api.put('/merchant/team/members/${m['id']}', {
        'role': v,
      }),
      success: 'Rôle modifié.',
    );
    key.currentState?.reload();
  }

  Future<void> revoke(Map m) async {
    if (!await confirm(
      context,
      title: 'Retirer ${m['name']} ?',
      body: 'Son accès à l’organisation est révoqué immédiatement sur tous ses appareils.',
      ok: 'Retirer',
    ))
      return;
    if (!mounted) return;
    await act(
      context,
      () => context.session.api.delete('/merchant/team/members/${m['id']}'),
      success: 'Accès révoqué.',
    );
    key.currentState?.reload();
  }

  Future<void> cancelInvite(Map i) async {
    if (!await confirm(
      context,
      title: 'Annuler l’invitation ?',
      body: 'Le lien envoyé à ${i['email']} ne fonctionnera plus.',
      ok: 'Annuler l’invitation',
    ))
      return;
    if (!mounted) return;
    await act(
      context,
      () => context.session.api.delete('/merchant/team/invitations/${i['id']}'),
      success: 'Invitation annulée.',
    );
    key.currentState?.reload();
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    final manage = s.can('team.manage');
    return Scaffold(
      appBar: AppBar(title: const Text('Équipe')),
      body: Loader(
        key: key,
        load: () => s.api.get('/merchant/team'),
        builder: (c, d, reload) {
          final roles = {
            for (final r in (d['roles'] as List)) '${r['key']}': '${r['name']}',
          };
          final inv = (d['invitations'] as List).cast<Map>();
          return PageBody(
            bottom: manage
                ? Btn(
                    'Inviter un membre',
                    icon: Icons.person_add_alt,
                    onPressed: () => invite(roles),
                  )
                : null,
            children: [
              const Alert(
                'Propriétaire : tous les droits. Employé expédition : lots, envois, étiquettes, assistance. Comptable : factures, dépenses, encaissements, reversements.',
                tone: Tone.info,
              ),
              const SizedBox(height: 12),
              H('Membres (${(d['members'] as List).length})'),
              for (final m in (d['members'] as List))
                Box(
                  child: Row(
                    children: [
                      CircleAvatar(
                        backgroundColor: C.primarySoft,
                        child: Text(
                          '${m['name']}'.isEmpty
                              ? '?'
                              : '${m['name']}'[0].toUpperCase(),
                          style: const TextStyle(color: C.primaryDark),
                        ),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              '${m['name']}${m['me'] == true ? ' (vous)' : ''}',
                              style: const TextStyle(
                                fontWeight: FontWeight.w600,
                              ),
                            ),
                            Text(
                              '${m['email']}',
                              style: const TextStyle(
                                color: C.muted,
                                fontSize: 12,
                              ),
                            ),
                            const SizedBox(height: 4),
                            Wrap(
                              spacing: 6,
                              children: [
                                Pill('${m['role']}', tone: Tone.primary),
                                if (m['status'] != 'active')
                                  Pill('${m['status']}', tone: Tone.warn),
                              ],
                            ),
                          ],
                        ),
                      ),
                      if (manage && m['me'] != true)
                        PopupMenuButton<String>(
                          tooltip: 'Actions',
                          onSelected: (a) =>
                              a == 'role' ? role(m, roles) : revoke(m),
                          itemBuilder: (_) => const [
                            PopupMenuItem(
                              value: 'role',
                              child: Text('Changer le rôle'),
                            ),
                            PopupMenuItem(
                              value: 'revoke',
                              child: Text('Retirer l’accès'),
                            ),
                          ],
                        ),
                    ],
                  ),
                ),
              if (inv.isNotEmpty) H('Invitations en attente (${inv.length})'),
              for (final i in inv)
                Box(
                  child: Row(
                    children: [
                      const Icon(Icons.mail_outline, color: C.muted),
                      const SizedBox(width: 12),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              '${i['email']}',
                              style: const TextStyle(
                                fontWeight: FontWeight.w600,
                              ),
                            ),
                            Text(
                              '${i['role']} · ${i['expired'] == true ? 'expirée' : 'expire le ${Fmt.date(i['expires_at'])}'}',
                              style: TextStyle(
                                color: i['expired'] == true ? C.error : C.muted,
                                fontSize: 12,
                              ),
                            ),
                          ],
                        ),
                      ),
                      if (manage)
                        IconButton(
                          tooltip: 'Annuler l’invitation',
                          icon: const Icon(Icons.close),
                          onPressed: () => cancelInvite(i),
                        ),
                    ],
                  ),
                ),
            ],
          );
        },
      ),
    );
  }
}

class InviteDialog extends StatefulWidget {
  const InviteDialog({super.key, required this.roles});
  final Map<String, String> roles;
  @override
  State<InviteDialog> createState() => _InviteDialogState();
}

class _InviteDialogState extends State<InviteDialog> {
  final email = TextEditingController(), name = TextEditingController();
  String role = 'merchant_shipper';
  Map<String, String> fields = {};
  bool busy = false;

  @override
  Widget build(BuildContext context) => AlertDialog(
    title: const Text('Inviter un membre'),
    content: SingleChildScrollView(
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          Field(
            'E-mail',
            controller: email,
            keyboard: TextInputType.emailAddress,
            error: fields['email'],
            required: true,
          ),
          Field('Nom (facultatif)', controller: name, error: fields['name']),
          Select<String>(
            'Rôle',
            items: widget.roles,
            value: role,
            onChanged: (v) => setState(() => role = v ?? role),
            error: fields['role'],
          ),
        ],
      ),
    ),
    actions: [
      TextButton(
        onPressed: () => Navigator.pop(context),
        child: const Text('Annuler'),
      ),
      FilledButton(
        onPressed: busy
            ? null
            : () async {
                setState(() => busy = true);
                final r = await act(
                  context,
                  () => context.session.api.post('/merchant/team/invitations', {
                    'email': email.text.trim(),
                    if (name.text.trim().isNotEmpty) 'name': name.text.trim(),
                    'role': role,
                  }),
                  success: 'Invitation envoyée.',
                  onError: (e) => setState(() => fields = e.fields),
                );
                if (!mounted) return;
                setState(() => busy = false);
                if (r != null && context.mounted)
                  Navigator.pop(context, r as Map);
              },
        child: const Text('Inviter'),
      ),
    ],
  );
}
