# STORY-SEC-GRANT-003 — Archive et ticket public

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-GRANT-003 |
| Epic | [EPIC-SEC-GRANT](../epics/EPIC-SEC-GRANT.md) |
| Statut | **Implémenté** |
| Complexité | Faible (environ 0,5 jour, tests inclus) |

## Histoire

En tant que plateforme qui prépare une archive ou un ticket public,

je souhaite que ces objets n’attendent pas plus longtemps que le bail,

afin qu’une URL de secours ne vive pas sept jours à côté d’un grant de 48 heures.

## Description technique

`DownloadArchiveService` crée la ligne avec `max(3600, archiveTtlSeconds)`. Avec le défaut 172800, une archive neuve expire 48 heures après sa création. `DownloadDeliveryController::alignArchiveExpiry()` continue d’allonger `expiresAt` comme le bail, plafonné par `hardExpiresAt`. Elle ne dépasse pas ce plafond. Le plancher d’une heure reste pour un TTL aberrant plus court que 3600.

Le ticket public (`downloadKey` dans le cache, `PublicDownloadController`) expire après `APP_DOWNLOAD_GRANT_TTL_SECONDS`, donc 172800. `deleteItem()` au premier usage reste. Ce ticket n’est pas le grant `g`.

`APP_DOWNLOAD_ARCHIVE_MAX_TOTAL_BYTES`, `APP_DOWNLOAD_ARCHIVE_MAX_ENTRIES` et `APP_DOWNLOAD_ARCHIVE_TICK_SECONDS` ne changent pas.

## Fichiers

| Fichier | Rôle |
|---|---|
| `src/Service/Download/DownloadArchiveService.php` | Défaut déjà posé en story 001 ; le test vérifie l’échéance initiale |
| `src/Controller/DownloadDeliveryController.php` | Aucun changement attendu. Le test vérifie le plafond |
| `src/Controller/PublicDownloadController.php` | TTL du ticket |
| Test unitaire ou fonctionnel ciblé | Archive à 48 heures, allongement bloqué par `hardExpiresAt`, ticket effacé à la lecture |

## Critères d'acceptation

**Given** une archive créée avec le TTL par défaut,  
**When** on lit `expiresAt`,  
**Then** il est à 48 heures de la création, à la précision de la seconde près.

**Given** un téléchargement d’archive dont le grant expire dans une heure,  
**When** le bail voudrait pousser l’archive de 48 heures,  
**Then** `expiresAt` ne dépasse pas `hardExpiresAt`.

**Given** un ticket public non lu,  
**When** 48 heures se sont écoulées,  
**Then** il n’est plus utilisable. Une lecture avant ce délai l’efface, et la seconde lecture échoue.

## Cas limites

- `archiveTtlSeconds` inférieur à 3600 reste relevé à 3600 par le code existant. Le défaut de l’epic est au-dessus, donc ce plancher ne change pas les 48 heures.
- Un grant ancien, au plafond signé de 90 jours, peut encore allonger son archive jusqu’à ce plafond. C’est le comportement « jeton déjà émis » de l’epic.

## Dépendances

Story 001 pour la valeur 172800. Peut être testée en passant cette valeur au constructeur avant le changement du défaut.

## Definition of Done

- L’archive neuve et le ticket public suivent 48 heures.
- L’allongement d’archive ne dépasse pas le plafond signé.
