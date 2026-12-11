import 'dart:async';

import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
import '../core/files.dart';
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

// ---------- Choix d'organisation ----------
class SelectOrgScreen extends StatelessWidget {
  const SelectOrgScreen({super.key});
  @override
  Widget build(BuildContext context) {
    final s = SessionScope.of(context);
    return Scaffold(
      body: centered([
        const Logo(),
        const SizedBox(height: 20),
        const Text(
          'Choisissez une organisation',
          style: TextStyle(fontWeight: FontWeight.w700, fontSize: 16),
        ),
        const SizedBox(height: 12),
        for (final o in s.organizations)
          Box(
            onTap: () => act(context, () => s.select('${o['id']}')),
            child: Row(
              children: [
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        '${o['name']}',
                        style: const TextStyle(fontWeight: FontWeight.w700),
                      ),
                      Text(
                        '${o['role'] ?? ''}',
                        style: const TextStyle(color: C.muted),
                      ),
                    ],
                  ),
                ),
                Pill(
                  o['status'] == 'active'
                      ? 'Active'
                      : o['status'] == 'suspended'
                      ? 'Suspendue'
                      : 'En attente',
                  tone: o['status'] == 'active' ? Tone.success : Tone.warn,
                ),
              ],
            ),
          ),
        Btn('Se déconnecter', kind: K.t, onPressed: s.logout),
      ]),
    );
  }
}

// ---------- B19 ----------
class RegisterScreen extends StatefulWidget {
  const RegisterScreen({super.key});
  @override
  State<RegisterScreen> createState() => _RegisterScreenState();
}

class _RegisterScreenState extends State<RegisterScreen> {
  final c = {
    for (final k in [
      'first_name',
      'last_name',
      'email',
      'phone',
      'password',
      'password_confirmation',
      'code',
      'org_name',
      'activity',
      'address',
      'city',
      'contact_name',
      'contact_email',
      'contact_phone',
      'billing_email',
      'registration_number',
    ])
      k: TextEditingController(),
  };
  bool terms = false, busy = false, editOrg = false;
  Map<String, String> fields = {};
  String? err;
  Map? status;
  List carriers = [];
  Set<String> chosen = {};
  int resendIn = 0;
  Timer? timer;
  String docType = 'registry';

  @override
  void initState() {
    super.initState();
    c['city']!.text = 'Abidjan';
    WidgetsBinding.instance.addPostFrameCallback((_) => refresh());
  }

  @override
  void dispose() {
    timer?.cancel();
    super.dispose();
  }

  String get step {
    final s = context.session;
    if (s.api.token == null) return 'account';
    if (s.stage.name == 'personal') return 'organization';
    if (s.stage.name == 'onboarding')
      return s.onboardingStep == 'verify' ? 'verify' : 'organization';
    if (editOrg) return 'organization';
    return '${status?['step'] ?? 'loading'}';
  }

  Future<void> refresh() async {
    final s = context.session;
    if (s.api.token == null) return setState(() {});
    if (s.stage.name == 'onboarding' && s.onboardingStep == 'organization' ||
        s.stage.name == 'personal' ||
        editOrg)
      await loadCarriers();
    if (s.stage.name == 'app') {
      try {
        final r = await s.api.get('/merchant/onboarding/status') as Map;
        setState(() => status = r);
      } on ApiError catch (e) {
        setState(() => err = e.message);
      }
    }
    setState(() {});
  }

