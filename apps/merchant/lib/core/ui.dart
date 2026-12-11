import 'package:material_ui/material_ui.dart';
import 'package:flutter/services.dart';
import 'package:go_router/go_router.dart';

import 'api.dart';
import 'theme.dart';

// ---------- Formats ----------
class Fmt {
  static String int_(num? v) {
    final s = (v ?? 0).round().abs().toString();
    final b = StringBuffer();
    for (var i = 0; i < s.length; i++) {
      if (i > 0 && (s.length - i) % 3 == 0) b.write('\u00A0');
      b.write(s[i]);
    }
    return (v ?? 0) < 0 ? '-$b' : '$b';
  }

  static String xof(num? v) => '${int_(v)} F CFA';
  static String two(int n) => n.toString().padLeft(2, '0');
  static DateTime? parse(dynamic v) =>
      v == null ? null : DateTime.tryParse('$v')?.toLocal();
  static String date(dynamic v) {
    final d = parse(v);
    return d == null ? '—' : '${two(d.day)}/${two(d.month)}/${d.year}';
  }

  static String dt(dynamic v) {
    final d = parse(v);
    return d == null
        ? '—'
        : '${two(d.day)}/${two(d.month)}/${d.year} ${two(d.hour)}:${two(d.minute)}';
  }

  static String time(dynamic v) {
    final d = parse(v);
    return d == null ? '—' : '${two(d.hour)}:${two(d.minute)}';
  }

  static String ymd(DateTime d) => '${d.year}-${two(d.month)}-${two(d.day)}';
}

// ---------- Boutons ----------
enum K { p, o, t, g, r }

class Btn extends StatelessWidget {
  const Btn(
    this.label, {
    super.key,
    this.onPressed,
    this.kind = K.p,
    this.loading = false,
    this.icon,
    this.full = true,
    this.small = false,
  });
  final String label;
  final VoidCallback? onPressed;
  final K kind;
  final bool loading;
  final IconData? icon;
  final bool full;
  final bool small;

  @override
  Widget build(BuildContext context) {
    final enabled = onPressed != null && !loading;
    final (bg, fg, side) = switch (kind) {
      K.p => (C.primary, Colors.white, BorderSide.none),
      K.g => (C.success, Colors.white, BorderSide.none),
      K.r => (C.error, Colors.white, BorderSide.none),
      K.o => (C.surface, C.primaryDark, const BorderSide(color: C.border)),
      K.t => (Colors.transparent, C.primaryDark, BorderSide.none),
    };
    final child = loading
        ? SizedBox(
            width: 20,
            height: 20,
            child: CircularProgressIndicator(
              strokeWidth: 2,
              color: kind == K.o || kind == K.t ? C.primary : Colors.white,
            ),
          )
        : Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              if (icon != null) ...[
                Icon(icon, size: 18),
                const SizedBox(width: 8),
              ],
              Flexible(
                child: Text(
                  label,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(fontWeight: FontWeight.w600),
                ),
              ),
            ],
          );
    final btn = TextButton(
      onPressed: enabled ? onPressed : null,
      style: TextButton.styleFrom(
        backgroundColor: enabled
            ? bg
            : (kind == K.t ? Colors.transparent : C.disabled),
        foregroundColor: fg,
        disabledForegroundColor: C.muted,
        minimumSize: Size(small ? 44 : 48, small ? 40 : 52),
        padding: EdgeInsets.symmetric(horizontal: small ? 12 : 18),
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(10),
          side: enabled ? side : BorderSide.none,
        ),
      ),
      child: child,
    );
    return full ? SizedBox(width: double.infinity, child: btn) : btn;
  }
}

