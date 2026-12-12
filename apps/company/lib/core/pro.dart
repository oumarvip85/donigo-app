import 'package:material_ui/material_ui.dart';

import 'theme.dart';

/// Composants visuels partagés de l'application Entreprise (même langage que les applications expéditeur et livreur).

const onPink = TextStyle(color: Colors.white, fontWeight: FontWeight.w700);

/// Bannière dégradée couleur primaire, bulles décoratives, textes blancs en gras.
class HeroBanner extends StatelessWidget {
  const HeroBanner({super.key, required this.child, this.padding = const EdgeInsets.all(20), this.margin = const EdgeInsets.only(bottom: 16)});
  final Widget child;
  final EdgeInsets padding;
  final EdgeInsets margin;

  @override
  Widget build(BuildContext context) => Container(
    margin: margin,
    clipBehavior: Clip.antiAlias,
    decoration: BoxDecoration(
      gradient: const LinearGradient(colors: [C.plum, C.heroEnd, C.primary], begin: Alignment.bottomLeft, end: Alignment.topRight),
      borderRadius: BorderRadius.circular(20),
      boxShadow: [BoxShadow(color: C.primary.withValues(alpha: .28), blurRadius: 18, offset: const Offset(0, 8))],
    ),
    child: Stack(
      children: [
        Positioned(right: -40, top: -50, child: _bubble(170)),
        Positioned(right: -70, bottom: -90, child: _bubble(220)),
        Padding(
          padding: padding,
          child: DefaultTextStyle.merge(style: onPink, child: child),
        ),
      ],
    ),
  );

  static Widget _bubble(double d) => Container(
    width: d,
    height: d,
    decoration: BoxDecoration(shape: BoxShape.circle, color: Colors.white.withValues(alpha: .08)),
  );
}

/// Petite tuile chiffrée sur fond magenta (blanc translucide).
class PinkStat extends StatelessWidget {
  const PinkStat(this.label, this.value, {super.key});
  final String label;
  final String value;
  @override
  Widget build(BuildContext context) => Container(
    padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
    decoration: BoxDecoration(color: Colors.white.withValues(alpha: .14), borderRadius: BorderRadius.circular(14)),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(
          label,
          style: const TextStyle(color: Colors.white, fontSize: 12, fontWeight: FontWeight.w700),
        ),
        const SizedBox(height: 2),
        FittedBox(
          fit: BoxFit.scaleDown,
          alignment: Alignment.centerLeft,
          child: Text(
            value,
            style: const TextStyle(color: Colors.white, fontSize: 18, fontWeight: FontWeight.w800),
          ),
        ),
      ],
    ),
  );
}

/// Carte blanche arrondie avec titre facultatif (icône + texte) et action à droite.
class ProCard extends StatelessWidget {
  const ProCard({super.key, this.title, this.icon, this.trailing, required this.children, this.onTap, this.color = C.surface, this.padding = const EdgeInsets.all(16)});
  final String? title;
  final IconData? icon;
  final Widget? trailing;
  final List<Widget> children;
  final VoidCallback? onTap;
  final Color color;
  final EdgeInsets padding;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(bottom: 12),
    child: Material(
      type: MaterialType.transparency,
      child: Ink(
        decoration: BoxDecoration(
          color: color,
          borderRadius: BorderRadius.circular(16),
          border: Border.all(color: C.border),
          boxShadow: const [BoxShadow(color: Color(0x0A000000), blurRadius: 8, offset: Offset(0, 2))],
        ),
        child: InkWell(
          borderRadius: BorderRadius.circular(16),
          onTap: onTap,
          child: Container(
            width: double.infinity,
            padding: padding,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                if (title != null) ...[
                  Row(
                    children: [
                      if (icon != null) ...[Icon(icon, size: 18, color: C.primary), const SizedBox(width: 8)],
                      Expanded(
                        child: Text(title!, style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15)),
                      ),
                      ?trailing,
                    ],
                  ),
                  const SizedBox(height: 12),
                ],
                ...children,
              ],
            ),
          ),
        ),
      ),
    ),
  );
}

