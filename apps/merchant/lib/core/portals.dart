import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../router.dart';
import 'theme.dart';

/// Liens vers les autres espaces (chacun a sa propre inscription/connexion).
class OtherPortals extends StatelessWidget {
  const OtherPortals(this.items, {super.key});
  final List<(String, String, String)> items; // (question, libellé, chemin)

  @override
  Widget build(BuildContext context) {
    final base = SessionScope.of(context).api.base;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        const Divider(height: 32),
        for (final (q, label, path) in items)
          Padding(
            padding: const EdgeInsets.only(bottom: 4),
            child: Wrap(
              alignment: WrapAlignment.center,
              crossAxisAlignment: WrapCrossAlignment.center,
              children: [
                Text(q, style: const TextStyle(color: C.muted)),
                TextButton(
                  onPressed: () => launchUrl(
                    Uri.parse('$base$path'),
                    webOnlyWindowName: '_self',
                  ),
                  child: Text(label),
                ),
              ],
            ),
          ),
      ],
    );
  }
}
