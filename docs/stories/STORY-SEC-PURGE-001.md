# STORY-SEC-PURGE-001 — Classer le v1 au-dessus de 16 Mio

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-PURGE-001 |
| Epic | [EPIC-SEC-PURGE-REST](../epics/EPIC-SEC-PURGE-REST.md) |
| Statut | **Implémenté** |
| Complexité | Faible |

## Histoire

En tant qu’exploitant,

je souhaite qu’un ancien blob base64 de plus de 16 Mio soit reconnu comme `v1`,

afin que la purge ne le laisse pas dans la classe `unreadable` à cause du plafond de lecture.

## Description technique

Dans `LegacyStorageFormatProbe::looksLikeV1Blob` :

- Retirer le refus `size > 16777216`.
- Lire le fichier par blocs (1 Mio ou moins).
- Accepter seulement l’alphabet base64 et les blancs, avec un padding uniquement en fin de fichier, et une longueur utile multiple de 4.
- Ne pas assembler le fichier en une seule chaîne. Ne pas appeler `base64_decode` sur l’ensemble. Ne pas déchiffrer.

Les magics `CVF3`, `ZK01` et `CVF2` restent décidés avant cette heuristique. Un fichier vide ou illisible ne devient pas `v1`.

## Fichiers

| Fichier | Rôle |
|---|---|
| `src/Service/File/LegacyStorageFormatProbe.php` | Heuristique en flux |
| `tests/Unit/Service/File/LegacyStorageFormatProbeTest.php` | Gros v1, CVF3, rejet d’un octet hors alphabet |

## Critères d'acceptation

**Given** un fichier de plus de 16 Mio, alphabet base64, sans magic,  
**When** `classifyPath`,  
**Then** la classe est `v1`.

**Given** un fichier dont les quatre premiers octets sont `CVF3`,  
**When** `classifyPath`,  
**Then** la classe est `cvf3`, quelle que soit la taille.

**Given** un octet hors alphabet base64 après le début,  
**When** `classifyPath`,  
**Then** la classe est `unreadable`.

## Cas limites

- Fichier de 0 octet : `unreadable`, pas `v1`.
- Blancs et retours ligne au milieu : encore acceptés, comme le v1 historique.

## Dépendances

Aucune.

## Definition of Done

- Le plafond 16 Mio n’écarte plus un v1.
- Le test du gros fichier ne charge pas tout le corps dans une assertion mémoire illimitée : le classement lui-même lit par blocs.
