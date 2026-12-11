import 'dart:async';

import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
import '../core/portals.dart';
import '../core/theme.dart';
import '../core/ui.dart';
import '../router.dart';

class Logo extends StatelessWidget {
  const Logo({super.key});
  @override
  Widget build(BuildContext context) => Column(
    children: [
      Container(
        width: 56,
        height: 56,
        decoration: BoxDecoration(
          gradient: const LinearGradient(colors: [C.plum, C.heroEnd]),
          borderRadius: BorderRadius.circular(14),
        ),
        child: const Icon(
          Icons.local_shipping_outlined,
          color: Colors.white,
          size: 30,
        ),
      ),
      const SizedBox(height: 10),
      const Text(
        'Particuliers et commerçants',
        textAlign: TextAlign.center,
        style: TextStyle(fontSize: 22, fontWeight: FontWeight.w800),
      ),
      const SizedBox(height: 4),
      const Text(
        'Envoyez vos colis avec un livreur proche',
        textAlign: TextAlign.center,
        style: TextStyle(color: C.muted),
      ),
    ],
  );
}

Widget centered(List<Widget> children) => SafeArea(
  child: Center(
    child: SingleChildScrollView(
      padding: const EdgeInsets.all(20),
      child: ConstrainedBox(
        constraints: const BoxConstraints(maxWidth: 440),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: children,
        ),
      ),
    ),
  ),
);

const _portals = [
  ('Entreprise de livraison ?', 'Espace entreprises', '/pro/connexion'),
  ('Vous êtes livreur ?', 'Espace livreurs', '/livreur/connexion'),
];

// ---------- B01 ----------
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
    final c = TextEditingController(text: email.text);
    final ok = await showDialog<bool>(
      context: context,
      builder: (d) => AlertDialog(
        title: const Text('Mot de passe oublié'),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            const Text(
              'Saisissez votre e-mail : si un compte existe, un lien de réinitialisation vous est envoyé.',
            ),
            const SizedBox(height: 12),
            Field(
              'E-mail',
              controller: c,
              keyboard: TextInputType.emailAddress,
            ),
          ],
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(d, false),
            child: const Text('Annuler'),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(d, true),
            child: const Text('Envoyer le lien'),
          ),
        ],
      ),
    );
    if (ok != true || !mounted) return;
    await act(
      context,
      () => context.session.api.post('/merchant/auth/forgot', {
        'email': c.text.trim(),
      }),
      success: 'Si un compte correspond, un e-mail vient de vous être envoyé.',
    );
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      body: AutofillGroup(
        child: centered([
          const Logo(),
          const SizedBox(height: 24),
          if (s.expired)
            const Alert(
              'Session expirée ou révoquée : reconnectez-vous.',
              tone: Tone.warn,
            ),
          if (err != null) Alert(err!, tone: Tone.error),
          Field(
            'E-mail',
            controller: email,
            keyboard: TextInputType.emailAddress,
            error: fields['email'],
            autofill: const [AutofillHints.email],
          ),
          Field(
            'Mot de passe',
            controller: pwd,
            password: true,
            error: fields['password'],
            autofill: const [AutofillHints.password],
          ),
          Btn('Se connecter', loading: busy, onPressed: submit),
          const SizedBox(height: 8),
          Btn('Mot de passe oublié', kind: K.t, onPressed: forgot),
          const Divider(height: 32),
          const Text(
            'Pas encore de compte ? Inscription simple, sans organisation ni document.',
            textAlign: TextAlign.center,
            style: TextStyle(color: C.muted),
          ),
          const SizedBox(height: 8),
          Btn(
            'Créer un compte',
            kind: K.o,
            onPressed: () => context.go('/inscription'),
          ),
          const OtherPortals(_portals),
        ]),
      ),
    );
  }
}

// ---------- Inscription simple (sans organisation ni document) ----------
class RegisterScreen extends StatefulWidget {
  const RegisterScreen({super.key});
  @override
  State<RegisterScreen> createState() => _RegisterScreenState();
}

class _RegisterScreenState extends State<RegisterScreen> {
  final c = {
    for (final k in ['first_name', 'last_name', 'email', 'phone', 'password', 'password_confirmation', 'code'])
      k: TextEditingController(),
  };
  bool terms = false, busy = false;
  Map<String, String> fields = {};
  String? err;
  int resendIn = 0;
  Timer? timer;

  @override
  void dispose() {
    timer?.cancel();
    super.dispose();
  }

  String get step => context.session.api.token == null ? 'account' : 'verify';

  void startCooldown(int s) {
    timer?.cancel();
    setState(() => resendIn = s);
    timer = Timer.periodic(const Duration(seconds: 1), (t) {
      if (!mounted || resendIn <= 1) {
        t.cancel();
        if (mounted) setState(() => resendIn = 0);
      } else {
        setState(() => resendIn--);
      }
    });
  }

