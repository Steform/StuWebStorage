# STORY-SEC-GRANT-002 — Bail, plafond, et la reprise Range

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-GRANT-002 |
| Epic | [EPIC-SEC-GRANT](../epics/EPIC-SEC-GRANT.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne (environ 1 jour, tests inclus) |

## Histoire

En tant que personne qui reprend un gros fichier,

je souhaite que la même URL serve plusieurs plages dans la fenêtre,

afin qu’un téléchargement interrompu continue, et qu’une URL trop vieille s’arrête.

## Description technique

Ne pas modifier l’algorithme de `DownloadGrantService` ni de `DownloadTransferLeaseService`, à part les défauts de la story 001. Le `jti` reste aléatoire et n’est pas consommé. `parse()` accepte le même jeton jusqu’à `hardExpiresAt`. Le bail glisse comme aujourd’hui.

Les tests prouvent les durées nouvelles avec `pinClock()`, pas avec une attente réelle.

Un grant signé avec un plafond de 90 jours, fabriqué par un service construit explicitement avec `7776000`, reste accepté une seconde avant ce plafond. Le déploiement ne réécrit pas les jetons déjà émis.

## Fichiers

| Fichier | Rôle |
|---|---|
| `tests/Unit/Service/Download/DownloadGrantServiceTest.php` | Plafond par défaut, plafond dépassé, ancien jeton à 90 jours |
| `tests/Functional/Files/DownloadEngineRangeMatrixTest.php` | Deux plages avec le même grant, déjà couvert par le test de bail ; le conserver vert |
| `tests/Unit/Service/Download/DownloadTransferLeaseServiceTest.php` | Inactivité au-delà de 172800 quand le service utilise le défaut |

## Critères d'acceptation

**Given** un grant émis avec les défauts,  
**When** deux plages distinctes sont demandées avant 48 heures,  
**Then** les deux sont autorisées.

**Given** ce grant, sans requête entre-temps,  
**When** l’horloge dépasse `issuedAt + 172800`,  
**Then** la réponse est `grant_idle_expired`.

**Given** des requêtes qui poussent le bail,  
**When** l’horloge atteint `issuedAt + 1468800`,  
**Then** la réponse est `grant_hard_expired`.

**Given** un grant signé avec un plafond de 90 jours,  
**When** on le vérifie avant ce plafond,  
**Then** il est encore accepté.

## Cas limites

- Une seconde avant le plafond, avec un bail encore valide, la requête passe.
- Le code d’erreur et le statut HTTP restent 403. Pas de nouveau code.
- Le test de matrice qui construit `DownloadGrantService` avec `604800` et `7776000` en arguments explicites ne doit pas être réécrit pour « suivre le défaut ».

## Dépendances

Story 001 pour les défauts. Le filet Range peut être écrit contre un service construit avec 172800 et 1468800 même avant que les défauts PHP soient changés.

## Definition of Done

- Les trois horloges (dans la fenêtre, après le bail, après le plafond) sont testées.
- Aucune consommation de `jti` n’est ajoutée.
