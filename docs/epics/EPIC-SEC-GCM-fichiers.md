# EPIC SEC-GCM — Stockage des fichiers en AES-256-GCM

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-SEC-GCM |
| Statut | **Implémenté** |
| Auteur | Stephane H. |
| Date | 2026-12-09 |
| Projet | StuWebStorage (Symfony 8.1.0, PHP ≥ 8.4, OpenSSL) |
| S’appuie sur | `App\Service\File\FileEncryptionService`, `App\Service\File\FileEncryptionKey`, `App\Service\File\V2SegmentIndexService`, `App\Service\Download\EncryptedRangeReader` |
| Stories | [`STORY-SEC-GCM-001`](../stories/STORY-SEC-GCM-001.md) à [`STORY-SEC-GCM-006`](../stories/STORY-SEC-GCM-006.md) |
| Suivi | [`docs/todo.md`](../todo.md) point 5 |
| Index | [`docs/epics/README.md`](./README.md) |

Aucune modification de code de chiffrement n’est portée par ce document. Il fige le format et le découpage. L’implémentation suit les stories, dans l’ordre de la section 11.

---

## 0. Contexte

Les fichiers de `var/shared/{owner}/{hex}.dat` sont chiffrés par le serveur avec `APP_FILE_ENCRYPTION_KEY`. `FileEncryptionKey::parse()` n’accepte déjà qu’une clé de 32 octets : 64 caractères hexadécimaux, ou 32 octets bruts. Une chaîne plus longue est refusée, pour qu’OpenSSL ne garde pas silencieusement les 32 premiers octets.

Le mode actuel est `aes-256-cbc` (`FileEncryptionService::CIPHER`).

| Format | Forme | Authentification |
|---|---|---|
| v1 | IV collé au chiffré, le tout en base64. Méthode `encrypt()` / `decrypt()`. Aucun appel de production : seul `FileEncryptionKeyTest` chiffre par là. | Aucune |
| v2 | Magic `CVF2`, octet de version `1`, 3 octets à zéro, `plain_total` sur 8 octets (`pack('J')`). Corps à l’offset 16. Segments de 4 Mio (`PLAIN_CHUNK_BYTES` = 4194304). Chaque segment : longueur d’IV sur 2 octets, IV de 16 octets, longueur de chiffré sur 4 octets, chiffré. Index `.cvf2idx`. | Aucune |

Les écrivains disque sont `encryptPlainFileToV2Storage` et `encryptPlainFileToV2StorageTick`. Quatre appelants :

- `UploadEncryptJobService` (envoi, ticks HTTP, état `encrypt_state`) ;
- `FilesController` (fichier texte créé côté serveur) ;
- `ZipExtractService` (membre extrait) ;
- `SharedFileContentUpdateService` (édition de texte).

La lecture Range passe par `EncryptedRangeReader`, qui n’accepte un fichier que si `isV2StorageFormat()` voit le magic `CVF2`, puis par l’index d’offsets. Le chantier 100 Gio dépend de cet accès par segment, pas d’un chargement du fichier entier.

`SharedFile.content_sha256` et le CRC-32 sont des empreintes du **clair**, calculées à côté du fichier. Ils ne sont pas un MAC du chiffré.

Le modèle GCM déjà en production est `PublicSharePasswordVault` : `aes-256-gcm`, IV de 12 octets, tag de 16 octets, AAD. Il chiffre un mot de passe court. Il ne se réutilise pas tel quel pour un fichier de plusieurs gigaoctets, et sa dérivation `hash('sha256', prefixe + secret)` n’est pas la clé fichier.

`UserHardDeleteVaultService` chiffre encore en CBC avec un HMAC séparé. Ce n’est pas le stockage des fichiers.

---

## 1. Faille

CBC sans tag accepte un chiffré modifié. Un segment peut être remplacé par un autre segment chiffré sous la même clé, tronqué, ou réordonné. `openssl_decrypt` peut alors rendre un clair faux, ou un clair que le lecteur écrit avant d’avoir une raison cryptographique de s’arrêter. Le CRC-32 et le SHA-256 stockés en base ne couvrent pas cet échange : ils ne sont pas recalculés comme condition du déchiffrement, et un attaquant qui modifie le disque peut les ignorer.

