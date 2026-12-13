import 'package:material_ui/material_ui.dart';

import 'api.dart';

/// D51 : types de véhicules définis par le super administrateur (libellé + image), sans liste figée dans l'application.
class VehicleCatalog {
  static final notifier = ValueNotifier<List<Map>>(const []);

  static Future<void> load(Api api) async {
    try {
      set((await api.get('/vehicle-types') as Map)['data'] as List);
    } catch (_) {
      // hors ligne : on garde le dernier catalogue connu
    }
  }

  static void set(List list) => notifier.value = list.whereType<Map>().toList();

  static Map? of(String? code) => code == null ? null : notifier.value.cast<Map?>().firstWhere((v) => v?['value'] == code, orElse: () => null);
  static String? url(String? code) => of(code)?['image_url'] as String?;
  static String? label(String? code) => of(code)?['label'] as String?;

  /// Libellé affiché : catalogue, sinon le code brut.
  static String name(Object? code) => label(code as String?) ?? (code ?? '—').toString();
}

/// Image du véhicule venant du tableau de bord ; pictogramme neutre si absente ou hors ligne.
class VehicleImage extends StatelessWidget {
  const VehicleImage(this.code, {super.key, this.size = 48, this.url});
  final String? code;
  final double size;

  /// URL fournie directement (liste de configuration) ; sinon lue dans le catalogue.
  final String? url;

  @override
  Widget build(BuildContext context) => ValueListenableBuilder(
    valueListenable: VehicleCatalog.notifier,
    builder: (context, _, _) {
      final u = url ?? VehicleCatalog.url(code);
      final fallback = Icon(Icons.local_shipping_outlined, size: size * .6, color: Colors.black45);
      if (u == null) {
        return SizedBox(
          width: size,
          height: size,
          child: Center(child: fallback),
        );
      }
      return Image.network(
        u,
        width: size,
        height: size,
        fit: BoxFit.contain,
        filterQuality: FilterQuality.medium,
        excludeFromSemantics: true,
        errorBuilder: (_, _, _) => SizedBox(
          width: size,
          height: size,
          child: Center(child: fallback),
        ),
      );
    },
  );
}