  Future<void> loadCarriers() async {
    try {
      final r =
          await context.session.api.get('/merchant/onboarding/carriers') as Map;
      setState(() => carriers = r['data'] as List);
    } on ApiError catch (e) {
      setState(() => err = e.message);
    }
  }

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
    }) as Map;
    if (!mounted) return;
    if (r['step'] == 'personal') {
      await context.session.apply(r);
      if (mounted) context.go('/expedier');
      return;
    }
    context.session.onboardingStep = '${r['step']}';
    await loadCarriers();
  });

  Future<void> resend() => run(() async {
    await context.session.api.post('/merchant/onboarding/resend');
    startCooldown(60);
    if (mounted) toast(context, 'Nouveau code envoyé par e-mail.');
  });

  Future<void> saveOrg() => run(() async {
    final s = context.session;
    final r = await s.api.post('/merchant/onboarding/organization', {
      'name': c['org_name']!.text.trim(),
      'activity': c['activity']!.text.trim(),
      'address': c['address']!.text.trim(),
      'city': c['city']!.text.trim(),
      'contact_name': c['contact_name']!.text.trim(),
      'contact_email': c['contact_email']!.text.trim(),
      'contact_phone': c['contact_phone']!.text.trim(),
      'billing_email': c['billing_email']!.text.trim().isEmpty
          ? null
          : c['billing_email']!.text.trim(),
      'registration_number': c['registration_number']!.text.trim().isEmpty
          ? null
          : c['registration_number']!.text.trim(),
      'carriers': chosen.toList(),
    }) as Map;
    s.setOrgToken(r['token'] as Map);
    editOrg = false;
    await s.reload();
    await refresh();
  });

  Future<void> upload() async {
    final f = await pickFile(['pdf', 'jpg', 'jpeg', 'png']);
    if (f == null || !mounted) return;
    await run(() async {
      await context.session.api.multipart(
        '/merchant/onboarding/documents',
        {'type': docType},
        [UploadFile('file', f.name, f.bytes)],
      );
      await refresh();
    });
  }

  Future<void> submit() => run(() async {
    await context.session.api.post('/merchant/onboarding/submit');
    await refresh();
  });

  void prefillOrg() {
    final o = status?['organization'] as Map? ?? {};
    for (final k in [
      'activity',
      'address',
      'city',
      'contact_name',
      'contact_email',
      'contact_phone',
      'billing_email',
      'registration_number',
    ]) {
      c[k]!.text = '${o[k] ?? ''}';
    }
    c['org_name']!.text = '${o['name'] ?? ''}';
    chosen = {
      for (final x in (status?['carriers'] as List? ?? [])) '${x['id']}',
    };
    editOrg = true;
    loadCarriers();
  }

  @override
  Widget build(BuildContext context) {
    SessionScope.of(context);
    final st = step;
    final personal = st == 'account' || st == 'verify';
    final idx = switch (st) {
      'account' => 1,
      'verify' => 2,
      'organization' => 1,
      'documents' => 2,
      'pending' || 'correction' => 3,
      _ => 4,
    };
    final total = personal ? 2 : 4;
    return Scaffold(
      appBar: AppBar(
        title: Text(personal ? 'Créer un compte' : 'Compte professionnel'),
        leading: context.session.stage.name == 'personal'
            ? IconButton(
                tooltip: 'Retour',
                icon: const Icon(Icons.arrow_back),
                onPressed: () => context.go('/expedier'),
              )
            : null,
        actions: [
          if (context.session.api.token != null &&
              context.session.stage.name != 'personal')
            TextButton(
              onPressed: () => context.session.logout(),
              child: const Text('Se déconnecter'),
            ),
        ],
      ),
      body: centered([
        Semantics(
          label: 'Étape $idx sur $total',
          child: LinearProgressIndicator(
            value: idx / total,
            color: C.primary,
            backgroundColor: C.primarySoft,
            minHeight: 6,
            borderRadius: BorderRadius.circular(4),
          ),
        ),
        Padding(
          padding: const EdgeInsets.symmetric(vertical: 10),
          child: Text(
            'Étape $idx sur $total',
            style: const TextStyle(color: C.muted),
          ),
        ),
        if (err != null) Alert(err!, tone: Tone.error),
        ...switch (st) {
          'account' => accountStep(),
          'verify' => verifyStep(),
          'organization' => orgStep(),
          'documents' => documentsStep(),
          'pending' => pendingStep(),
          'correction' => correctionStep(),
          'approved' => approvedStep(),
          _ => [const Skeleton(lines: 2)],
        },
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

  List<Widget> orgStep() => [
    const Text(
      'Votre organisation',
      style: TextStyle(fontSize: 18, fontWeight: FontWeight.w700),
    ),
    const SizedBox(height: 12),
    Field(
      "Nom de l'entreprise",
      controller: c['org_name'],
      error: fields['name'],
      required: true,
    ),
    Field(
      "Secteur d'activité",
      controller: c['activity'],
      error: fields['activity'],
      required: true,
    ),
    Field(
      'Adresse de collecte principale',
      controller: c['address'],
      error: fields['address'],
      required: true,
    ),
    Field(
      'Ville',
      controller: c['city'],
      error: fields['city'],
      required: true,
    ),
    Field(
      'N° RCCM (facultatif)',
      controller: c['registration_number'],
      error: fields['registration_number'],
    ),
    Field(
      'Contact facturation',
      controller: c['contact_name'],
      error: fields['contact_name'],
      required: true,
    ),
    Field(
      'E-mail du contact',
      controller: c['contact_email'],
      keyboard: TextInputType.emailAddress,
      error: fields['contact_email'],
      required: true,
    ),
    Field(
      'Téléphone du contact',
      controller: c['contact_phone'],
      keyboard: TextInputType.phone,
      hint: '+225XXXXXXXXXX',
      error: fields['contact_phone'],
      required: true,
    ),
    Field(
      'E-mail comptable (facultatif)',
      controller: c['billing_email'],
      keyboard: TextInputType.emailAddress,
      error: fields['billing_email'],
    ),
    H('Transporteur(s) sollicité(s) *'),
    if (fields['carriers'] != null)
      Alert(fields['carriers']!, tone: Tone.error),
    if (carriers.isEmpty)
      const Alert(
        'Aucun transporteur approuvé disponible pour le moment.',
        tone: Tone.warn,
      ),
    for (final x in carriers)
      CheckboxListTile(
        value: chosen.contains(x['id']),
        onChanged: (v) => setState(
          () => v == true
              ? chosen.add('${x['id']}')
              : chosen.remove('${x['id']}'),
        ),
        contentPadding: EdgeInsets.zero,
        controlAffinity: ListTileControlAffinity.leading,
        title: Text('${x['name']}'),
        subtitle: Text('${x['city'] ?? ''}'),
      ),
    Btn('Continuer', loading: busy, onPressed: chosen.isEmpty ? null : saveOrg),
    if (editOrg)
      Btn(
        'Annuler',
        kind: K.t,
        onPressed: () => setState(() => editOrg = false),
      ),
  ];

  static const docTypes = {
    'registry': 'Registre du commerce (RCCM)',
    'identity': "Pièce d'identité du responsable",
    'tax': 'Attestation fiscale',
    'address': "Justificatif d'adresse",
    'other': 'Autre pièce',
  };

  List<Widget> docsList() {
    final docs = (status?['documents'] as List?) ?? [];
    final req = (status?['required_documents'] as List?) ?? [];
    return [
      if (req.isNotEmpty)
        Alert(
          'Pièces demandées par le transporteur : ${req.join(', ')}',
          tone: Tone.info,
        ),
      for (final d in docs)
        Box(
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
          child: Row(
            children: [
              const Icon(Icons.description_outlined, color: C.muted),
              const SizedBox(width: 8),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      docTypes[d['type']] ?? '${d['type']}',
                      style: const TextStyle(fontWeight: FontWeight.w600),
                    ),
                    Text(
                      '${d['name']}',
                      style: const TextStyle(color: C.muted, fontSize: 12),
                    ),
                  ],
                ),
              ),
              IconButton(
                tooltip: 'Retirer la pièce',
                icon: const Icon(Icons.delete_outline, color: C.error),
                onPressed: () async {
                  if (await confirm(
                    context,
                    title: 'Retirer la pièce',
                    body: '« ${d['name']} » sera supprimée du dossier.',
                  )) {
                    await run(() async {
                      if (!mounted) return;
                      await context.session.api.delete(
                        '/merchant/onboarding/documents/${d['id']}',
                      );
                      await refresh();
                    });
                  }
                },
              ),
            ],
          ),
        ),
      Select<String>(
        'Type de pièce',
        items: docTypes,
        value: docType,
        onChanged: (v) => setState(() => docType = v ?? 'registry'),
      ),
      Btn(
        'Ajouter une pièce',
        kind: K.o,
        icon: Icons.upload_file,
        loading: busy,
        onPressed: upload,
      ),
      const Padding(
        padding: EdgeInsets.only(top: 6),
        child: Text(
          'PDF, JPG ou PNG. Les pièces restent privées : seuls les transporteurs sollicités y accèdent.',
          style: TextStyle(color: C.muted, fontSize: 12),
        ),
      ),
    ];
  }

  List<Widget> documentsStep() => [
    const Text(
      'Pièces justificatives',
      style: TextStyle(fontSize: 18, fontWeight: FontWeight.w700),
    ),
    const SizedBox(height: 12),
    ...docsList(),
    const SizedBox(height: 16),
    Btn(
      'Soumettre le dossier',
      loading: busy,
      onPressed: ((status?['documents'] as List?) ?? []).isEmpty
          ? null
          : submit,
    ),
    Btn('Modifier l’organisation', kind: K.t, onPressed: prefillOrg),
  ];

  Widget carriersState() => Column(
    children: [
      for (final x in (status?['carriers'] as List? ?? []))
        Box(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  Expanded(
                    child: Text(
                      '${x['name']}',
                      style: const TextStyle(fontWeight: FontWeight.w700),
                    ),
                  ),
                  Pill(
                    relLabel['${x['status']}'] ?? '${x['status']}',
                    tone: relTone('${x['status']}'),
                  ),
                ],
              ),
              if (x['reason'] != null)
                Padding(
                  padding: const EdgeInsets.only(top: 6),
                  child: Text(
                    'Motif : ${x['reason']}',
                    style: const TextStyle(color: C.warn),
                  ),
                ),
            ],
          ),
        ),
    ],
  );

  static const relLabel = {
    'draft': 'Brouillon',
    'pending': 'En cours d’examen',
    'needs_info': 'Correction demandée',
    'approved': 'Approuvé',
    'rejected': 'Refusé',
    'suspended': 'Suspendu',
  };
  static Tone relTone(String s) => switch (s) {
    'approved' => Tone.success,
    'rejected' || 'suspended' => Tone.error,
    'needs_info' => Tone.warn,
    _ => Tone.info,
  };

  List<Widget> pendingStep() => [
    Container(
      padding: const EdgeInsets.all(24),
      decoration: BoxDecoration(
        color: C.primarySoft,
        borderRadius: BorderRadius.circular(12),
      ),
      child: const Column(
        children: [
          Icon(Icons.schedule, size: 56, color: C.primary),
          SizedBox(height: 10),
          Text(
            'Dossier en cours de validation',
            style: TextStyle(fontSize: 18, fontWeight: FontWeight.w700),
          ),
          SizedBox(height: 6),
          Text(
            'Le transporteur examine votre demande. Vous serez notifié dès sa décision.',
            textAlign: TextAlign.center,
          ),
        ],
      ),
    ),
    const SizedBox(height: 16),
    carriersState(),
    Btn(
      'Actualiser',
      kind: K.o,
      loading: busy,
      onPressed: () => run(() async {
        await context.session.reload();
        await refresh();
      }),
    ),
    const SizedBox(height: 8),
    Btn(
      'En attendant : envoyer un colis avec un livreur proche',
      kind: K.t,
      onPressed: () => context.push('/expedier'),
    ),
  ];

  List<Widget> correctionStep() => [
    const Alert(
      'Votre dossier nécessite une correction. Consultez le motif, complétez puis soumettez à nouveau.',
      tone: Tone.warn,
    ),
    carriersState(),
    ...docsList(),
    const SizedBox(height: 12),
    if ('${(status?['organization'] as Map?)?['status']}' == 'pending')
      Btn('Corriger l’organisation', kind: K.o, onPressed: prefillOrg),
    const SizedBox(height: 8),
    Btn('Soumettre le dossier', loading: busy, onPressed: submit),
  ];

  List<Widget> approvedStep() => [
    const Alert('Votre compte professionnel est validé.', tone: Tone.success),
    carriersState(),
    Btn(
      'Accéder à mon espace',
      onPressed: () async {
        await context.session.reload();
        if (mounted) context.go('/aujourdhui');
      },
    ),
  ];
}