Avec une clé de 32 octets, la réutilisation d’un IV GCM est une rupture du mode, pas un détail de format. Un IV aléatoire de 12 octets par segment est unique avec une très forte probabilité, mais la reprise par ticks du job `file_encrypt` réécrit un segment. Si la reprise chiffre à nouveau le même segment avec le même IV et **ajoute** les octets à la suite, deux chiffrés existent sous le même couple clé + IV. Le format doit rendre cette réécriture impossible.

Cette epic couvre le vol et la modification du fichier **sans** la clé, et la modification du fichier **avec** un accès disque. Elle ne couvre pas un administrateur ou un serveur qui détient `APP_FILE_ENCRYPTION_KEY` : ce processus déchiffre encore tout. Ce second objectif est le chiffrement dans le navigateur (points 12 et 13 de `docs/todo.md`), hors d’ici.

---

## 2. Objectifs

### Fonctionnels

- Tout nouveau fichier écrit sur disque est au format CVF3, AES-256-GCM, un tag par segment.
- Un segment modifié, réordonné, tronqué, ou déplacé dans un autre fichier est refusé. Le lecteur ne renvoie pas le clair de ce segment.
- Un téléchargement Range continue de ne déchiffrer que les segments utiles, y compris pour un fichier jusqu’à 100 Gio.
- Un job `file_encrypt` interrompu reprend sans réutiliser un IV.
- Un fichier CVF2 ou un blob v1 déjà produit avec la clé **courante** de 32 octets se déchiffre encore.
- Les fichiers produits avec l’ancienne clé de 40 caractères restent illisibles. Aucun chemin ne revient à « prendre les 32 premiers octets ».

### Techniques

- Le format de la section 4 est le seul format v3. Pas de variante « en attendant ».
- La constante `CIPHER` du service ne passe pas seule à `aes-256-gcm` : les octets déjà sur disque ne sont pas du GCM.
- La clé reste `APP_FILE_ENCRYPTION_KEY` parsée par `FileEncryptionKey`. La clé par fichier et HKDF ont été retirés de la checklist.
- `vendor/` ne change pas.

---

## 3. Périmètre

| Inclus | Hors périmètre |
|---|---|
| Format CVF3, écriture par ticks, lecture complète, Range, index | Clé par fichier et HKDF, retirés de la checklist |
| Bascule des quatre écrivains disque | Chiffrement dans le navigateur ([EPIC-SEC-CLIENT](./EPIC-SEC-CLIENT.md), [EPIC-SEC-ZK](./EPIC-SEC-ZK.md)) |
| Lecture CVF2 et blob v1 avec la clé courante | Réécriture de fond de tous les `.dat` existants |
| Reprise de tick sans réutilisation d’IV | `UserHardDeleteVaultService` (CBC + HMAC) |
| Tag vérifié avant d’émettre le clair du segment | `PublicSharePasswordVault` (déjà GCM, autre format) |
| Tests de la story 006 | Jetons de téléchargement, plafond de login, fichiers temporaires (points 6 à 9) |
| | Retour à une clé tronquée |

La purge d’un job `done` continue de ne supprimer que la méta. Le `.dat` livré reste sur disque (règle OPS). Un `.dat` absent avec une ligne `SharedFile` reste une 404 `storage_unreadable`.

---

## 4. Format CVF3 figé

### 4.1 En-tête, 32 octets

| Offset | Taille | Champ |
|---|---|---|
| 0 | 4 | Magic ASCII `CVF3` |
| 4 | 1 | Version `1` |
| 5 | 3 | Réservé, trois octets `0x00` |
| 8 | 8 | `plain_total`, entier non signé 64 bits gros-boutiste (`pack('J')`) |
| 16 | 8 | `file_nonce`, `random_bytes(8)`, tiré une fois à la création de l’en-tête |
| 24 | 8 | Réservé, huit octets `0x00` |

