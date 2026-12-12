import 'package:flutter/gestures.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
import '../core/portals.dart';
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
        width: 76,
        height: 76,
        decoration: BoxDecoration(
          gradient: const LinearGradient(colors: [C.plum, C.heroEnd, C.primary], begin: Alignment.bottomLeft, end: Alignment.topRight),
          borderRadius: BorderRadius.circular(22),
          boxShadow: [BoxShadow(color: C.primary.withValues(alpha: .3), blurRadius: 18, offset: const Offset(0, 8))],
        ),
        child: const Icon(Icons.delivery_dining, color: Colors.white, size: 42),
      ),
      const SizedBox(height: 10),
      Semantics(
        header: true,
        child: const Text('Espace livreurs', style: TextStyle(fontSize: 24, fontWeight: FontWeight.w800)),
      ),
      const SizedBox(height: 4),
      const Text('Livrez près de chez vous, à votre rythme.', style: TextStyle(color: C.muted)),
    ],
  );
}

// ---------- Connexion ----------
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
    await act(context, () => context.session.api.post('/courier/auth/forgot', {'email': c.text.trim()}), success: 'Si un compte correspond, un e-mail vient de vous être envoyé.');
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
            'Nouveau livreur ? Créez votre compte et déposez vos pièces : la plateforme vérifie votre dossier. Ensuite, travaillez en indépendant ou rejoignez une entreprise qui vous invite.',
            textAlign: TextAlign.center,
            style: TextStyle(color: C.muted),
          ),
          const SizedBox(height: 8),
          Btn('Devenir livreur', kind: K.o, onPressed: () => context.go('/inscription')),
          const SizedBox(height: 8),
          const Text(
            'Votre entreprise vous a invité ? Créez d’abord votre compte ici : l’invitation apparaîtra dans l’application après validation.',
            textAlign: TextAlign.center,
            style: TextStyle(color: C.muted, fontSize: 12),
          ),
          const OtherPortals(_portals),
        ]),
      ),
    );
  }
}

const _portals = [('Vous envoyez des colis ?', 'Espace particuliers et commerçants', '/expediteur/connexion'), ('Entreprise de livraison ?', 'Espace entreprises', '/pro/connexion')];

// ---------- Inscription indépendant ----------
class RegisterScreen extends StatefulWidget {
  const RegisterScreen({super.key});
  @override
  State<RegisterScreen> createState() => _RegisterScreenState();
}

class _RegisterScreenState extends State<RegisterScreen> {
  final first = TextEditingController(), last = TextEditingController(), email = TextEditingController();
  final phone = TextEditingController(text: '+225'), pwd = TextEditingController(), pwd2 = TextEditingController();
  bool terms = false, busy = false;
  String? err;
  Map<String, String> fields = {};

  Future<void> submit() async {
    setState(() {
      busy = true;
      err = null;
      fields = {};
    });
    try {
      final s = context.session;
      await s.apply(
        await s.api.post('/courier/register', {
          'first_name': first.text.trim(),
          'last_name': last.text.trim(),
          'email': email.text.trim(),
          'phone': phone.text.replaceAll(' ', ''),
          'password': pwd.text,
          'password_confirmation': pwd2.text,
          'accept_terms': terms,
          'device': 'app',
        }) as Map,
      );
    } on ApiError catch (e) {
      setState(() {
        err = e.message;
        fields = e.fields;
      });
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: const Text('Devenir livreur'),
      leading: IconButton(tooltip: 'Retour à la connexion', icon: const Icon(Icons.arrow_back), onPressed: () => context.go('/connexion')),
    ),
    body: AutofillGroup(
      child: centered([
        const Alert('Après l’inscription : vérification de l’e-mail, choix du véhicule et dépôt des pièces (identité, photo du visage…). Votre dossier est ensuite validé par la plateforme.'),
        if (err != null) Alert(err!, tone: Tone.error),
        Field('Prénom', controller: first, required: true, error: fields['first_name'], autofill: const [AutofillHints.givenName]),
        Field('Nom', controller: last, required: true, error: fields['last_name'], autofill: const [AutofillHints.familyName]),
        Field(
          'Téléphone',
          controller: phone,
          required: true,
          keyboard: TextInputType.phone,
          help: '+225 suivi de 10 chiffres',
          error: fields['phone'],
          autofill: const [AutofillHints.telephoneNumber],
        ),
        Field('E-mail', controller: email, required: true, keyboard: TextInputType.emailAddress, error: fields['email'], autofill: const [AutofillHints.email]),
        Field(
          'Mot de passe',
          controller: pwd,
          required: true,
          password: true,
          help: '12 caractères minimum, majuscule, minuscule et chiffre',
          error: fields['password'],
          autofill: const [AutofillHints.newPassword],
        ),
        Field('Confirmer le mot de passe', controller: pwd2, required: true, password: true, error: fields['password_confirmation']),
        CheckboxListTile(
          value: terms,
          contentPadding: EdgeInsets.zero,
          controlAffinity: ListTileControlAffinity.leading,
          onChanged: (v) => setState(() => terms = v == true),
          title: const Text('J’accepte les conditions d’utilisation et la politique de confidentialité.'),
          subtitle: fields['accept_terms'] != null ? Text(fields['accept_terms']!, style: const TextStyle(color: C.error)) : null,
        ),
        const SizedBox(height: 8),
        Btn('Créer mon compte', loading: busy, onPressed: submit),
        const SizedBox(height: 8),
        Text.rich(
          TextSpan(
            text: 'Déjà inscrit ? ',
            children: [
              TextSpan(
                text: 'Se connecter',
                style: const TextStyle(color: C.primaryDark, fontWeight: FontWeight.w600),
                recognizer: TapGestureRecognizer()..onTap = () => context.go('/connexion'),
              ),
            ],
          ),
          textAlign: TextAlign.center,
        ),
        const OtherPortals(_portals),
      ]),
    ),
  );
}

// ---------- Vérification de l'e-mail ----------
class VerifyScreen extends StatefulWidget {
  const VerifyScreen({super.key});
  @override
  State<VerifyScreen> createState() => _VerifyScreenState();
}

class _VerifyScreenState extends State<VerifyScreen> {
  final code = TextEditingController();
  bool busy = false;
  String? err;

  Future<void> submit() async {
    setState(() {
      busy = true;
      err = null;
    });
    try {
      final s = context.session;
      s.setMe((await s.api.post('/courier/verify', {'code': code.text.trim()}) as Map)['me'] as Map);
    } on ApiError catch (e) {
      setState(() => err = e.fields['code'] ?? e.message);
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      body: centered([
        const Logo(),
        const SizedBox(height: 24),
        Text('Un code à 6 chiffres a été envoyé à ${s.sentTo ?? s.me['email'] ?? 'votre adresse e-mail'}.', textAlign: TextAlign.center),
        const SizedBox(height: 16),
        if (err != null) Alert(err!, tone: Tone.error),
        Field('Code de vérification', controller: code, keyboard: TextInputType.number, autofill: const [AutofillHints.oneTimeCode]),
        Btn('Vérifier', loading: busy, onPressed: submit),
        const SizedBox(height: 8),
        Btn(
          'Renvoyer le code',
          kind: K.t,
          onPressed: () => act(context, () => s.api.post('/courier/resend'), success: 'Nouveau code envoyé.'),
        ),
        Btn('Se déconnecter', kind: K.t, onPressed: s.logout),
      ]),
    );
  }
}
