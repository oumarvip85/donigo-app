# Avancement

| Phase | Périmètre | État |
|---|---|---|
| Audit | Hébergement, PHP, MySQL, cron, contraintes | FAIT (docs/architecture.md) |
| Socle | Identité, MFA, RBAC, registre, audit, outbox, idempotence, santé, files | FAIT |
| S — Super administration | S01–S26 : API + console + tests + déploiement | FAIT (en production) ; e-mail, paiements, SMS, push, cartes : BLOQUÉ |
| D — Entreprises de livraison | D01–D34 : API `/api/v1/tenant` + console `/pro` + tests | FAIT (en production, /pro) ; paiements, SMS (OTP), push, cartographie : BLOQUÉ |
| B — Expéditeurs | B01–B24 : API `/api/v1/merchant` + application Flutter (web `/entreprise`) + tests | FAIT, déployé en production le 11/12/2026 (https://donigo.prix2gros.fr/entreprise/) ; Android/iOS : build BLOQUÉ (voir decisions.md) ; paiements, SMS, push, carte : BLOQUÉ |
| S — Intégrations | Page `/admin/integrations` : saisie chiffrée des clés, tests de connexion | FAIT |
| S/D — Candidature entreprises | `/pro/inscription` + `/pro/candidature`, examen dans `/admin/approbations` | FAIT, déployé en production le 11/12/2026 |
| L — Livreurs | L01–L34 | A_FAIRE (suivant) |
| C — Clients | C01–C50 | A_FAIRE |
| W — Site public | W01–W08 | A_FAIRE |

Détail écran par écran : docs/screen-map.csv.