Le corps commence à l’offset **32**. Constante prévue : `V3_CIPHER_BODY_START_OFFSET = 32`.

Un fichier de clair vide est cet en-tête seul. Aucun segment. Le déchiffrement rend une chaîne vide.

### 4.2 Segment

Le clair est coupé par blocs de **4194304** octets. Le dernier bloc est plus court. L’ordre des segments est l’index `0`, `1`, `2`, …

Pour le segment d’index `i` et de clair de longueur `L` :

| Champ | Taille | Valeur |
|---|---|---|
| `iv_len` | 2, gros-boutiste (`pack('n')`) | `12` |
| IV | 12 | `file_nonce` (8 octets) puis index `i` en entier non signé 32 bits gros-boutiste |
| `cipher_len` | 4, gros-boutiste (`pack('N')`) | `L`. GCM ne rajoute pas de bourrage : le chiffré a la même longueur que le clair |
| chiffré | `L` | `openssl_encrypt` avec `aes-256-gcm`, `OPENSSL_RAW_DATA` |
| `tag_len` | 2, gros-boutiste | `16` |
| tag | 16 | tag renvoyé par OpenSSL |

L’IV n’est pas tiré au hasard par segment. Il est déterminé par le nonce du fichier et l’index. Deux segments du même fichier ont donc des IV distincts. Deux fichiers ont des nonces distincts, donc le segment 0 de l’un n’a pas l’IV du segment 0 de l’autre.

### 4.3 AAD, 29 octets

Données associées, dans cet ordre, sans séparateur :

| Champ | Taille |
|---|---|
| Magic `CVF3` | 4 |
| Version `1` | 1 |
| Index de segment, entier non signé 32 bits gros-boutiste | 4 |
| Longueur de clair du segment, entier non signé 32 bits gros-boutiste | 4 |
| `plain_total`, entier non signé 64 bits gros-boutiste | 8 |
| `file_nonce` | 8 |

L’AAD ne contient ni le chemin, ni l’identifiant `SharedFile`, ni le nom affiché. Le chemin change, et la ligne en base n’existe pas encore au premier tick.

L’index dans l’AAD est le même que l’index encodé dans l’IV. Un segment déplacé à un autre rang échoue au tag. Un segment copié dans un autre fichier échoue, parce que le nonce et le `plain_total` de l’en-tête d’arrivée ne sont pas ceux de l’AAD d’origine.

### 4.4 Échec

`openssl_decrypt` qui ne renvoie pas une chaîne, un `tag_len` différent de 16, un `iv_len` différent de 12, ou un clair dont la longueur n’est pas `cipher_len`, lèvent `file.encryption.invalid_payload`. Le segment n’est pas écrit vers le client, le hash, ni le fichier de sortie. Le message public ne distingue pas « mauvaise clé » et « octets modifiés ».

### 4.5 Index

Fichier voisin `{storage}.cvf3idx`, JSON, même forme que l’index v2 :

```json
{
  "version": 1,
  "plain_chunk_bytes": 4194304,
  "plain_total": 0,
  "cipher_offsets": []
}
```

`cipher_offsets[i]` est l’offset absolu du premier octet du segment `i` (le `uint16` de `iv_len`). Pour un fichier non vide, `cipher_offsets[0]` vaut 32. Le nombre d’offsets est le nombre de segments, pas un offset de fin en plus.

L’index v2 (`.cvf2idx`, magic `CVF2`) ne change pas et n’est pas relu pour un fichier `CVF3`.

`content_sha256` et le CRC-32 restent les empreintes du clair. Ils ne remplacent pas le tag.

---

## 5. Reprise des ticks

L’état déjà persisté dans `encrypt_state` (`plain_done`, `cipher_offsets`, `header_written`) gagne `file_nonce` : 16 caractères hexadécimaux du nonce de 8 octets.

Règles :

