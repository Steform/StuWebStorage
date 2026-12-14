# STORY-SEC-GCM-004 — Les nouveaux fichiers sont des CVF3

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-GCM-004 |
| Epic | [EPIC-SEC-GCM](../epics/EPIC-SEC-GCM-fichiers.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne (environ 1 jour, tests inclus) |

## Histoire

En tant que plateforme qui reçoit un fichier,

je souhaite que chaque nouvel octet chiffré sur disque soit un CVF3,

afin qu’aucun nouveau fichier ne soit encore du CBC sans tag.

## Description technique

Les quatre écrivains appellent le tick ou la passe v3 :

| Appelant | Appel actuel |
|---|---|
| `UploadEncryptJobService` | `encryptPlainFileToV2StorageTick` |
| `FilesController` | `encryptPlainFileToV2Storage` |
| `ZipExtractService` | `encryptPlainFileToV2Storage` |
| `SharedFileContentUpdateService` | `encryptPlainFileToV2Storage` |

`UploadEncryptJobService` persiste l’état complet, y compris `file_nonce`. Il ne retire pas cette clé au `saveMeta`. Le budget de tick et l’annulation restent ceux du job.

Après la bascule, `FileEncryptionService` n’a plus d’appel `openssl_encrypt` avec `aes-256-cbc`. Les méthodes `encryptPlainFileToV2Storage` et `encryptPlainFileToV2StorageTick` sont retirées, ou deviennent des relais vers le writer v3 le temps d’un commit, puis disparaissent dans cette story. Aucun commentaire « compatibilité d’écriture » ne les garde.

`encrypt()` (blob v1) n’écrit plus. `FileEncryptionKeyTest`, qui s’en sert pour l’aller-retour de clé, passe par le writer v3. `decrypt()` du blob v1 reste, pour la story 005.

Les empreintes renvoyées gardent la forme `{plain_total, content_crc32, content_sha256}` pour ne pas changer `SharedFile`.

La purge d’un job `done` ne supprime toujours pas le `.dat`. Elle retire le sidecar du fichier **non** livré seulement dans le chemin déjà réservé aux jobs incomplets (`cleanupCipherArtifacts`). Un job `done` ne perd ni son `.dat`, ni le `.cvf3idx` dont le Range a besoin. Le sidecar d’un job incomplet, lui, part avec le chiffré partiel.

## Fichiers

| Fichier | Rôle |
|---|---|
| `src/Service/File/UploadEncryptJobService.php` | Tick v3, état avec nonce. |
| `src/Controller/FilesController.php` | Création de texte en CVF3. |
| `src/Service/File/ZipExtractService.php` | Membre extrait en CVF3. |
| `src/Service/File/SharedFileContentUpdateService.php` | Édition en CVF3. |
| `src/Service/File/FileEncryptionService.php` | Plus d’écriture CBC. |
| `tests/Unit/Service/File/FileEncryptionKeyTest.php` | Aller-retour via v3. |

## Critères d'acceptation

**Given** un envoi qui termine son chiffrement,  
**When** on lit les quatre premiers octets du `.dat`,  
**Then** ils sont `CVF3`, et le sidecar voisin est `.cvf3idx`.

**Given** une création de fichier texte, une extraction ZIP et une mise à jour de contenu,  
**When** chacune écrit son stockage,  
**Then** le magic est `CVF3` et le clair relu est celui qui a été soumis.

**Given** le source de `FileEncryptionService`,  
**When** on y cherche `openssl_encrypt`,  
**Then** le cipher passé est `aes-256-gcm`, jamais `aes-256-cbc`.

**Given** un job `done` dont la méta a expiré,  
**When** `purgeExpiredForOwner` s’exécute,  
**Then** le `.dat` et son `.cvf3idx` sont encore là. Le test existant `testExpiredDonePurgeRemovesMetaButKeepsCipher` reste vert.

## Tests automatisés attendus

- au moins un chemin d’écriture réel (job de chiffrement en test unitaire, sur fichiers temporaires) produit `CVF3` ;
- recherche source : `FileEncryptionService` ne contient plus `aes-256-cbc` dans un `openssl_encrypt` ;
- purge `done` inchangée sur la conservation du chiffré.

Les tests qui construisaient un CVF2 via le writer de production sont mis à jour vers v3, ou vers le fixture de la story 005 s’ils voulaient encore lire du CBC.

## Cas limites

- Échec au milieu du tick : le clair retenu 24 h par le job existant ne change pas de règle. Au réessai, la story 002 s’applique.
- Remplacement d’un `SharedFile` : le nouveau stockage est CVF3. L’ancien fichier, s’il était CVF2, n’est pas réécrit sur place par cette story ; il est remplacé par le flux déjà en place.
- Droits d’écriture refusés : `RuntimePermissionFailure` reste le signal, pas une exception OpenSSL brute.

## Dépendances

Stories 002 et 003. La story 005 confirme que la lecture v2 survit au retrait du writer.

## Definition of Done

- Les quatre appelants écrivent du CVF3.
- Il n’y a plus d’écriture CBC dans `FileEncryptionService`.
- La purge `done` conserve le fichier livré.
