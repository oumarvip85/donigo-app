# Avancement

| Phase | Périmètre | État |
|---|---|---|
| Audit | Hébergement, PHP, MySQL, cron, contraintes | FAIT (docs/architecture.md) |
| Socle | Identité, MFA, RBAC, registre, audit, outbox, idempotence, santé, files | FAIT |
| S — Super administration | S01–S26 : API + console + tests + déploiement | FAIT (en production) ; e-mail, paiements, SMS, push, cartes : BLOQUÉ |
| D — Entreprises de livraison | D01–D34 : API `/api/v1/tenant` + console `/pro` + tests | FAIT (local, tests verts) ; déploiement production en cours ; paiements, SMS (OTP), push, cartographie : BLOQUÉ |
| B — Expéditeurs | B01–B24 | A_FAIRE (suivant) |
| L — Livreurs | L01–L34 | A_FAIRE |
| C — Clients | C01–C50 | A_FAIRE |
| W — Site public | W01–W08 | A_FAIRE |

Détail écran par écran : docs/screen-map.csv.