/// Ligne « icône · libellé ......... valeur » avec séparateurs.
Widget infoRows(List<(IconData, String, Object)> rows) => Column(
  children: [
    for (var i = 0; i < rows.length; i++) ...[
      if (i > 0) const Divider(height: 1),
      Padding(
        padding: const EdgeInsets.symmetric(vertical: 10),
        child: Row(
          children: [
            Icon(rows[i].$1, size: 18, color: C.muted),
            const SizedBox(width: 10),
            Text(rows[i].$2, style: const TextStyle(color: C.muted)),
            const SizedBox(width: 12),
            Expanded(
              child: Align(
                alignment: Alignment.centerRight,
                child: rows[i].$3 is Widget
                    ? rows[i].$3 as Widget
                    : Text(
                        '${rows[i].$3}',
                        textAlign: TextAlign.right,
                        style: const TextStyle(fontWeight: FontWeight.w700),
                      ),
              ),
            ),
          ],
        ),
      ),
    ],
  ],
);

/// Départ / arrivée reliés par un trait (collecte magenta, livraison verte).
class RouteStops extends StatelessWidget {
  const RouteStops({super.key, required this.from, required this.to, this.fromCaption, this.toCaption, this.dense = false});
  final String from, to;
  final String? fromCaption, toCaption;
  final bool dense;

  Widget _stop(bool first, String? caption, String text) => IntrinsicHeight(
    child: Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        SizedBox(
          width: 22,
          child: Column(
            children: [
              Padding(
                padding: const EdgeInsets.only(top: 2),
                child: Icon(first ? Icons.radio_button_checked : Icons.location_on, size: 18, color: first ? C.primary : C.success),
              ),
              if (first)
                Expanded(
                  child: Container(width: 2, margin: const EdgeInsets.symmetric(vertical: 3), color: C.border),
                ),
            ],
          ),
        ),
        const SizedBox(width: 8),
        Expanded(
          child: Padding(
            padding: EdgeInsets.only(bottom: first ? (dense ? 8 : 14) : 0),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                if (caption != null) Text(caption, style: const TextStyle(color: C.muted, fontSize: 12)),
                Text(
                  text,
                  maxLines: dense ? 1 : 3,
                  overflow: TextOverflow.ellipsis,
                  style: TextStyle(fontWeight: FontWeight.w700, fontSize: dense ? 15 : 14),
                ),
              ],
            ),
          ),
        ),
      ],
    ),
  );

  @override
  Widget build(BuildContext context) => Column(children: [_stop(true, fromCaption, from), _stop(false, toCaption, to)]);
}

/// Frise des 4 étapes d'une course ; [idx] = étape en cours, 4 = toutes terminées.
class StepBar extends StatelessWidget {
  const StepBar(this.idx, {super.key, this.onPink = false, this.labels = const ['Attribuée', 'Collecté', 'En route', 'Livrée']});
  final int idx;
  final bool onPink;
  final List<String> labels;

  @override
  Widget build(BuildContext context) {
    final col = onPink ? Colors.white : (idx >= 4 ? C.success : C.primary);
    final off = onPink ? Colors.white.withValues(alpha: .35) : C.border;
    Widget line(bool on, bool show) => Expanded(child: Container(height: 3, color: !show ? Colors.transparent : (on ? col : off)));
    Widget dot(int i) {
      if (i < idx) {
        return Container(
          width: 22,
          height: 22,
          decoration: BoxDecoration(color: col, shape: BoxShape.circle),
          child: Icon(Icons.check, size: 14, color: onPink ? C.primary : Colors.white),
        );
      }
      if (i == idx) {
        return Container(
          width: 22,
          height: 22,
          alignment: Alignment.center,
          decoration: BoxDecoration(color: col.withValues(alpha: .3), shape: BoxShape.circle),
          child: Container(
            width: 12,
            height: 12,
            decoration: BoxDecoration(color: col, shape: BoxShape.circle),
          ),
        );
      }
      return Container(
        width: 16,
        height: 16,
        margin: const EdgeInsets.all(3),
        decoration: BoxDecoration(color: off, shape: BoxShape.circle),
      );
    }

    return Semantics(
      label: idx >= 4 ? 'Toutes les étapes terminées' : 'Étape en cours : ${labels[idx]}',
      child: ExcludeSemantics(
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            for (var i = 0; i < 4; i++)
              Expanded(
                child: Column(
                  children: [
                    Row(children: [line(i <= idx, i > 0), dot(i), line(i < idx, i < 3)]),
                    const SizedBox(height: 6),
                    Text(
                      labels[i],
                      textAlign: TextAlign.center,
                      style: TextStyle(
                        fontSize: 11,
                        color: onPink ? Colors.white : (i == idx || (idx >= 4 && i == 3) ? col : C.muted),
                        fontWeight: onPink || i == idx || (idx >= 4 && i == 3) ? FontWeight.w700 : FontWeight.w500,
                      ),
                    ),
                  ],
                ),
              ),
          ],
        ),
      ),
    );
  }
}

