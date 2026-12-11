import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/theme.dart';
import '../core/ui.dart';

/// Ligne de mission réutilisée (accueil, liste, fiche livreur).
class MissionTile extends StatelessWidget {
  const MissionTile(this.m, {super.key});
  final Map m;

  @override
  Widget build(BuildContext context) => Box(
    onTap: () => context.push('/missions/${m['id']}'),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Row(
          children: [
            Expanded(child: Text('${m['reference']}', style: const TextStyle(fontWeight: FontWeight.w700))),
            Pill('${m['status_label']}', tone: shipmentTone('${m['status']}')),
          ],
        ),
        const SizedBox(height: 6),
        Text('${m['origin'] ?? '—'} – ${m['destination'] ?? '—'}'),
        const SizedBox(height: 4),
        Wrap(
          spacing: 8,
          runSpacing: 4,
          children: [
            Text(m['courier'] != null ? 'Livreur : ${m['courier']}' : 'Non attribuée', style: TextStyle(color: m['courier'] != null ? C.muted : C.warn)),
            if (m['due_at'] != null) Text('Échéance ${Fmt.dt(m['due_at'])}', style: TextStyle(color: m['late'] == true ? C.error : C.muted)),
            if (m['incident_open'] == true) const Pill('Incident', tone: Tone.warn),
          ],
        ),
      ],
    ),
  );
}

/// « Nom · téléphone » sans séparateur orphelin.
String joinDot(List<dynamic> parts) => parts.where((x) => x != null && '$x'.trim().isNotEmpty).join(' · ');

const paymentStatus = {'paid': 'Payé', 'awaiting': 'En attente de paiement', 'none': 'Aucun paiement', 'prepaid': 'Prépayé', 'refunded': 'Remboursé'};