// ---------- Champs ----------
class Field extends StatefulWidget {
  const Field(
    this.label, {
    super.key,
    this.controller,
    this.error,
    this.hint,
    this.help,
    this.keyboard,
    this.password = false,
    this.lines = 1,
    this.onChanged,
    this.enabled = true,
    this.required = false,
    this.formatters,
    this.autofill,
    this.initial,
    this.prefix,
  });
  final String label;
  /// Préfixe fixe affiché devant la saisie, non effaçable (ex. indicatif +225).
  final String? prefix;
  final TextEditingController? controller;
  final String? error;
  final String? hint;
  final String? help;
  final TextInputType? keyboard;
  final bool password;
  final int lines;
  final ValueChanged<String>? onChanged;
  final bool enabled;
  final bool required;
  final List<TextInputFormatter>? formatters;
  final Iterable<String>? autofill;
  final String? initial;

  @override
  State<Field> createState() => _FieldState();
}

class _FieldState extends State<Field> {
  bool hide = true;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 14),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          ExcludeSemantics(
            child: Text(
              widget.required ? '${widget.label} *' : widget.label,
              style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 14),
            ),
          ),
          const SizedBox(height: 6),
          Semantics(
            label: widget.label,
            child: TextFormField(
              controller: widget.controller,
              initialValue: widget.controller == null ? widget.initial : null,
              enabled: widget.enabled,
              obscureText: widget.password && hide,
              keyboardType: widget.keyboard,
              maxLines: widget.password ? 1 : widget.lines,
              onChanged: widget.onChanged,
              inputFormatters: widget.formatters,
              autofillHints: widget.autofill,
              decoration: InputDecoration(
                hintText: widget.hint,
                errorText: widget.error,
                prefixIcon: widget.prefix == null
                    ? null
                    : Padding(padding: const EdgeInsets.only(left: 14, right: 6), child: Text(widget.prefix!, style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w600))),
                prefixIconConstraints: const BoxConstraints(minWidth: 0, minHeight: 0),
                helperText: widget.help,
                helperMaxLines: 3,
                suffixIcon: widget.password
                    ? IconButton(
                        tooltip: hide
                            ? 'Afficher le mot de passe'
                            : 'Masquer le mot de passe',
                        icon: Icon(
                          hide
                              ? Icons.visibility_outlined
                              : Icons.visibility_off_outlined,
                        ),
                        onPressed: () => setState(() => hide = !hide),
                      )
                    : null,
              ),
            ),
          ),
        ],
      ),
    );
  }
}

class Select<T> extends StatelessWidget {
  const Select(
    this.label, {
    super.key,
    required this.items,
    required this.value,
    required this.onChanged,
    this.error,
    this.required = false,
    this.hint,
  });
  final String label;
  final Map<T, String> items;
  final T? value;
  final ValueChanged<T?> onChanged;
  final String? error;
  final bool required;
  final String? hint;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 14),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          ExcludeSemantics(
            child: Text(
              required ? '$label *' : label,
              style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 14),
            ),
          ),
          const SizedBox(height: 6),
          Semantics(
            label: label,
            child: DropdownButtonFormField<T>(
              key: ValueKey(value),
              initialValue: items.containsKey(value) ? value : null,
              isExpanded: true,
              hint: hint != null ? Text(hint!) : null,
              items: items.entries
                  .map(
                    (e) => DropdownMenuItem(
                      value: e.key,
                      child: Text(e.value, overflow: TextOverflow.ellipsis),
                    ),
                  )
                  .toList(),
              onChanged: onChanged,
              decoration: InputDecoration(errorText: error),
            ),
          ),
        ],
      ),
    );
  }
}

