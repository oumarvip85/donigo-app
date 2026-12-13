import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';
import 'package:flutter_native_contact_picker/flutter_native_contact_picker.dart';

import 'theme.dart';
import 'ui.dart';

/// Sélecteur système du répertoire (aucune permission de lecture des contacts :
/// l'utilisateur choisit lui-même un numéro). Indisponible sur le web.
bool get contactsAvailable => !kIsWeb && (defaultTargetPlatform == TargetPlatform.android || defaultTargetPlatform == TargetPlatform.iOS);

/// Numéro ivoirien sur 10 chiffres, sans indicatif ; null si le numéro n'est pas ivoirien.
String? ciLocal(String raw) {
  var d = raw.replaceAll(RegExp(r'\D'), '');
  if (d.startsWith('00')) d = d.substring(2);
  if (d.startsWith('225') && d.length == 13) d = d.substring(3);
  return d.length == 10 ? d : null;
}

/// Ouvre le répertoire ; renvoie (nom, numéro sur 10 chiffres) ou null.
Future<({String? name, String phone})?> pickContactPhone(BuildContext context) async {
  try {
    String raw;
    String? fullName;
    if (defaultTargetPlatform == TargetPlatform.android) {
      // Android : sélecteur natif limité aux applications de contacts (MainActivity, canal donigo/contacts)
      final m = await const MethodChannel('donigo/contacts').invokeMapMethod<String, Object?>('pickPhone');
      if (m == null) return null;
      raw = '${m['phone'] ?? ''}';
      fullName = m['name'] as String?;
    } else {
      final c = await FlutterNativeContactPicker().selectPhoneNumber();
      if (c == null) return null;
      raw = c.selectedPhoneNumber ?? (c.phoneNumbers?.isNotEmpty == true ? c.phoneNumbers!.first : '');
      fullName = c.fullName;
    }
    final local = ciLocal(raw);
    if (local == null) {
      if (context.mounted) toast(context, 'Ce numéro n’est pas un numéro de Côte d’Ivoire (10 chiffres).', error: true);
      return null;
    }
    final n = fullName?.trim();
    return (name: n == null || n.isEmpty ? null : n, phone: local);
  } catch (_) {
    if (context.mounted) toast(context, 'Impossible d’ouvrir le répertoire.', error: true);
    return null;
  }
}

/// Bouton « Répertoire » à placer en fin de champ téléphone.
class ContactButton extends StatelessWidget {
  const ContactButton({super.key, required this.onPicked});
  final void Function(String? name, String phone) onPicked;

  @override
  Widget build(BuildContext context) {
    if (!contactsAvailable) return const SizedBox.shrink();
    return IconButton(
      tooltip: 'Choisir dans le répertoire',
      icon: const Icon(Icons.contacts_outlined, color: C.primary),
      onPressed: () async {
        final r = await pickContactPhone(context);
        if (r != null) onPicked(r.name, r.phone);
      },
    );
  }
}
