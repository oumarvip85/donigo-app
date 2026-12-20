import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../core/pro.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';

/// Moyen de paiement de l'article : espèces ou mobile money (choix du destinataire, ou du livreur pour la remise au vendeur).
Future<String?> pickArticleMethod(BuildContext context, {required String title, required String body, String cash = 'Reçu en espèces', String momo = 'Reçu par mobile money'}) => showDialog<String>(
  context: context,
  builder: (c) => AlertDialog(
    title: Text(title),
    content: Text(body),
    actionsAlignment: MainAxisAlignment.center,
    actionsOverflowDirection: VerticalDirection.down,
    actions: [
      SizedBox(
        width: double.infinity,
        child: FilledButton(key: const Key('method-cash'), onPressed: () => Navigator.pop(c, 'cash'), child: Text(cash)),
      ),
      SizedBox(
        width: double.infinity,
        child: OutlinedButton(key: const Key('method-momo'), onPressed: () => Navigator.pop(c, 'mobile_money'), child: Text(momo)),
      ),
      TextButton(onPressed: () => Navigator.pop(c), child: const Text('Annuler')),
    ],
  ),
);

/// Remise de la somme d'un article au vendeur : déclaration du livreur, confirmée ensuite par le vendeur dans son application.
Future<bool> handArticle(BuildContext context, String missionId, Map a) async {
  final amt = a['collected_xof'] ?? a['article_xof'];
  final m = await pickArticleMethod(
    context,
    title: 'Somme remise au vendeur ?',
    body: 'Confirmez avoir remis ${Fmt.xof(amt)} au vendeur. Il confirmera la réception dans son application.',
    cash: 'Remis en espèces',
    momo: 'Envoyé par mobile money',
  );
  if (m == null || !context.mounted) return false;
  final r = await act(context, () => context.session.api.post('/courier/missions/$missionId/article-handed', {'method': m}), success: 'Remise enregistrée. Le vendeur va confirmer.');
  return r != null;
}

/// Sommes d'articles encaissées auprès des destinataires et à remettre aux vendeurs.
class ArticlesScreen extends StatelessWidget {
  const ArticlesScreen({super.key});

  static const _status = {'collected': ('À remettre au vendeur', Tone.warn), 'handed': ('Remise déclarée, en attente du vendeur', Tone.info)};

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: const Text('Sommes à remettre'),
      leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: () => back(context, '/accueil')),
    ),
    body: Loader(
      load: () => context.session.api.get('/courier/articles'),
      builder: (c, d, reload) {
        final g = d['data'] as Map;
        final items = (g['items'] as List?) ?? [];
        return PageBody(
          children: [
            HeroBanner(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const Text('Total à remettre aux vendeurs', style: TextStyle(fontWeight: FontWeight.w700)),
                  const SizedBox(height: 4),
                  Text(
                    Fmt.xof(g['total_xof']),
                    key: const Key('articles-total'),
                    style: const TextStyle(fontSize: 30, fontWeight: FontWeight.w800),
                  ),
                  const SizedBox(height: 4),
                  const Text('Prix des articles encaissés auprès des destinataires.'),
                ],
              ),
            ),
            if (g['blocked'] == true)
              const Alert('Nouvelles courses bloquées : remettez d’abord aux vendeurs les sommes encaissées.', tone: Tone.error)
            else if (g['remit_hours'] != null)
              Alert('Remettez chaque somme au vendeur dans les ${g['remit_hours']} h suivant la livraison, sinon vous ne pourrez plus prendre de course.'),
            if (items.isEmpty) const Empty(title: 'Aucune somme à remettre', icon: Icons.check_circle_outline),
            for (final a in items)
              ProCard(
                key: Key('article-${a['id']}'),
                padding: const EdgeInsets.all(14),
                children: [
                  Row(
                    children: [
                      Expanded(
                        child: Text(Fmt.xof(a['collected_xof'] ?? a['article_xof']), style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w800)),
                      ),
                      const SizedBox(width: 8),
                      Flexible(
                        child: FittedBox(
                          fit: BoxFit.scaleDown,
                          alignment: Alignment.centerRight,
                          child: Pill(_status[a['status']]?.$1 ?? '${a['status']}', tone: _status[a['status']]?.$2 ?? Tone.neutral),
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 6),
                  Text('Vendeur : ${a['seller']?['name'] ?? '—'} · ${a['seller']?['commune'] ?? ''}', style: const TextStyle(fontWeight: FontWeight.w600)),
                  Text('Course ${a['reference']} · ${a['route']} · livrée ${Fmt.dt(a['delivered_at'])}', style: const TextStyle(color: C.muted, fontSize: 13)),
                  if (a['disputed_at'] != null && a['status'] == 'collected')
                    const Padding(
                      padding: EdgeInsets.only(top: 6),
                      child: Text(
                        'Le vendeur indique ne pas avoir reçu la somme.',
                        style: TextStyle(color: C.error, fontWeight: FontWeight.w600),
                      ),
                    ),
                  const SizedBox(height: 10),
                  Row(
                    children: [
                      if (a['seller']?['phone'] != null)
                        Expanded(
                          child: Btn(
                            'Appeler',
                            icon: Icons.call_outlined,
                            kind: K.o,
                            small: true,
                            onPressed: () => launchUrl(Uri.parse('tel:${a['seller']['phone']}'), mode: LaunchMode.externalApplication),
                          ),
                        ),
                      if (a['status'] == 'collected') ...[
                        const SizedBox(width: 8),
                        Expanded(
                          child: Btn(
                            'Somme remise',
                            key: Key('hand-${a['id']}'),
                            icon: Icons.check,
                            small: true,
                            onPressed: () async {
                              if (await handArticle(context, '${a['id']}', a as Map)) await reload();
                            },
                          ),
                        ),
                      ],
                    ],
                  ),
                ],
              ),
          ],
        );
      },
    ),
  );
}