1. L’en-tête n’est écrit qu’une fois, en création, avec un nonce neuf.
2. Si `header_written` est vrai, le nonce vient de l’état, ou à défaut des octets 16 à 23 de l’en-tête. Un second `random_bytes` est interdit sur ce fichier.
3. Avant de chiffrer le segment `i`, le fichier est tronqué à `cipher_offsets[i]` quand cet offset est connu, sinon à la fin du dernier segment complet. Le segment est ensuite écrit à cet offset. Il n’est pas ajouté après un segment partiel déjà présent.
4. Un segment dont le clair est déjà compté dans `plain_done` n’est pas rechiffré.
5. L’IV du segment `i` reste `file_nonce || i` à chaque réécriture. La troncature du point 3 est ce qui empêche deux chiffrés sous cet IV.

Un job dont l’en-tête n’existe pas repart de zéro avec un nonce neuf. Un job dont l’état est incohérent avec l’en-tête (nonce différent, `plain_done` au-delà du fichier) échoue avec `file.encryption.failed` plutôt que d’empiler un second corps.

Le budget par tick (`TICK_PLAIN_BUDGET` côté job, multiple du bloc de 4 Mio côté service) reste un plafond de clair traité par appel. Le tag d’un segment n’est écrit qu’avec son chiffré complet : un tick ne laisse pas un segment sans tag.

---

## 6. Lecture et Range

Le lecteur reconnaît le magic :

- `CVF3` : GCM, section 4 ;
- `CVF2` : CBC actuel, inchangé ;
- sinon : blob v1 base64, inchangé, dans la limite déjà imposée par `decryptFromStorage`.

`isV2StorageFormat()` reste vrai seulement pour `CVF2`. Un prédicat distinct couvre `CVF3`. `EncryptedRangeReader` accepte les deux formats segmentés. Le chemin CBC n’est pas appelé sur un corps `CVF3`.

Pour servir une plage d’octets, le lecteur charge le segment entier, vérifie le tag, puis n’écrit que la sous-plage demandée. La vérification a lieu avant tout `fwrite` de ce segment. Un segment de 4 Mio en mémoire est le compromis déjà tenu par la taille de bloc actuelle.

L’index manquant ou rejeté se reconstruit en parcourant les longueurs du corps, comme le scan v2, puis se réécrit en `.cvf3idx`. Un tag invalide pendant ce scan interrompt la reconstruction.

**Suite.** La lecture `CVF2` et v1 décrite ici sera retirée par [EPIC-SEC-LEGACY-CIPHER](./EPIC-SEC-LEGACY-CIPHER.md) après purge prod des fichiers concernés (`docs/todo.md` point 14).

---

## 7. Critères d’acceptation globaux

1. Un clair d’un octet, un clair vide, un clair de exactement 4 Mio et un clair de 4 Mio + 1 octet font un aller-retour CVF3 exact.
2. Un octet du chiffré modifié, deux segments échangés, un tag raccourci, un nonce d’en-tête modifié : le déchiffrement lève `file.encryption.invalid_payload` et n’écrit pas le clair du segment touché.
3. Deux fichiers ont des `file_nonce` différents. L’IV du segment 0 est ce nonce suivi de quatre octets nuls.
4. Une reprise de tick après un segment partiel tronque puis réécrit. Le fichier final ne contient qu’un exemplaire de chaque index, et se déchiffre.
5. `UploadEncryptJobService`, `FilesController`, `ZipExtractService` et `SharedFileContentUpdateService` produisent du `CVF3`.
6. `FileEncryptionService` n’appelle plus `openssl_encrypt` avec `aes-256-cbc`.
7. Un fixture `CVF2` chiffré avec la clé de test courante se déchiffre encore. Un blob v1 aussi.
8. Une clé de 40 caractères est toujours refusée au parse.
9. Une plage Range au milieu d’un fichier de plusieurs segments ne déchiffre pas les segments hors plage, et vérifie le tag des segments lus.
10. La purge d’un job `done` ne supprime pas le `.dat`.
11. `vendor/` ne change pas.