  Future<void> run(Future<void> Function() f) async {
    setState(() {
      busy = true;
      err = null;
      fields = {};
    });
    try {
      await f();
    } on ApiError catch (e) {
      setState(() {
        err = e.message;
        fields = e.fields;
      });
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> register() => run(() async {
    final r = await context.session.api.post('/merchant/register', {
      'first_name': c['first_name']!.text.trim(),
      'last_name': c['last_name']!.text.trim(),
      'email': c['email']!.text.trim(),
      'phone': c['phone']!.text.trim(),
      'password': c['password']!.text,
      'password_confirmation': c['password_confirmation']!.text,
      'accept_terms': terms,
      'device': 'app',
    }) as Map;
    startCooldown(60);
    if (!mounted) return;
    await context.session.apply(r);
  });

  Future<void> verify() => run(() async {
    final r = await context.session.api.post('/merchant/onboarding/verify', {
      'code': c['code']!.text.trim(),
      'space': 'sender',
    }) as Map;
    if (!mounted) return;
    if (r['step'] == 'personal') {
      await context.session.apply(r);
    } else {
      // compte déjà rattaché ailleurs : ouverture de l'espace personnel
      await context.session.reload();
    }
    if (mounted) context.go('/expedier');
  });

  Future<void> resend() => run(() async {
    await context.session.api.post('/merchant/onboarding/resend');
    startCooldown(60);
    if (mounted) toast(context, 'Nouveau code envoyé par e-mail.');
  });

  @override
  Widget build(BuildContext context) {
    SessionScope.of(context);
    final st = step;
    final idx = st == 'account' ? 1 : 2;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Créer un compte'),
        actions: [
          if (context.session.api.token != null)
            TextButton(
              onPressed: () => context.session.logout(),
              child: const Text('Se déconnecter'),
            ),
        ],
      ),
      body: centered([
        Semantics(
          label: 'Étape $idx sur 2',
          child: LinearProgressIndicator(
            value: idx / 2,
            color: C.primary,
            backgroundColor: C.primarySoft,
            minHeight: 6,
            borderRadius: BorderRadius.circular(4),
          ),
        ),
        Padding(
          padding: const EdgeInsets.symmetric(vertical: 10),
          child: Text('Étape $idx sur 2', style: const TextStyle(color: C.muted)),
        ),
        if (err != null) Alert(err!, tone: Tone.error),
        ...(st == 'account' ? accountStep() : verifyStep()),
      ]),
    );
  }

  List<Widget> accountStep() => [
    const Text(
      'Vos informations',
      style: TextStyle(fontSize: 18, fontWeight: FontWeight.w700),
    ),
    const SizedBox(height: 6),
    const Text(
      'Particulier ou petit commerçant : une inscription simple suffit pour trouver un livreur. Aucune organisation, aucun document.',
      style: TextStyle(color: C.muted),
    ),
    const SizedBox(height: 12),
    Field(
      'Prénom',
      controller: c['first_name'],
      error: fields['first_name'],
      required: true,
      autofill: const [AutofillHints.givenName],
    ),
    Field(
      'Nom',
      controller: c['last_name'],
      error: fields['last_name'],
      required: true,
      autofill: const [AutofillHints.familyName],
    ),
    Field(
      'E-mail',
      controller: c['email'],
      keyboard: TextInputType.emailAddress,
      error: fields['email'],
      required: true,
    ),
    Field(
      'Téléphone',
      controller: c['phone'],
      keyboard: TextInputType.phone,
      hint: '+225XXXXXXXXXX',
      error: fields['phone'],
      required: true,
    ),
    Field(
      'Mot de passe',
      controller: c['password'],
      password: true,
      help: '12 caractères minimum, majuscules, minuscules et chiffres.',
      error: fields['password'],
      required: true,
    ),
    Field(
      'Confirmer le mot de passe',
      controller: c['password_confirmation'],
      password: true,
      required: true,
    ),
    CheckboxListTile(
      value: terms,
      onChanged: (v) => setState(() => terms = v ?? false),
      contentPadding: EdgeInsets.zero,
      controlAffinity: ListTileControlAffinity.leading,
      title: const Text(
        "J'accepte les conditions d'utilisation et la politique de confidentialité.",
      ),
      subtitle: fields['accept_terms'] != null
          ? Text(
              fields['accept_terms']!,
              style: const TextStyle(color: C.error),
            )
          : null,
    ),
    Btn('Continuer', loading: busy, onPressed: register),
    Btn('J’ai déjà un compte', kind: K.t, onPressed: () => context.go('/connexion')),
    const OtherPortals(_portals),
  ];

  List<Widget> verifyStep() => [
    const Text(
      'Vérifiez votre e-mail',
      style: TextStyle(fontSize: 18, fontWeight: FontWeight.w700),
    ),
    const SizedBox(height: 8),
    const Text(
      'Un code à 6 chiffres vous a été envoyé par e-mail. Il expire dans 10 minutes.',
      style: TextStyle(color: C.muted),
    ),
    const SizedBox(height: 12),
    Field(
      'Code reçu',
      controller: c['code'],
      keyboard: TextInputType.number,
      error: fields['code'],
      autofill: const [AutofillHints.oneTimeCode],
    ),
    Btn('Vérifier', loading: busy, onPressed: verify),
    Btn(
      resendIn > 0 ? 'Renvoyer le code (${resendIn}s)' : 'Renvoyer le code',
      kind: K.t,
      onPressed: resendIn > 0 || busy ? null : resend,
    ),
  ];
}
