# STORY-SEC-GRANT-001 — Défauts à 48 heures et 17 jours

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-GRANT-001 |
| Epic | [EPIC-SEC-GRANT](../epics/EPIC-SEC-GRANT.md) |
| Statut | **Implémenté** |
| Complexité | Faible (environ 0,5 jour, tests inclus) |

## Histoire

En tant que plateforme qui signe des URL de téléchargement,

je souhaite que les durées par défaut soient celles de l’epic,

afin qu’une installation sans réglage local ne garde pas 7 jours et 90 jours.

## Description technique

Écrire les quatre valeurs de l’epic dans les défauts `env()` de `config/services.yaml` et dans `.env.exemple`. Mettre à jour le commentaire qui parle encore de 90 jours. Aligner `.env` quand ces clés y figurent déjà.

Aligner les défauts des constructeurs :

| Classe | Argument | Défaut |
|---|---|---|
| `DownloadGrantService` | `$slideSeconds` | 172800 |
| `DownloadGrantService` | `$hardCapSeconds` | 1468800 |
| `DownloadTransferLeaseService` | `$slideSeconds` | 172800 |
| `DownloadArchiveService` | `$archiveTtlSeconds` | 172800 |

`PublicDownloadController::$publicDownloadTicketTtlSeconds` reste branché sur `APP_DOWNLOAD_GRANT_TTL_SECONDS`. Le défaut du paramètre suit donc 172800. Le défaut écrit dans la signature du contrôleur, aujourd’hui 7200, passe à 172800 pour ne pas contredire la config si l’argument manque.

Aucun autre comportement. Pas de liste de `jti`.

## Fichiers

| Fichier | Rôle |
|---|---|
| `config/services.yaml` | Défauts `env()` |
| `.env.exemple` | Valeurs et commentaire |
| `.env` | Aligner les clés déjà présentes |
| `src/Service/Download/DownloadGrantService.php` | Défauts du constructeur |
| `src/Service/Download/DownloadTransferLeaseService.php` | Défaut du bail |
| `src/Service/Download/DownloadArchiveService.php` | Défaut du TTL |
| `src/Controller/PublicDownloadController.php` | Défaut du ticket |
| Test unitaire | Un `new DownloadGrantService($secret)` signe `issuedAt + 1468800` |

## Critères d'acceptation

**Given** un service construit sans durées,  
**When** il émet un grant,  
**Then** `hardExpiresAt` vaut `issuedAt + 1468800` et `getSlideSeconds()` vaut 172800.

**Given** les fichiers de config,  
**When** on lit les quatre clés,  
**Then** chacune a la valeur de l’epic, et le commentaire ne dit plus 90 jours.

## Cas limites

- Un test qui passe `604800` et `7776000` en arguments ne change pas : il ne teste pas le défaut.
- `DownloadGrantServiceTest` affirme aujourd’hui `issuedAt + 7776000` pour un constructeur qui ne passe pas le plafond. Cette assertion devient `issuedAt + 1468800`.

## Dépendances

Aucune. Les stories 002 et 003 s’appuient sur ces nombres.

## Definition of Done

- Les quatre défauts de l’epic sont la valeur lue sans réglage local.
- Le test du constructeur par défaut est vert.