---

## 8. Risques

- **Fichiers CVF2 déjà écrits avec la clé courante.** Ils restent lisibles. Ils restent modifiables sans détection. Cette epic ne les réécrit pas. Une réécriture de fond, si elle est décidée plus tard, est un autre chantier : elle double l’espace disque le temps de la copie et ne doit pas réutiliser le nonce d’un fichier déjà publié.
- **Ancienne clé de 40 caractères.** Ces `.dat` sont déjà illisibles depuis le durcissement de `FileEncryptionKey`. Cette epic ne les récupère pas.
- **Reprise et IV.** Oublier la troncature rend le fichier indéchiffrable ou, pire, réutilise un IV. La story 002 teste ce cas avant la bascule des appelants.
- **Range.** Écrire le clair avant le tag annule l’intérêt du mode sur le téléchargement. La story 003 l’interdit explicitement.
- **Index v2 sur un fichier v3.** Un mauvais magic d’index ferait chercher un offset CBC dans un corps GCM. Les extensions `.cvf2idx` et `.cvf3idx` restent distinctes.
- **Empreinte du clair.** Un test qui traiterait `content_sha256` comme une preuve d’intégrité du chiffré serait un faux positif. Le tag est la preuve.

---

## 9. Stratégie de validation

Tests PHPUnit unitaires sur `FileEncryptionService` et, pour le Range, sur `EncryptedRangeReader`, sans navigateur. La story 006 rassemble les cas et ne remplace pas les critères des stories 001 à 005.

Pas de chiffrement d’un fichier réel de la plateforme pendant les tests. Les fixtures sont créées dans le répertoire temporaire du test, avec la clé de test.

---

## 10. Definition of Done

- Les stories 001 à 006 sont implémentées et leurs critères sont verts.
- Un segment CVF3 altéré ne produit pas de clair.
- Les quatre écrivains disque émettent `CVF3`.
- La lecture `CVF2` et v1 de test reste verte.
- `vendor/` ne change pas.
- Cette epic passe au statut **Implémenté** dans ce tableau et dans `docs/epics/README.md` seulement quand la story 006 est verte.

---

## 11. Ordre d’implémentation

1. [STORY-SEC-GCM-001](../stories/STORY-SEC-GCM-001.md) — format, aller-retour, altération.
2. [STORY-SEC-GCM-002](../stories/STORY-SEC-GCM-002.md) — ticks et reprise sans réutilisation d’IV.
3. [STORY-SEC-GCM-003](../stories/STORY-SEC-GCM-003.md) — lecture, index, Range.
4. [STORY-SEC-GCM-004](../stories/STORY-SEC-GCM-004.md) — bascule des écrivains, retrait de l’écriture CBC.
5. [STORY-SEC-GCM-005](../stories/STORY-SEC-GCM-005.md) — lecture héritée v1 et CVF2.
6. [STORY-SEC-GCM-006](../stories/STORY-SEC-GCM-006.md) — filet de tests.

001 fige le codec. 002 et 003 s’appuient sur lui ; 003 peut suivre 002 de près, pas le précéder sur un fichier encore sans tag. 004 attend 002 et 003 : aucun appelant ne bascule tant que le Range v3 n’est pas lu. 005 se vérifie avec 003, et se referme après 004 pour confirmer que le retrait du writer CBC n’a pas emporté le reader. 006 s’écrit en dernier.

---

## 12. Audit de retrait — 2026-12-10

L’écriture `aes-256-cbc` vers `var/shared` est déjà retirée (`openssl_encrypt` n’utilise que `CIPHER_V3`). La dette restante est la **lecture** CVF2 et du blob v1, plus les index `.cvf2idx`. Le format cible reste CVF3 (`aes-256-gcm`). ZK01 n’est pas un format à supprimer. L’exécution (purge disque puis retrait du code) est [EPIC-SEC-LEGACY-CIPHER](./EPIC-SEC-LEGACY-CIPHER.md). Cette section est l’inventaire.