/// Bouton de choix [A] : carte sélectionnable.
class Choice extends StatelessWidget {
  const Choice({
    super.key,
    required this.title,
    this.subtitle,
    required this.selected,
    required this.onTap,
    this.trailing,
    this.enabled = true,
  });
  final String title;
  final String? subtitle;
  final bool selected;
  final VoidCallback onTap;
  final Widget? trailing;
  final bool enabled;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(bottom: 8),
    child: Semantics(
      selected: selected,
      button: true,
      child: InkWell(
        borderRadius: BorderRadius.circular(10),
        onTap: enabled ? onTap : null,
        child: Container(
          padding: const EdgeInsets.all(14),
          decoration: BoxDecoration(
            color: !enabled
                ? C.disabled
                : selected
                ? C.primarySoft
                : C.surface,
            borderRadius: BorderRadius.circular(10),
            border: Border.all(
              color: selected ? C.primary : C.border,
              width: selected ? 2 : 1,
            ),
          ),
          child: Row(
            children: [
              Icon(
                selected ? Icons.radio_button_checked : Icons.radio_button_off,
                color: selected ? C.primary : C.muted,
                size: 20,
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      title,
                      style: TextStyle(
                        fontWeight: FontWeight.w600,
                        color: enabled ? C.text : C.muted,
                      ),
                    ),
                    if (subtitle != null)
                      Text(
                        subtitle!,
                        style: const TextStyle(color: C.muted, fontSize: 13),
                      ),
                  ],
                ),
              ),
              ?trailing,
            ],
          ),
        ),
      ),
    ),
  );
}

/// Filtres [F] : puces.
class Chips<T> extends StatelessWidget {
  const Chips({
    super.key,
    required this.items,
    required this.value,
    required this.onChanged,
  });
  final Map<T, String> items;
  final T value;
  final ValueChanged<T> onChanged;

  @override
  Widget build(BuildContext context) => SingleChildScrollView(
    scrollDirection: Axis.horizontal,
    padding: const EdgeInsets.symmetric(vertical: 4),
    child: Row(
      children: items.entries
          .map(
            (e) => Padding(
              padding: const EdgeInsets.only(right: 8),
              child: ChoiceChip(
                label: Text(e.value),
                selected: e.key == value,
                showCheckmark: false,
                selectedColor: C.primarySoft,
                backgroundColor: C.surface,
                side: BorderSide(color: e.key == value ? C.primary : C.border),
                labelStyle: TextStyle(
                  color: e.key == value ? C.plum : C.text,
                  fontWeight: e.key == value
                      ? FontWeight.w600
                      : FontWeight.w400,
                ),
                onSelected: (_) => onChanged(e.key),
              ),
            ),
          )
          .toList(),
    ),
  );
}

// ---------- Surfaces ----------
class Box extends StatelessWidget {
  const Box({
    super.key,
    required this.child,
    this.onTap,
    this.padding = const EdgeInsets.all(16),
    this.color = C.surface,
    this.margin = const EdgeInsets.only(bottom: 12),
  });
  final Widget child;
  final VoidCallback? onTap;
  final EdgeInsets padding;
  final EdgeInsets margin;
  final Color color;

  @override
  Widget build(BuildContext context) => Padding(
    padding: margin,
    child: Material(
      color: color,
      borderRadius: BorderRadius.circular(12),
      child: InkWell(
        borderRadius: BorderRadius.circular(12),
        onTap: onTap,
        child: Container(
          width: double.infinity,
          padding: padding,
          decoration: BoxDecoration(
            borderRadius: BorderRadius.circular(12),
            border: Border.all(color: C.border),
            boxShadow: const [
              BoxShadow(
                color: Color(0x08000000),
                blurRadius: 4,
                offset: Offset(0, 1),
              ),
            ],
          ),
          child: child,
        ),
      ),
    ),
  );
}

enum Tone { success, warn, error, info, neutral, primary }

(Color, Color, IconData) toneOf(Tone t) => switch (t) {
  Tone.success => (C.successSoft, C.success, Icons.check_circle_outline),
  Tone.warn => (C.warnSoft, C.warn, Icons.warning_amber_rounded),
  Tone.error => (C.errorSoft, C.error, Icons.error_outline),
  Tone.info => (C.infoSoft, C.info, Icons.info_outline),
  Tone.primary => (C.primarySoft, C.plum, Icons.radio_button_checked),
  Tone.neutral => (C.disabled, C.muted, Icons.circle_outlined),
};

