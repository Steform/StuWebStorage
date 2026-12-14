# EPIC SEC-REPLAY — Limiter le rejeu d’un secret déjà valide

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-SEC-REPLAY |
| Statut | **Implémenté** |
| Auteur | Stephane H. |
| Date | 2026-12-09 |
| Projet | StuWebStorage (Symfony 8.1.0, PHP ≥ 8.4) |
| Checklist | [`docs/todo.md`](../todo.md) point 6 |
| S’appuie sur | `TotpChallengeService`, `LoginTotpChallenge`, `PasswordResetRequest`, `UserInvitationToken`, `PublicDownloadChallenge`, `PublicSharePreAuthTokenService`, `DownloadGrantService` |
| Stories | [`STORY-SEC-REPLAY-001`](../stories/STORY-SEC-REPLAY-001.md) à [`STORY-SEC-REPLAY-003`](../stories/STORY-SEC-REPLAY-003.md) |
| Index | [`docs/epics/README.md`](./README.md) |

Aucune modification de code n’est portée par ce document. Le plafond des essais de mot de passe et de code est [EPIC-SEC-LOGIN](./EPIC-SEC-LOGIN.md). La durée des URL de téléchargement reste le point 8 de la checklist, pas cette epic.

---

## 1. Contexte

Rejouer, ici, c’est présenter une deuxième fois un secret qui a déjà servi, ou un secret copié tel quel depuis la base. Ce n’est pas deviner un mot de passe (epic login) et ce n’est pas raccourcir une fenêtre (point 8).

Relu dans le dépôt le 2026-12-09 :

| Secret | Deuxième usage après succès | Ancien secret après renouvellement |
|---|---|---|
| Code e-mail de login | `validateLoginChallenge()` appelle `consume()` après `password_verify` | `resend()` remplace le hash sur la même ligne |
| Jeton de réinitialisation | `PasswordResetRequest::consume()` | — |
| Jeton d’invitation | `UserInvitationToken::consume()` | — |
| Code e-mail d’un téléchargement public | `verify()` pose `verified` ; un second appel échoue | `resend()` remplace la chaîne |
| Pré-autorisation partage (`preAuthToken`, 900 s) | `verifySharePassword()` refuse si le défi est déjà `verified` | Nouveau `mint()` à chaque TOTP réussi |
| Grant de téléchargement `g` | Le HMAC n’est pas consommé. Dès la deuxième requête, l’absence de `DLHOLD` est refusée (`grant_replay_rejected`). Le navigateur qui a le cookie reprend les Range | Un nouveau `mint()` n’invalide pas l’ancien |
| Cookie `REMEMBERME` | Jeton persistant plus un secret de navigateur. La copie du cookie seule ne se connecte pas. Elle meurt aussi à la déconnexion, au changement de mot de passe et au `bumpSessionVersion()` | — |

Le code public est stocké en clair dans `public_download_challenge.totp_code` (`length: 16`). Une copie de la ligne est le code lui-même. Le code de login, lui, est un `password_hash`.

---

## 2. Décisions

1. Cette epic verrouille les secrets déjà à usage unique par des tests. Si un chemin accepte encore un second succès, il est fermé dans la story 001. On n’ajoute pas un second mécanisme à côté de `consume()`.
2. Les nouveaux codes de téléchargement public sont stockés comme le code de login : `password_hash`, comparaison par `password_verify`. Une ligne déjà en clair reste lisible jusqu’à son expiration (`hash_equals`), pour ne pas couper un défi en cours. Pas de réécriture de fond.
3. Le grant `g` reste rejouable pendant son bail et son plafond absolu. Un téléchargement Range en a besoin. Cette epic ne change ni `APP_DOWNLOAD_GRANT_SLIDE_SECONDS` ni `APP_DOWNLOAD_GRANT_HARD_CAP_SECONDS`, et ne consomme pas le `jti`.
4. Pas de liste de révocation du cookie `REMEMBERME`. Pas de `PersistentRememberMeHandler`. L’epic MFA et l’epic session ne sont pas réouvertes.
5. Les CVF2 déjà sur le disque ne sont pas réécrits. Un segment ancien peut encore remplacer un segment CVF2. Les nouveaux fichiers sont des CVF3.

Révision du 2026-12-10, demandée explicitement : les décisions 3 et 4 sont remplacées. Le grant `g` reste utilisable pour plusieurs Range, mais seulement avec le cookie `DLHOLD` émis à la première requête. `REMEMBERME` est un jeton persistant et un secret qui reste dans le navigateur : la copie du cookie seule est refusée. Les durées 30 jours, 48 heures et 17 jours ne changent pas.

---

## 3. Hors de cette epic

| Sujet | Où |
|---|---|
| Nombre d’essais du mot de passe, du code de login, du code public | [EPIC-SEC-LOGIN](./EPIC-SEC-LOGIN.md) |
| Raccourcir le bail ou le plafond du grant | [EPIC-SEC-GRANT](./EPIC-SEC-GRANT.md) |
| Cookie Remember Me copié, jeton serveur | Fait le 2026-12-10, voir la révision ci-dessus |
| Réécriture des CVF2 | Hors epic GCM, hors celle-ci |
| Mots de passe de partage (3 échecs, 5 minutes) | Déjà en place, `PublicSharePasswordRateLimiterService` |
| Invitations et reset déjà limités | `config/packages/rate_limiter.yaml` |

---

## 4. Critères globaux

1. Un code de login déjà accepté échoue au second envoi. Le code d’avant un renvoi échoue aussi.
2. Un jeton de reset consommé et un jeton d’invitation consommé échouent.
3. Un code public déjà vérifié échoue. Le `preAuthToken` échoue une fois le défi marqué vérifié.
4. Un nouveau code public n’est pas le clair dans la colonne. Un défi encore en clair, non expiré, se vérifie encore.
5. Deux requêtes Range avec le même `g` restent autorisées.
6. Aucune durée de grant, aucun cookie Remember Me, aucun fichier CVF2 n’est modifié par cette epic.

---

## 5. Ordre

1. [STORY-SEC-REPLAY-001](../stories/STORY-SEC-REPLAY-001.md) — filet des secrets déjà consommés.
2. [STORY-SEC-REPLAY-002](../stories/STORY-SEC-REPLAY-002.md) — hash du code public.
3. [STORY-SEC-REPLAY-003](../stories/STORY-SEC-REPLAY-003.md) — le grant `g` reste rejouable.

001 peut partir seule. 002 touche `PublicDownloadChallenge` : ne pas la mélanger avec [STORY-SEC-LOGIN-004](../stories/STORY-SEC-LOGIN-004.md), qui ajoute le plafond d’essais sur la même entité. 003 est un test de contrat, sans changer `DownloadGrantService` au-delà de ce que le test révèle.

L’epic passe à **Implémenté** dans ce tableau et dans `docs/epics/README.md` seulement quand les trois stories sont vertes.

---

## 6. Definition of Done

- Les trois stories sont implémentées.
- Le rejeu d’un secret déjà consommé échoue.
- Une copie de ligne d’un nouveau défi public ne contient pas le code en clair.
- Le même grant télécharge encore deux plages.
- Le point 6 de `docs/todo.md` peut alors être marqué fait. Pas avant.
