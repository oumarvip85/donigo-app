import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../core/api.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';

Widget centered(List<Widget> children) => SafeArea(
  child: Center(
    child: SingleChildScrollView(
      padding: const EdgeInsets.all(20),
      child: ConstrainedBox(
        constraints: const BoxConstraints(maxWidth: 440),
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: children),
      ),
    ),
  ),
);

class Logo extends StatelessWidget {
  const Logo({super.key});
  @override
  Widget build(BuildContext context) => Column(
    children: [
      Container(
        width: 84,
        height: 84,
        decoration: BoxDecoration(
          gradient: const LinearGradient(colors: [C.plum, C.heroEnd, C.primary], begin: Alignment.bottomLeft, end: Alignment.topRight),
          borderRadius: BorderRadius.circular(24),
          boxShadow: [BoxShadow(color: C.primary.withValues(alpha: .3), blurRadius: 18, offset: const Offset(0, 8))],
        ),
        child: const Icon(Icons.apartment, color: Colors.white, size: 44),
      ),
      const SizedBox(height: 16),
      Semantics(
        header: true,
        child: const Text(
          'Entreprises de livraison',
          textAlign: TextAlign.center,
          style: TextStyle(fontSize: 22, fontWeight: FontWeight.w800),
        ),
      ),
      const SizedBox(height: 4),
      const Text(
        'Missions, livreurs et réclamations au quotidien',
        textAlign: TextAlign.center,
        style: TextStyle(color: C.muted),
      ),
    ],
  );
}

/// Ouvre une page de l'espace web des entreprises (candidature, réglages) dans le navigateur.
Future<void> openWeb(BuildContext context, String path) async {
  final ok = await launchUrl(Uri.parse('${context.session.api.base}$path'), mode: LaunchMode.externalApplication);
  if (!ok && context.mounted) toast(context, 'Impossible d’ouvrir le navigateur.', error: true);
}

class LoginScreen extends StatefulWidget {
  const LoginScreen({super.key});
  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen> {
  final email = TextEditingController(), pwd = TextEditingController();
  bool busy = false;
  String? err;
  Map<String, String> fields = {};

  Future<void> submit() async {
    setState(() {
      busy = true;
      err = null;
      fields = {};
    });
    try {
      await context.session.login(email.text.trim(), pwd.text);
    } on ApiError catch (e) {
      setState(() {
        err = e.message;
        fields = e.fields;
      });
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> forgot() async {
    final c = TextEditingController(text: email.text.trim());
    final ok = await showDialog<bool>(
      context: context,
      builder: (d) => AlertDialog(
        title: const Text('Mot de passe oublié'),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            const Text('Si un compte existe, un lien de réinitialisation vous est envoyé par e-mail.'),
            const SizedBox(height: 12),
            Field('E-mail', controller: c, keyboard: TextInputType.emailAddress),
          ],
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(d, false), child: const Text('Annuler')),
          FilledButton(onPressed: () => Navigator.pop(d, true), child: const Text('Envoyer le lien')),
        ],
      ),
    );
    if (ok != true || !mounted) return;
    await act(context, () => context.session.api.post('/mobile/auth/tenant/forgot', {'email': c.text.trim()}), success: 'Si un compte correspond, un e-mail vient de vous être envoyé.');
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      body: AutofillGroup(
        child: centered([
          const Logo(),
          const SizedBox(height: 24),
          if (s.expired) const Alert('Session expirée ou révoquée : reconnectez-vous.', tone: Tone.warn),
          if (err != null) Alert(err!, tone: Tone.error),
          Field('E-mail', controller: email, keyboard: TextInputType.emailAddress, error: fields['email'], autofill: const [AutofillHints.email]),
          Field('Mot de passe', controller: pwd, password: true, error: fields['password'], autofill: const [AutofillHints.password]),
          Btn('Se connecter', loading: busy, onPressed: submit),
          const SizedBox(height: 8),
          Btn('Mot de passe oublié', kind: K.t, onPressed: forgot),
          const Divider(height: 32),
          const Text(
            'Votre entreprise n’est pas encore partenaire ? La candidature (dossier société) se dépose sur l’espace web des entreprises.',
            textAlign: TextAlign.center,
            style: TextStyle(color: C.muted),
          ),
          const SizedBox(height: 8),
          Btn('Déposer une candidature', kind: K.o, icon: Icons.open_in_new, onPressed: () => openWeb(context, '/pro/inscription')),
        ]),
      ),
    );
  }
}

class SelectCompanyScreen extends StatefulWidget {
  const SelectCompanyScreen({super.key});
  @override
  State<SelectCompanyScreen> createState() => _SelectCompanyScreenState();
}

class _SelectCompanyScreenState extends State<SelectCompanyScreen> {
  String? busy;

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      appBar: AppBar(
        title: const Text('Choisir l’entreprise'),
        leading: IconButton(tooltip: 'Retour', icon: const Icon(Icons.arrow_back), onPressed: s.cancelSelect),
      ),
      body: centered([
        const Text('Votre compte a accès à plusieurs entreprises. Choisissez celle à ouvrir.', style: TextStyle(color: C.muted)),
        const SizedBox(height: 12),
        for (final c in s.companies)
          Box(
            onTap: busy != null
                ? null
                : () async {
                    setState(() => busy = '${c['id']}');
                    await act(context, () => s.choose('${c['id']}'));
                    if (mounted) setState(() => busy = null);
                  },
            child: Row(
              children: [
                const Icon(Icons.apartment, color: C.primary),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('${c['name']}', style: const TextStyle(fontWeight: FontWeight.w700)),
                      Text('${c['role']}${c['status'] == 'suspended' ? ' · suspendue' : ''}', style: const TextStyle(color: C.muted)),
                    ],
                  ),
                ),
                if (busy == '${c['id']}') const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2)) else const Icon(Icons.chevron_right),
              ],
            ),
          ),
      ]),
    );
  }
}