class Pill extends StatelessWidget {
  const Pill(this.label, {super.key, this.tone = Tone.neutral});
  final String label;
  final Tone tone;

  @override
  Widget build(BuildContext context) {
    final (bg, fg, ic) = toneOf(tone);
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
      decoration: BoxDecoration(
        color: bg,
        borderRadius: BorderRadius.circular(20),
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Icon(ic, size: 13, color: fg),
          const SizedBox(width: 4),
          Text(
            label,
            style: TextStyle(
              color: fg,
              fontSize: 12,
              fontWeight: FontWeight.w600,
            ),
          ),
        ],
      ),
    );
  }
}

class Alert extends StatelessWidget {
  const Alert(this.text, {super.key, this.tone = Tone.info, this.action});
  final String text;
  final Tone tone;
  final Widget? action;

  @override
  Widget build(BuildContext context) {
    final (bg, fg, ic) = toneOf(tone);
    return Container(
      margin: const EdgeInsets.only(bottom: 12),
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: bg,
        borderRadius: BorderRadius.circular(10),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Icon(ic, color: fg, size: 20),
          const SizedBox(width: 10),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(text, style: TextStyle(color: fg == C.plum ? C.text : fg)),
                ?action,
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class Kpi extends StatelessWidget {
  const Kpi(this.label, this.value, {super.key, this.hint, this.onTap});
  final String label;
  final String value;
  final String? hint;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) => Box(
    onTap: onTap,
    margin: EdgeInsets.zero,
    padding: const EdgeInsets.all(14),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(label, style: const TextStyle(color: C.muted, fontSize: 13)),
        const SizedBox(height: 6),
        FittedBox(
          fit: BoxFit.scaleDown,
          alignment: Alignment.centerLeft,
          child: Text(
            value,
            style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w700),
          ),
        ),
        if (hint != null)
          Text(hint!, style: const TextStyle(color: C.muted, fontSize: 12)),
      ],
    ),
  );
}

class KpiGrid extends StatelessWidget {
  const KpiGrid(this.children, {super.key});
  final List<Widget> children;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(bottom: 12),
    child: LayoutBuilder(
      builder: (c, box) {
        final cols = box.maxWidth > 700 ? 4 : 2;
        final w = (box.maxWidth - (cols - 1) * 10) / cols;
        return Wrap(
          spacing: 10,
          runSpacing: 10,
          children: children.map((k) => SizedBox(width: w, child: k)).toList(),
        );
      },
    ),
  );
}

class H extends StatelessWidget {
  const H(this.text, {super.key, this.trailing});
  final String text;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(top: 8, bottom: 8),
    child: Row(
      children: [
        Expanded(
          child: Semantics(
            header: true,
            child: Text(
              text,
              style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w700),
            ),
          ),
        ),
        ?trailing,
      ],
    ),
  );
}

class KV extends StatelessWidget {
  const KV(this.k, this.v, {super.key, this.bold = false});
  final String k;
  final String v;
  final bool bold;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 4),
    child: Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Expanded(
          flex: 2,
          child: Text(k, style: const TextStyle(color: C.muted)),
        ),
        Expanded(
          flex: 3,
          child: Text(
            v,
            textAlign: TextAlign.right,
            style: TextStyle(
              fontWeight: bold ? FontWeight.w700 : FontWeight.w500,
            ),
          ),
        ),
      ],
    ),
  );
}