/// Historique vertical : événement le plus récent en haut.
class Timeline extends StatelessWidget {
  const Timeline(this.items, {super.key, this.finished = false});
  final List<(String, String)> items;
  final bool finished;

  @override
  Widget build(BuildContext context) => Column(
    children: [
      for (var i = 0; i < items.length; i++)
        IntrinsicHeight(
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              SizedBox(
                width: 24,
                child: Column(
                  children: [
                    if (i == 0 && !finished)
                      Container(
                        width: 18,
                        height: 18,
                        alignment: Alignment.center,
                        decoration: BoxDecoration(color: C.primary.withValues(alpha: .22), shape: BoxShape.circle),
                        child: Container(
                          width: 9,
                          height: 9,
                          decoration: const BoxDecoration(color: C.primary, shape: BoxShape.circle),
                        ),
                      )
                    else
                      Container(
                        width: 18,
                        height: 18,
                        decoration: BoxDecoration(color: i == 0 ? C.success : C.primary, shape: BoxShape.circle),
                        child: const Icon(Icons.check, size: 12, color: Colors.white),
                      ),
                    if (i < items.length - 1) Expanded(child: Container(width: 2, color: C.primary.withValues(alpha: .5))),
                  ],
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Padding(
                  padding: EdgeInsets.only(bottom: i < items.length - 1 ? 14 : 0),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(items[i].$1, style: const TextStyle(fontWeight: FontWeight.w600)),
                      Text(items[i].$2, style: const TextStyle(color: C.muted, fontSize: 12)),
                    ],
                  ),
                ),
              ),
            ],
          ),
        ),
    ],
  );
}

/// Ligne de menu (icône dans pastille rose, titre, sous-titre, chevron).
class MenuTile extends StatelessWidget {
  const MenuTile(this.icon, this.title, {super.key, this.subtitle, required this.onTap, this.badge = 0});
  final IconData icon;
  final String title;
  final String? subtitle;
  final VoidCallback onTap;
  final int badge;

  @override
  Widget build(BuildContext context) => InkWell(
    onTap: onTap,
    child: Padding(
      padding: const EdgeInsets.symmetric(vertical: 12),
      child: Row(
        children: [
          Container(
            width: 40,
            height: 40,
            decoration: BoxDecoration(color: C.primarySoft, borderRadius: BorderRadius.circular(12)),
            child: Badge(
              isLabelVisible: badge > 0,
              label: Text('$badge'),
              child: Icon(icon, color: C.primary, size: 22),
            ),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(title, style: const TextStyle(fontWeight: FontWeight.w700)),
                if (subtitle != null) Text(subtitle!, style: const TextStyle(color: C.muted, fontSize: 13)),
              ],
            ),
          ),
          const Icon(Icons.chevron_right, color: C.muted),
        ],
      ),
    ),
  );
}

/// Onglets en pilule (fond blanc, onglet actif magenta).
class PillTabs extends StatelessWidget {
  const PillTabs({super.key, required this.tabs, required this.value, required this.onChanged});
  final Map<String, String> tabs;
  final String value;
  final ValueChanged<String> onChanged;

  @override
  Widget build(BuildContext context) => Container(
    padding: const EdgeInsets.all(4),
    decoration: BoxDecoration(
      color: C.surface,
      borderRadius: BorderRadius.circular(14),
      border: Border.all(color: C.border),
    ),
    child: Row(
      children: [
        for (final e in tabs.entries)
          Expanded(
            child: Semantics(
              selected: e.key == value,
              button: true,
              child: InkWell(
                borderRadius: BorderRadius.circular(10),
                onTap: () => onChanged(e.key),
                child: AnimatedContainer(
                  duration: const Duration(milliseconds: 180),
                  padding: const EdgeInsets.symmetric(vertical: 10),
                  alignment: Alignment.center,
                  decoration: BoxDecoration(color: e.key == value ? C.primary : Colors.transparent, borderRadius: BorderRadius.circular(10)),
                  child: Text(
                    e.value,
                    style: TextStyle(fontWeight: FontWeight.w800, color: e.key == value ? Colors.white : C.muted),
                  ),
                ),
              ),
            ),
          ),
      ],
    ),
  );
}

/// Étape (0..4) d'une course à partir de son statut.
int? stepOf(String? s) => switch (s) {
  'ASSIGNED' || 'EN_ROUTE_PICKUP' || 'ARRIVED_PICKUP' => 1,
  'COLLECTED' || 'EN_ROUTE_DROPOFF' || 'ARRIVED_DROPOFF' || 'FAILED_ATTEMPT' || 'RESCHEDULED' => 2,
  'DELIVERED' => 4,
  _ => null,
};

