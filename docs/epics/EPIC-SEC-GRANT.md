# EPIC SEC-GRANT — Raccourcir les URL de téléchargement

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-SEC-GRANT |
| Statut | **Implémenté** |
| Auteur | Stephane H. |
| Date | 2026-12-09 |
| Projet | StuWebStorage (Symfony 8.1.0, PHP ≥ 8.4) |
| Checklist | [`docs/todo.md`](../todo.md) point 8 |
| S’appuie sur | `DownloadGrantService`, `DownloadTransferLeaseService`, `DownloadArchiveService`, `DownloadDeliveryController::alignArchiveExpiry`, `PublicDownloadController` |
| Stories | [`STORY-SEC-GRANT-001`](../stories/STORY-SEC-GRANT-001.md) à [`STORY-SEC-GRANT-003`](../stories/STORY-SEC-GRANT-003.md) |
| Index | [`docs/epics/README.md`](./README.md) |

Aucune modification de code n’est portée par ce document. Le grant reste rejouable : le rendre à usage unique est [EPIC-SEC-REPLAY](./EPIC-SEC-REPLAY.md), décision 3, et ce n’est pas repris ici.

---

## 1. Contexte

Une URL `/dl` porte un grant HMAC v2. `hardExpiresAt` est signé dans le jeton : `issuedAt + APP_DOWNLOAD_GRANT_HARD_CAP_SECONDS`. Le bail d’inactivité n’est pas dans le jeton. `DownloadTransferLeaseService` le calcule à chaque requête avec `APP_DOWNLOAD_GRANT_SLIDE_SECONDS`. Sans ligne de bail, la première requête plus de `slideSeconds` après `issuedAt` répond `grant_idle_expired`. Avec une ligne, la requête est refusée quand `softExpiresAt` est passé. Une requête acceptée repousse `softExpiresAt` à `min(now + slide, hardExpiresAt)`, et seulement quand il reste moins de la moitié de la fenêtre.

Relu le 2026-12-09 :

| Paramètre | Défaut | Effet d’une URL copiée |
|---|---|---|
| `APP_DOWNLOAD_GRANT_SLIDE_SECONDS` | 604800 (7 jours) | Une URL jamais relancée meurt au bout de 7 jours. Une URL utilisée repousse ce délai |
| `APP_DOWNLOAD_GRANT_HARD_CAP_SECONDS` | 7776000 (90 jours) | Une URL utilisée jusqu’au bout reste valable 90 jours |
| `APP_DOWNLOAD_ARCHIVE_TTL_SECONDS` | 604800 (7 jours) | Durée initiale de la ligne d’archive. `alignArchiveExpiry()` l’allonge ensuite comme le bail, sans dépasser `hardExpiresAt` |
| `APP_DOWNLOAD_GRANT_TTL_SECONDS` | 604800 (7 jours) | Ticket public legacy, effacé au premier usage. En attendant cet usage, la clé vit 7 jours |

Le chantier 100 Gio, dans [EPIC-DL110](./EPIC-DL110-moteur-unique-100go.md), compte environ 28 h à 1 Mio/s et 12 jours et 3 heures à 100 Kio/s (`1 048 576` secondes). Le plafond de 90 jours couvre ce cas, et aussi une URL volée qu’on entretient pendant trois mois. Le gestionnaire natif rejoue la même query `g`. Un jeton à usage unique casserait la reprise Range.

Un grant déjà émis garde le `hardExpiresAt` signé dedans. Changer la config ne le raccourcit pas. Un bail déjà écrit garde son `softExpiresAt` tant qu’il reste plus de la moitié de la nouvelle fenêtre. Cette epic ne réécrit ni les jetons ni les lignes.

---

## 2. Décisions

