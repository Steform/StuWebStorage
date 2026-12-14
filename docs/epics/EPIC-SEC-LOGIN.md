# EPIC SEC-LOGIN — Plafond des essais de connexion

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-SEC-LOGIN |
| Statut | **Implémenté** |
| Auteur | Stephane H. |
| Date | 2026-12-09 |
| Projet | StuWebStorage (Symfony 8.1.0, PHP ≥ 8.4, firewall `main`) |
| Checklist | [`docs/todo.md`](../todo.md) point 7 |
| S’appuie sur | `LoginFormAuthenticator`, `SecurityUiController`, `TotpChallengeService`, `PublicDownloadChallenge`, `config/packages/rate_limiter.yaml` |
| Stories | [`STORY-SEC-LOGIN-001`](../stories/STORY-SEC-LOGIN-001.md) à [`STORY-SEC-LOGIN-004`](../stories/STORY-SEC-LOGIN-004.md) |
| Index | [`docs/epics/README.md`](./README.md) |

Aucune modification de code n’est portée par ce document. Le rejeu d’un secret déjà valide est [EPIC-SEC-REPLAY](./EPIC-SEC-REPLAY.md). Cette epic limite les essais, elle ne raccourcit pas les grants de téléchargement.

---

## 1. Contexte

Le firewall `main` utilise `custom_authenticator: App\Security\LoginFormAuthenticator`. Il n’a pas de `form_login` ni de `login_throttling`. La clé `login_throttling` de Symfony ne couvre pas cet authenticator : le plafond se branche comme les limiteurs déjà présents pour l’invitation et le reset (`RateLimiterFactory`, `config/packages/rate_limiter.yaml`).

Relu le 2026-12-09 :

| Entrée | Plafond actuel |
|---|---|
| `POST /login/check` | Aucun |
| `POST /login/totp` | Aucun sur les codes faux. Le défi dure 300 s. Un code faux ne consomme pas le défi |
| `POST /login/totp/resend` | 60 s entre deux envois, 3 renvois, puis `auth.totp.challenge.rate_limited` |
| Code e-mail d’un téléchargement public | `attemptCount` est incrémenté, jamais comparé à un maximum |
| Mot de passe de partage public | 3 échecs, blocage 5 minutes, par IP et jeton. Déjà en place |
| Invitation, demande et fin de reset | Limiteurs `fixed_window` déjà en place |

Un code à 6 chiffres a un million de valeurs. Sans plafond, la durée de vie du défi suffit à les essayer.

---

## 2. Décisions

Les fenêtres sont `fixed_window`. Elles se réarment toutes seules. Aucune IP n’est bloquée de façon permanente. Une IP partagée (NAT) a un plafond plus haut que l’e-mail, pour qu’un seul compte ne coupe pas tout le réseau.

| Limiteur | Clé | Limite | Fenêtre |
|---|---|---|---|
| `login_password_email` | e-mail normalisé (`strtolower` + `trim`), même si le compte n’existe pas | 5 | 15 minutes |
| `login_password_ip` | adresse IP de la requête | 30 | 15 minutes |
| `login_totp_email` | e-mail du compte en attente de code | 5 | 15 minutes |
| `login_totp_ip` | adresse IP | 30 | 15 minutes |

Le cinquième code de login faux consomme le défi (`consume()`). Le bon code ne passe plus ensuite. Il faut un nouveau succès de mot de passe, qui crée un nouveau défi. Les quatre premiers faux laissent le bon code utilisable.

Le code public a le même plafond de 5 sur `attemptCount`, compté sur le défi, pas sur l’IP. Au cinquième faux, `verify()` et `verifyTotpCodeOnly()` échouent même si le code suivant est le bon. Un nouveau défi (nouvel envoi) repart à zéro. Le limiteur de mot de passe de partage (3 / 5 minutes) ne change pas.

`POST /login/totp/resend` garde son cooldown et son maximum de renvois. Cette epic n’ajoute pas un troisième compteur dessus.

La réponse d’un `POST /login/check` ou `POST /login/totp` refusé par le limiteur est la même redirection qu’un identifiant ou un code faux. Pas de message qui distingue « e-mail inconnu », « mot de passe faux » et « trop d’essais ». Pas de corps JSON nouveau sur ces formulaires.

L’environnement `test` relève ces quatre limites à 10000 sur la même fenêtre, dans `config/packages/test/`, pour que les tests fonctionnels de login continuent. Les tests du plafond utilisent un limiteur unitaire ou une fenêtre de test dédiée, pas la suite fonctionnelle courante.

---

## 3. Hors de cette epic

| Sujet | Où |
|---|---|
| Consommation du code déjà bon, hash du code public, grant rejouable | [EPIC-SEC-REPLAY](./EPIC-SEC-REPLAY.md) |
| Durée des URL `g` | Point 8 |
| Cookie Remember Me | Pas de jeton serveur |
| Captcha, blocage définitif de compte, liste noire d’IP | Pas dans cette epic |
| Changer le cooldown de renvoi (60 s, 3 fois) | Déjà le comportement voulu |

---

## 4. Critères globaux

1. Cinq mots de passe faux pour le même e-mail, dans la fenêtre, ne font pas vérifier le sixième. Une autre IP sur un autre e-mail n’est pas bloquée par ces cinq essais.
2. Trente essais depuis la même IP, e-mails différents, déclenchent le plafond IP. Le compteur IP se réarme après la fenêtre.
3. Cinq codes de login faux consomment le défi. Le bon code est alors refusé. Un nouveau mot de passe correct crée un défi qui accepte son code.
4. Cinq codes publics faux ferment ce défi. Le mot de passe de partage garde son plafond de 3.
5. Un e-mail inconnu et un e-mail connu reçoivent la même redirection.
6. Les tests fonctionnels de login existants passent avec les limites de `test`.

---

## 5. Ordre

1. [STORY-SEC-LOGIN-001](../stories/STORY-SEC-LOGIN-001.md) — plafond de `POST /login/check`.
2. [STORY-SEC-LOGIN-002](../stories/STORY-SEC-LOGIN-002.md) — plafond de `POST /login/totp` et consommation du défi.
3. [STORY-SEC-LOGIN-003](../stories/STORY-SEC-LOGIN-003.md) — limites de l’environnement `test`.
4. [STORY-SEC-LOGIN-004](../stories/STORY-SEC-LOGIN-004.md) — plafond du code public.

001 et 002 partagent `rate_limiter.yaml`. 003 peut suivre 001 : les tests fonctionnels cassent si la limite de prod est active pendant la suite. 004 est indépendante du firewall. Elle ne se mélange pas au hash du code ([STORY-SEC-REPLAY-002](../stories/STORY-SEC-REPLAY-002.md)).

L’epic passe à **Implémenté** dans ce tableau et dans `docs/epics/README.md` seulement quand les quatre stories sont vertes.

---

## 6. Definition of Done

- Les quatre stories sont implémentées.
- Aucune IP n’est bloquée au-delà de sa fenêtre.
- `login_throttling` n’est pas ajouté sur un `form_login` qui n’existe pas.
- Le point 7 de `docs/todo.md` peut alors être marqué fait. Pas avant.