String initials(String? name) {
  final p = (name ?? '').trim().split(RegExp(r'\s+')).where((x) => x.isNotEmpty).toList();
  if (p.isEmpty) return '?';
  return (p.first[0] + (p.length > 1 ? p.last[0] : '')).toUpperCase();
}

/// « +2250707070707 » → « +225 07 07 07 07 07 ».
String fmtPhone(Object? p) {
  final s = '${p ?? ''}';
  final d = s.replaceAll(RegExp(r'\D'), '');
  if (d.length != 13 || !d.startsWith('225')) return s;
  final n = d.substring(3);
  return '+225 ${[for (var k = 0; k < 10; k += 2) n.substring(k, k + 2)].join(' ')}';
}

/// Onglets en pastilles défilants (trop nombreux pour [PillTabs]).
class ScrollPills extends StatelessWidget {
  const ScrollPills({super.key, required this.tabs, required this.value, required this.onChanged, this.counts = const {}});
  final Map<String, String> tabs;
  final String value;
  final ValueChanged<String> onChanged;
  final Map<String, int> counts;

  @override
  Widget build(BuildContext context) => SizedBox(
    height: 40,
    child: ListView(
      scrollDirection: Axis.horizontal,
      padding: const EdgeInsets.symmetric(horizontal: 16),
      children: [
        for (final e in tabs.entries)
          Padding(
            padding: const EdgeInsets.only(right: 8),
            child: Semantics(
              selected: e.key == value,
              button: true,
              child: InkWell(
                borderRadius: BorderRadius.circular(20),
                onTap: () => onChanged(e.key),
                child: AnimatedContainer(
                  duration: const Duration(milliseconds: 180),
                  padding: const EdgeInsets.symmetric(horizontal: 16),
                  alignment: Alignment.center,
                  decoration: BoxDecoration(
                    color: e.key == value ? C.primary : C.surface,
                    borderRadius: BorderRadius.circular(20),
                    border: Border.all(color: e.key == value ? C.primary : C.border),
                  ),
                  child: Text(
                    counts[e.key] != null ? '${e.value} · ${counts[e.key]}' : e.value,
                    style: TextStyle(fontWeight: FontWeight.w800, color: e.key == value ? Colors.white : C.muted),
                  ),
                ),
              ),
            ),
          ),
      ],
    ),
  );
}

/// Pastille d'initiales ; point vert/gris si [online] est renseigné.
class Avatar extends StatelessWidget {
  const Avatar(this.name, {super.key, this.online, this.size = 44, this.onPink = false});
  final String? name;
  final bool? online;
  final double size;
  final bool onPink;

  @override
  Widget build(BuildContext context) => SizedBox(
    width: size,
    height: size,
    child: Stack(
      children: [
        Container(
          width: size,
          height: size,
          alignment: Alignment.center,
          decoration: BoxDecoration(
            shape: BoxShape.circle,
            color: onPink ? Colors.white : null,
            gradient: onPink ? null : const LinearGradient(colors: [C.heroEnd, C.primary], begin: Alignment.bottomLeft, end: Alignment.topRight),
          ),
          child: Text(
            initials(name),
            style: TextStyle(color: onPink ? C.primary : Colors.white, fontWeight: FontWeight.w800, fontSize: size * .36),
          ),
        ),
        if (online != null)
          Positioned(
            right: 0,
            bottom: 0,
            child: Container(
              width: size * .3,
              height: size * .3,
              decoration: BoxDecoration(
                shape: BoxShape.circle,
                color: online! ? C.success : C.switchOff,
                border: Border.all(color: Colors.white, width: 2),
              ),
            ),
          ),
      ],
    ),
  );
}

/// Petite étiquette sur fond blanc translucide (dans une bannière magenta).
class PinkTag extends StatelessWidget {
  const PinkTag(this.text, {super.key, this.icon});
  final String text;
  final IconData? icon;
  @override
  Widget build(BuildContext context) => Container(
    padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
    decoration: BoxDecoration(color: Colors.white.withValues(alpha: .18), borderRadius: BorderRadius.circular(20)),
    child: Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        if (icon != null) ...[Icon(icon, size: 14, color: Colors.white), const SizedBox(width: 4)],
        Text(
          text,
          style: const TextStyle(color: Colors.white, fontSize: 12, fontWeight: FontWeight.w700),
        ),
      ],
    ),
  );
}