### 12.1 À retirer après purge des fichiers (pas avant)

| ID | Symbole | Nature |
|---|---|---|
| SEC-GCM-01 | `FileEncryptionService::CIPHER` (`aes-256-cbc`), l. 13 | Constante de lecture legacy |
| SEC-GCM-02 | `STORAGE_MAGIC_V2`, `V2_CIPHER_BODY_START_OFFSET`, `isV2StorageFormat` | Détection CVF2 |
| SEC-GCM-03 | `streamDecryptStorageContinueToHandle`, `readV2PlainTotalFromStorage`, `scanV2CipherOffsets` | API publique uniquement CVF2 |
| SEC-GCM-04 | Privées `decryptV2*`, `readV2CipherSegment` (env. l. 549–840) | Boucles CBC sans tag |
| SEC-GCM-05 | Branches `STORAGE_MAGIC_V2` et repli `decrypt()` dans `streamDecryptStorageIntoHashContexts`, `streamDecryptStorageToHandle`, `decryptFromStorage` | Fallback v1 base64 |
| SEC-GCM-06 | `decrypt()` l. 948 | Blob v1 (IV CBC + base64) |
| SEC-GCM-07 | `V2SegmentIndex`, `V2SegmentIndexService` | Sidecar `.cvf2idx` |
| SEC-GCM-08 | `EncryptedRangeReader` branches `isV2StorageFormat` (l. 40, 67–154) | Range CVF2 |
| SEC-GCM-09 | `cleanupCipherArtifacts` unlink `.cvf2idx` (`UploadEncryptJobService` l. 1064–1065) | Hygiène sidecar, utile tant que des CVF2 existent |
| SEC-GCM-10 | Tests et fixture : `Cvf2StorageFixture`, `FileEncryptionLegacyReadTest`, `FileEncryptionServiceV2Test`, `FileEncryptionServiceV2RangeTest`, `FileEncryptionServiceContinueTest`, `V2SegmentIndexServiceTest`, `V2SegmentIndexStrictTest`, T11 de `FileEncryptionV3SecurityTest` | Filet qui impose encore la lecture legacy |

`streamDecryptStorageRangeToHandle` et `streamDecryptStorageRangeFromIndex` sont **mixtes** : garder la branche `isV3StorageFormat`, retirer le reste. `decryptV3IndexedRange` type `V2SegmentIndex|V3SegmentIndex` : ne garder que `V3SegmentIndex` une fois SEC-GCM-07 parti.

### 12.2 Ne pas supprimer avec ce chantier

| Symbole | Raison |
|---|---|
| `CIPHER_V3`, `encryptPlainFileToV3Storage*`, `V3SegmentIndexService` | Format cible |
| `Zk01Framing`, `storage_format=zk01` | Chiffrement client, pas un legacy serveur |
| `PublicSharePasswordVault` | Déjà `aes-256-gcm`, mot de passe de lien, pas un `.dat` |
| `UserHardDeleteVaultService::CIPHER` `aes-256-cbc` | Instantané de suppression de compte, HMAC séparé, autre cycle de vie. Migration GCM = autre epic |
| `DownloadGrantService::ERROR_LEGACY` | Ancien jeton de grant, pas un format de fichier |
| `APP_FILE_ENCRYPTION_KEY` | Clé courante CVF3, pas une variable obsolète |

### 12.3 Ordre

1. Purge prod des `.dat` CVF2 / v1 ([EPIC-SEC-LEGACY-CIPHER](./EPIC-SEC-LEGACY-CIPHER.md) stories 001–002). Sans cela, retirer SEC-GCM-03 à 08 rend ces fichiers illisibles sans les effacer proprement.
2. Retirer SEC-GCM-01 à 10, PHPUnit du filet CVF3, `composer analyse` (PHPStan 2 est dans `composer.json`, pas de Psalm).
3. Un `.dat` ni CVF3 ni ZK01 répond `storage_unreadable` (404), jamais 500. `testExpiredDonePurgeRemovesMetaButKeepsCipher` reste vert.
