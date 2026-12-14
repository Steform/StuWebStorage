# STORY-SEC-GCM-003 — Lecture flux, index et Range CVF3

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-GCM-003 |
| Epic | [EPIC-SEC-GCM](../epics/EPIC-SEC-GCM-fichiers.md) |
| Statut | **Implémenté** |
| Complexité | Élevée (environ 1,5 jour, tests inclus) |

## Histoire

En tant que téléchargement qui reprend une plage d’octets,

je souhaite lire un CVF3 segment par segment, tag vérifié avant d’émettre le clair,

afin qu’un fichier de grande taille reste téléchargeable sans accepter un segment modifié.

## Description technique

Le lecteur reconnaît `CVF3` sans passer par `isV2StorageFormat()`. Cette méthode reste réservée au magic `CVF2`. Un prédicat nouveau, par exemple `isV3StorageFormat()`, couvre `CVF3`.

`EncryptedRangeReader` accepte un fichier segmenté v2 **ou** v3. Le corps v3 est déchiffré avec `aes-256-gcm` et l’AAD de l’epic. Le corps v2 continue d’utiliser `aes-256-cbc`.

Pour une plage `[plainStart, plainStart + plainLength)` :

1. Trouver le premier segment concerné grâce à l’index, ou par scan si l’index est absent.
2. Lire le segment **entier**.
3. `openssl_decrypt` avec le tag. En cas d’échec : `file.encryption.invalid_payload`, et aucun octet de ce segment n’est écrit sur la sortie.
4. N’écrire que l’intersection entre le clair du segment et la plage demandée.
5. Ne pas déchiffrer les segments qui ne coupent pas la plage.

Index `{chemin}.cvf3idx`, JSON de l’epic section 4.5. Écriture atomique sur le modèle de `V2SegmentIndexService::saveIndex` (fichier `.tmp`, `rename`, relecture). Extension distincte de `.cvf2idx`. Un index v2 n’est pas chargé pour un magic `CVF3`.

Reconstruction : si le sidecar est absent, le corps est parcouru par `iv_len`, `cipher_len` et `tag_len`, et l’index est réécrit. Un tag invalide arrête le scan.

Les méthodes de flux déjà utilisées par le téléchargement (`streamDecryptStorageToHandle`, `streamDecryptStorageRangeToHandle`, `streamDecryptStorageRangeFromIndex`, `computeFingerprintsFromStorage`) apprennent le magic `CVF3`. `decryptFromStorage` aussi, dans le plafond mémoire déjà fixé par `DECRYPT_STRING_MAX_BYTES`.

`content_sha256` reste une empreinte du clair calculée après déchiffrement authentifié. Un tag invalide empêche d’ajouter ce segment au hash.

## Fichiers

| Fichier | Rôle |
|---|---|
| `src/Service/File/FileEncryptionService.php` | Lecture flux et plage CVF3. |
| `src/Service/File/V3SegmentIndexService.php` | Sidecar `.cvf3idx`. Nom final au choix, extension imposée. |
| `src/Service/Download/EncryptedRangeReader.php` | Accepter CVF3 sans l’envoyer au déchiffreur CBC. |
| `tests/Unit/Service/File/FileEncryptionV3RangeTest.php` | Plage, index, tag avant écriture. |

## Critères d'acceptation

**Given** un CVF3 de trois segments,  
**When** on demande le clair du second segment seul,  
**Then** le clair renvoyé correspond à cet intervalle, et les segments 0 et 2 ne sont pas déchiffrés.

**Given** le second segment a un octet de chiffré modifié,  
**When** la plage tombe dans ce segment,  
**Then** la lecture lève `file.encryption.invalid_payload` et la sortie ne contient aucun octet de ce segment.

**Given** un CVF3 sans sidecar,  
**When** on lit une plage,  
**Then** l’index `.cvf3idx` est reconstruit, `cipher_offsets[0]` vaut 32, et la plage est exacte.

**Given** un fichier `CVF2`,  
**When** on l’ouvre par le lecteur Range existant,  
**Then** le chemin CBC v2 est celui qui répond. Le prédicat v3 est faux.

**Given** un fichier `CVF3`,  
**When** `isV2StorageFormat()` est appelé,  
**Then** il rend faux.

## Tests automatisés attendus

- plage au milieu, nombre de segments déchiffrés égal aux segments qui coupent la plage ;
- segment altéré : exception, sortie sans le clair de ce segment ;
- index absent puis présent, offset 32 ;
- un CVF2 de fixture ne prend pas le chemin GCM ;
- un CVF3 ne prend pas le chemin CBC.

Le compte des segments déchiffrés peut passer par un double de test ou un compteur injectable. Le test ne se contente pas du clair final : il montre que le tag est décidé avant l’écriture.

## Cas limites

- Plage de longueur zéro : aucun segment déchiffré, zéro octet écrit.
- Plage qui commence au milieu d’un segment : le segment entier est vérifié, seule la sous-plage est écrite.
- `plain_total` de l’en-tête différent de la somme des clairs : `file.encryption.invalid_payload`.
- Client parti (`connection_aborted`) : l’exception existante `download.client_aborted` reste possible, après le tag du segment en cours s’il a déjà été vérifié.

## Dépendances

Story 001. Le tick de la story 002 fournit les fichiers multi-segments utilisés ici. La story 004 attend que ce Range soit vert.

## Definition of Done

- Un CVF3 se télécharge par plage, tag vérifié avant émission.
- L’index `.cvf3idx` est distinct de `.cvf2idx`.
- Le chemin CBC v2 n’est pas utilisé pour un magic `CVF3`.