class Empty extends StatelessWidget {
  const Empty({
    super.key,
    required this.title,
    this.text,
    this.icon = Icons.inbox_outlined,
    this.action,
  });
  final String title;
  final String? text;
  final IconData icon;
  final Widget? action;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 32, horizontal: 16),
    child: Column(
      children: [
        CircleAvatar(
          radius: 32,
          backgroundColor: C.primarySoft,
          child: Icon(icon, color: C.primary, size: 30),
        ),
        const SizedBox(height: 12),
        Text(
          title,
          textAlign: TextAlign.center,
          style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 16),
        ),
        if (text != null)
          Padding(
            padding: const EdgeInsets.only(top: 6),
            child: Text(
              text!,
              textAlign: TextAlign.center,
              style: const TextStyle(color: C.muted),
            ),
          ),
        if (action != null)
          Padding(padding: const EdgeInsets.only(top: 14), child: action),
      ],
    ),
  );
}

class ErrorView extends StatelessWidget {
  const ErrorView(this.error, {super.key, required this.onRetry});
  final Object error;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) {
    final offline =
        error is ApiError &&
        ((error as ApiError).code == 'offline' ||
            (error as ApiError).code == 'timeout');
    return Padding(
      padding: const EdgeInsets.all(24),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          Icon(
            offline ? Icons.wifi_off : Icons.error_outline,
            color: C.error,
            size: 40,
          ),
          const SizedBox(height: 10),
          Text(
            error is ApiError ? '$error' : 'Une erreur est survenue.',
            textAlign: TextAlign.center,
          ),
          const SizedBox(height: 14),
          Btn('Réessayer', kind: K.o, full: false, onPressed: onRetry),
        ],
      ),
    );
  }
}

class Skeleton extends StatelessWidget {
  const Skeleton({super.key, this.lines = 4});
  final int lines;

  @override
  Widget build(BuildContext context) => Semantics(
    label: 'Chargement',
    child: Column(
      children: List.generate(
        lines,
        (i) => Container(
          margin: const EdgeInsets.only(bottom: 12),
          height: i == 0 ? 90 : 64,
          decoration: BoxDecoration(
            color: C.disabled,
            borderRadius: BorderRadius.circular(12),
          ),
        ),
      ),
    ),
  );
}

/// Chargement asynchrone : squelette, erreur avec « Réessayer », tirer pour actualiser.
class Loader extends StatefulWidget {
  const Loader({
    super.key,
    required this.load,
    required this.builder,
    this.padding = const EdgeInsets.all(16),
    this.refreshPath,
  });
  /// Onglet racine : recharge quand l'utilisateur revient sur ce chemin.
  final String? refreshPath;
  final Future<dynamic> Function() load;
  final Widget Function(
    BuildContext context,
    dynamic data,
    Future<void> Function() reload,
  )
  builder;
  final EdgeInsets padding;

  @override
  State<Loader> createState() => LoaderState();
}

class LoaderState extends State<Loader> {
  dynamic data;
  Object? error;
  bool loading = true;

  GoRouter? _router;
  String? _last;

  @override
  void initState() {
    super.initState();
    reload();
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (widget.refreshPath == null) return;
    final r = GoRouter.maybeOf(context);
    if (r != _router) {
      _router?.routerDelegate.removeListener(_onRoute);
      _router = r?..routerDelegate.addListener(_onRoute);
      _last = _loc();
    }
  }

  /// Emplacement visible, y compris les écrans empilés (push) que l'URL ne reflète pas.
  String? _loc() {
    final c = _router?.routerDelegate.currentConfiguration;
    if (c == null || c.isEmpty) return null;
    final m = c.matches.last;
    return m is ImperativeRouteMatch ? m.matches.uri.path : c.uri.path;
  }