| Paramètre | Nouvelle valeur | Lecture |
|---|---|---|
| `APP_DOWNLOAD_GRANT_SLIDE_SECONDS` | 172800 | 48 heures. Strictement plus court que le plafond |
| `APP_DOWNLOAD_GRANT_HARD_CAP_SECONDS` | 1468800 | 17 jours |
| `APP_DOWNLOAD_ARCHIVE_TTL_SECONDS` | 172800 | Même durée que le bail, pour une archive jamais téléchargée |
| `APP_DOWNLOAD_GRANT_TTL_SECONDS` | 172800 | Même durée pour le ticket public encore en attente d’un premier usage |

Le plafond de 17 jours (`1 468 800` secondes) couvre le transfert lent de 100 Gio (`1 048 576` secondes) plus deux pauses de 48 heures (`345 600` secondes). Le total de ces trois durées est `1 394 176` secondes. Il reste environ 20 heures de marge. Une troisième pause de 48 heures dépasse le plafond : il faut alors un nouveau grant. Un transfert continu à 1 Mio/s reste très en dessous.

Le même `g` autorise encore plusieurs Range tant que le bail et le plafond le permettent. Le `jti` n’est pas stocké pour être consommé. Les codes restent `grant_idle_expired` et `grant_hard_expired`.

Les défauts PHP de `DownloadGrantService` (`604800`, `7776000`) et de `DownloadTransferLeaseService` (`604800`) suivent les nouvelles valeurs, pour qu’un environnement sans variable ne restaure pas 90 jours. `DownloadArchiveService` suit le nouveau TTL d’archive. Le plancher `max(3600, archiveTtlSeconds)` reste.

`.env.exemple` et les défauts `env()` de `config/services.yaml` portent ces quatre nombres et un commentaire qui dit 48 heures et 17 jours. Le `.env` local est aligné quand les clés y sont déjà.

Les tests qui passent `604800` et `7776000` en arguments explicites restent des tests du mécanisme. Seul un appel qui s’appuie sur le défaut du constructeur change d’assertion : `hardExpiresAt` vaut `issuedAt + 1468800`.

---

## 3. Hors de cette epic

| Sujet | Où |
|---|---|
| Consommer le `jti`, jeton à usage unique | Interdit ici. [EPIC-SEC-REPLAY](./EPIC-SEC-REPLAY.md) |
| Raccourcir les grants déjà signés | Impossible sans liste de `jti`. Pas de liste |
| Cookie de session (`604800`) et Remember Me (`2592000`) | Autres durées, autres epic |
| Clair temporaire, sauvegardes | Point 9 |
| Plafonds d’octets ou d’entrées d’archive | Inchangés |

---

## 4. Critères globaux

1. Un grant neuf a un plafond de 17 jours et un bail de 48 heures.
2. Deux plages demandées avec ce grant, dans la fenêtre, réussissent.
3. Passé 48 heures sans requête autorisée, la réponse est `grant_idle_expired`. Passé 17 jours depuis l’émission, la réponse est `grant_hard_expired`, même si le bail vient d’être poussé.
4. Une archive neuve expire dans 48 heures. Une archive téléchargée ne dépasse pas le `hardExpiresAt` du grant.
5. Un ticket public non utilisé expire dans 48 heures et disparaît encore à la première lecture.
6. Un grant signé avant le changement avec un plafond de 90 jours reste accepté tant que sa signature et son bail le permettent.

---

## 5. Ordre

1. [STORY-SEC-GRANT-001](../stories/STORY-SEC-GRANT-001.md) — les quatre défauts et les commentaires.
2. [STORY-SEC-GRANT-002](../stories/STORY-SEC-GRANT-002.md) — bail, plafond, et Range inchangé.
3. [STORY-SEC-GRANT-003](../stories/STORY-SEC-GRANT-003.md) — archive et ticket public.

L’epic passe à **Implémenté** dans ce tableau et dans `docs/epics/README.md` seulement quand les trois stories sont vertes.

---

## 6. Definition of Done

- Les trois stories sont implémentées.
- Le même grant sert encore deux plages.
- Aucune liste de `jti` n’est ajoutée.
- Le point 8 de `docs/todo.md` peut alors être marqué fait. Pas avant.
