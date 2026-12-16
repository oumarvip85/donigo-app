import 'package:material_ui/material_ui.dart';

import 'theme.dart';

/// Ville de l'utilisateur (liste réglée dans le tableau de bord, Paramètres → Localisation).
/// Sert à ouvrir certaines fonctions ville par ville.
Future<String?> pickCity(BuildContext context, List cities, String? current) => showModalBottomSheet<String>(
  context: context,
  showDragHandle: true,
  builder: (c) => SafeArea(
    child: ListView(
      shrinkWrap: true,
      children: [
        const Padding(
          padding: EdgeInsets.fromLTRB(20, 0, 20, 8),
          child: Text('Votre ville', style: TextStyle(fontSize: 18, fontWeight: FontWeight.w800)),
        ),
        for (final v in cities)
          ListTile(
            key: Key('city-$v'),
            title: Text('$v', style: const TextStyle(fontWeight: FontWeight.w600)),
            trailing: v == current ? Icon(Icons.check_circle, color: C.primary) : null,
            onTap: () => Navigator.pop(c, '$v'),
          ),
      ],
    ),
  ),
);

/// Carte « Dans quelle ville êtes-vous ? » affichée tant que la ville n'est pas choisie.
class CityPromptCard extends StatelessWidget {
  const CityPromptCard({super.key, required this.onChoose, required this.onDismiss});
  final VoidCallback onChoose, onDismiss;

  @override
  Widget build(BuildContext context) => Material(
    key: const Key('city-prompt'),
    color: Colors.white,
    elevation: 3,
    shadowColor: Colors.black26,
    borderRadius: BorderRadius.circular(14),
    child: Padding(
      padding: const EdgeInsets.fromLTRB(14, 6, 4, 6),
      child: Row(
        children: [
          Icon(Icons.location_city_outlined, color: C.primary),
          const SizedBox(width: 10),
          const Expanded(
            child: Text('Dans quelle ville êtes-vous ?', style: TextStyle(fontWeight: FontWeight.w700)),
          ),
          TextButton(key: const Key('city-choose'), onPressed: onChoose, child: const Text('Choisir')),
          IconButton(tooltip: 'Plus tard', onPressed: onDismiss, icon: const Icon(Icons.close, size: 20)),
        ],
      ),
    ),
  );
}
