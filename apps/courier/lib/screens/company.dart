import 'package:material_ui/material_ui.dart';

import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';

/// D43 — invitations des entreprises : le livreur accepte ou refuse (une entreprise à la fois).
class InvitationsBox extends StatefulWidget {
  const InvitationsBox({super.key});
  @override
  State<InvitationsBox> createState() => _InvitationsBoxState();
}

class _InvitationsBoxState extends State<InvitationsBox> {
  String? busy;

  Future<void> answer(Map i, bool accept) async {
    final s = context.session;
    if (accept) {
      final current = s.me['independent'] == true ? '' : ' Vous quitterez ${s.me['company'] ?? 'votre entreprise actuelle'}.';
      final ok = await confirm(
        context,
        title: 'Rejoindre ${i['company']} ?',
        body: 'Vous recevrez les missions de cette entreprise. Une seule entreprise à la fois.$current',
        ok: 'Rejoindre',
        danger: false,
      );
      if (!ok || !mounted) return;
    }
    setState(() => busy = '${i['id']}');
    final r = await act(context, () => s.api.post('/courier/invitations/${i['id']}', {'accept': accept}), success: accept ? 'Vous avez rejoint ${i['company']}.' : 'Invitation refusée.');
    if (r is Map) s.setMe(r['me'] as Map);
    if (mounted) setState(() => busy = null);
  }

  @override
  Widget build(BuildContext context) {
    final list = (SessionScope.of(context).me['invitations'] as List?) ?? [];
    if (list.isEmpty) return const SizedBox.shrink();
    return Column(
      children: [
        for (final raw in list)
          Builder(
            builder: (_) {
              final i = raw as Map;
              return Box(
                color: C.primarySoft,
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      children: [
                        const Icon(Icons.mail_outline, color: C.primary),
                        const SizedBox(width: 8),
                        Expanded(
                          child: Text('${i['company']} vous invite à rejoindre sa flotte', style: const TextStyle(fontWeight: FontWeight.w800)),
                        ),
                      ],
                    ),
                    Text('Expire le ${Fmt.date('${i['expires_at']}')}', style: const TextStyle(color: C.muted, fontSize: 12)),
                    const SizedBox(height: 10),
                    Row(
                      children: [
                        Expanded(
                          child: Btn('Refuser', kind: K.o, small: true, loading: busy == '${i['id']}', onPressed: busy == null ? () => answer(i, false) : null),
                        ),
                        const SizedBox(width: 8),
                        Expanded(
                          child: Btn('Accepter', small: true, loading: busy == '${i['id']}', onPressed: busy == null ? () => answer(i, true) : null),
                        ),
                      ],
                    ),
                  ],
                ),
              );
            },
          ),
      ],
    );
  }
}

/// D43–D44 — entreprise actuelle et accord pour les colis des particuliers.
class CompanyBox extends StatefulWidget {
  const CompanyBox({super.key});
  @override
  State<CompanyBox> createState() => _CompanyBoxState();
}

class _CompanyBoxState extends State<CompanyBox> {
  bool saving = false;

  Future<void> setRequests(bool v) async {
    final s = context.session;
    setState(() => saving = true);
    final r = await act(context, () => s.api.post('/courier/requests-preference', {'enabled': v}), success: v ? 'Colis des particuliers activés.' : 'Colis des particuliers désactivés.');
    if (r is Map) s.setMe(r['me'] as Map);
    if (mounted) setState(() => saving = false);
  }

  Future<void> leave() async {
    final s = context.session;
    final ok = await confirm(
      context,
      title: 'Quitter ${s.me['company']} ?',
      body: 'Vous ne recevrez plus ses missions et redeviendrez livreur indépendant. Impossible avec une mission en cours ou un solde non versé.',
      ok: 'Quitter',
    );
    if (!ok || !mounted) return;
    setState(() => saving = true);
    final r = await act(context, () => s.api.post('/courier/company/leave', {'confirm': true}), success: 'Vous êtes maintenant indépendant.');
    if (r is Map) s.setMe(r['me'] as Map);
    if (mounted) setState(() => saving = false);
  }

  @override
  Widget build(BuildContext context) {
    final me = SessionScope.of(context).me;
    if (me['status'] != 'approved') return const SizedBox.shrink();
    final independent = me['independent'] == true;
    final allowed = me['marketplace'] == true;
    return Box(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Row(
            children: [
              Icon(Icons.business_outlined, size: 18, color: C.primary),
              SizedBox(width: 8),
              Text('Entreprise', style: TextStyle(fontWeight: FontWeight.w800, fontSize: 15)),
            ],
          ),
          const SizedBox(height: 8),
          Text(
            independent ? 'Indépendant : aucune entreprise. Une entreprise peut vous inviter avec votre e-mail ou votre numéro.' : 'Vous travaillez pour ${me['company'] ?? ''}.',
            style: const TextStyle(color: C.muted),
          ),
          if (!independent) ...[const SizedBox(height: 8), Btn('Quitter l’entreprise', kind: K.o, small: true, full: false, onPressed: saving ? null : leave)],
          const Divider(height: 24),
          SwitchListTile(
            contentPadding: EdgeInsets.zero,
            title: const Text('Colis des particuliers et commerçants'),
            subtitle: Text(allowed ? 'Recevoir les demandes proches de vous quand vous êtes en ligne.' : 'Votre entreprise ne l’a pas encore autorisé.'),
            value: me['marketplace_opt_in'] == true && allowed,
            onChanged: saving || !allowed ? null : setRequests,
          ),
        ],
      ),
    );
  }
}
