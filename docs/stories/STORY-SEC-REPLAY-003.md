# STORY-SEC-REPLAY-003 — Le grant de téléchargement reste rejouable

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-REPLAY-003 |
| Epic | [EPIC-SEC-REPLAY](../epics/EPIC-SEC-REPLAY.md) |
| Statut | **Implémenté** |
| Complexité | Faible (environ 0,5 jour) |

## Histoire

En tant que client qui reprend un téléchargement,

je souhaite présenter deux fois le même grant `g`,

afin qu’une plage Range suivante ne soit pas refusée au motif que la première a déjà réussi.

## Description technique

`DownloadGrantService::mint()` signe un `jti` aléatoire. Rien ne le consomme. `parse()` / `inspect()` acceptent le même jeton jusqu’au plafond absolu. Le bail d’inactivité est un autre mécanisme (`DownloadTransferLease`), pas une consommation du HMAC.

Cette story ajoute un test : deux lectures de plages distinctes avec le même grant réussissent, dans la fenêtre. Elle ne change pas `slideSeconds`, `hardCapSeconds`, et n’écrit pas le `jti` en base.

Si un correctif futur consomme le grant au premier octet, ce test doit échouer.

Les durées `604800` et `7776000` ne sont pas le sujet. Les raccourcir est le point 8 de la checklist.

## Fichiers

| Fichier | Rôle |
|---|---|
| `src/Service/Download/DownloadGrantService.php` | Inchangé, sauf si le test montre qu’un second `parse()` échoue déjà |
| Test unitaire ou fonctionnel de grant déjà proche de `DownloadEngineRangeMatrixTest` | Deux usages du même `g` |

## Critères d'acceptation

**Given** un grant fraîchement émis,  
**When** deux plages différentes sont demandées avec ce grant,  
**Then** les deux sont autorisées.

**Given** le même grant après `hardExpiresAt`,  
**When** on le présente,  
**Then** l’erreur reste `grant_hard_expired`. Ce cas existe déjà : le test ne le redéfinit pas s’il est couvert.

## Cas limites

- Grant legacy : `grant_legacy`, hors de cette story.
- Annulation du bail d’inactivité : le test de cette story ne désactive pas le lease au milieu des deux plages.

## Dépendances

Aucune story de cette epic. Ne pas implémenter le point 8 ici.

## Definition of Done

- Le test de double usage est vert.
- Aucune constante de durée n’a changé.