  void _onRoute() {
    final p = _loc();
    if (p == widget.refreshPath && _last != p && mounted && data != null) {
      // Notification émise pendant la navigation : recharger au frame suivant.
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted) reload();
      });
    }
    _last = p;
  }

  @override
  void dispose() {
    _router?.routerDelegate.removeListener(_onRoute);
    super.dispose();
  }

  Future<void> reload() async {
    if (!mounted) return;
    setState(() {
      error = null;
      loading = data == null;
    });
    try {
      final d = await widget.load();
      if (mounted) setState(() => data = d);
    } catch (e) {
      if (mounted) setState(() => error = e);
    } finally {
      if (mounted) setState(() => loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    if (loading && data == null)
      return ListView(padding: widget.padding, children: const [Skeleton()]);
    if (error != null && data == null)
      return ListView(children: [ErrorView(error!, onRetry: reload)]);
    return RefreshIndicator(
      color: C.primary,
      onRefresh: reload,
      child: Column(
        children: [
          if (error != null)
            Material(
              color: C.warnSoft,
              child: ListTile(
                dense: true,
                leading: const Icon(Icons.wifi_off, color: C.warn),
                title: Text('$error'),
                trailing: TextButton(
                  onPressed: reload,
                  child: const Text('Réessayer'),
                ),
              ),
            ),
          Expanded(child: widget.builder(context, data, reload)),
        ],
      ),
    );
  }
}

// ---------- Retours ----------
void toast(BuildContext context, String msg, {bool error = false}) {
  ScaffoldMessenger.of(context)
    ..hideCurrentSnackBar()
    ..showSnackBar(
      SnackBar(content: Text(msg), backgroundColor: error ? C.error : C.text),
    );
}

Future<bool> confirm(
  BuildContext context, {
  required String title,
  required String body,
  String ok = 'Confirmer',
  bool danger = true,
}) async {
  final r = await showDialog<bool>(
    context: context,
    builder: (c) => AlertDialog(
      title: Text(title),
      content: Text(body),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(c, false),
          child: const Text('Annuler'),
        ),
        FilledButton(
          style: FilledButton.styleFrom(
            backgroundColor: danger ? C.error : C.primary,
          ),
          onPressed: () => Navigator.pop(c, true),
          child: Text(ok),
        ),
      ],
    ),
  );
  return r == true;
}

/// Exécute une action et affiche l'erreur ; renvoie null si échec.
Future<T?> act<T>(
  BuildContext context,
  Future<T> Function() f, {
  String? success,
  void Function(ApiError e)? onError,
}) async {
  try {
    final r = await f();
    if (success != null && context.mounted) toast(context, success);
    return r;
  } on ApiError catch (e) {
    onError?.call(e);
    if (context.mounted) toast(context, e.message, error: true);
    return null;
  }
}

Tone shipmentTone(String? s) => switch (s) {
  'DELIVERED' => Tone.success,
  'FAILED_ATTEMPT' ||
  'RETURN_PENDING' ||
  'RETURNING' ||
  'RETURNED' => Tone.warn,
  'CANCELLED' => Tone.error,
  'CONFIRMED' || 'SEARCHING' || 'AWAITING_PAYMENT' => Tone.neutral,
  _ => Tone.info,
};

class PageBody extends StatelessWidget {
  const PageBody({
    super.key,
    required this.children,
    this.padding = const EdgeInsets.all(16),
    this.bottom,
  });
  final List<Widget> children;
  final EdgeInsets padding;
  final Widget? bottom;

  @override
  Widget build(BuildContext context) => Column(
    children: [
      Expanded(
        child: Align(
          alignment: Alignment.topCenter,
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 760),
            child: ListView(
              padding: padding,
              physics: const AlwaysScrollableScrollPhysics(),
              children: children,
            ),
          ),
        ),
      ),
      if (bottom != null)
        SafeArea(
          top: false,
          child: Container(
            decoration: const BoxDecoration(
              color: C.surface,
              border: Border(top: BorderSide(color: C.border)),
            ),
            padding: const EdgeInsets.fromLTRB(16, 10, 16, 10),
            child: Center(
              child: ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 760),
                child: bottom!,
              ),
            ),
          ),
        ),
    ],
  );
}

/// Retour sûr : dépile si possible, sinon (accès direct par URL) va à l'écran parent.
void back(BuildContext context, String fallback) => context.canPop() ? context.pop() : context.go(fallback);
