# EPIC DL-110 — Moteur unique de téléchargement, fiable jusqu’à 100 Go

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-DL110 |
| Statut | **Proposé** |
| Auteur | Stephane H. |
| Date | 2026-11-27 |
| Projet | StuWebStorage (Symfony 8.x, PHP 8.4, 64 bits requis) |
| Prédécesseur | [EPIC-DL100](./EPIC-DL100-telechargement-100go.md) livré (voir [bilan](./EPIC-DL100-bilan.md)) |
| Hors centre OPS | Inchangé : listing = `FilesDownloadLauncher` + `/dl/*` (EPIC-OPS US-16). La préparation d’archive reste une tâche `archive_prepare`. |

Taille cible : **100 Gio = 107 374 182 400 octets**. À `FileEncryptionService::PLAIN_CHUNK_BYTES = 4194304` (4 Mio), cela fait **exactement 25 600 segments** (indices `0` … `25599`).

Cet épic ne reprend pas le chantier DL-100. Il ferme les écarts encore présents dans le code après cette livraison : deuxième moteur de flux, index paresseux plafonné, grant à date fixe, ZIP public en mémoire, diagnostics incomplets, validation 100 Go non exécutée.

---

## 0. Pourquoi

DL-100 a introduit `RangeStreamResponder`, les grants HMAC et le ZIP virtuel Zip64/STORE. Le dépôt sert encore les octets par **plusieurs pipelines**, et un fichier CVF2 de plus de 1 Gio dont le sidecar manque est refusé ou parcouru depuis l’octet 0. Un transfert de 100 Go dure des heures et émet beaucoup de requêtes `Range` : un grant dont `expiresAt` est figé à l’émission peut mourir entre deux reprises, et le navigateur rejoue **la même URL**.

## 1. Vision

Un seul pipeline livre les octets d’un fichier ou d’une archive : `DownloadResourceInterface` → `RangeStreamResponder` → `CallbackWriteStream` → déchiffrement borné à un segment. Tout CVF2 a un `.cvf2idx` valide avant d’être téléchargeable. Un transfert actif n’expire pas. Aucun chemin de téléchargement ne charge le clair en mémoire ni n’assemble un ZIP sur disque.

## 2. Constat code (référence, ne pas réinterpréter)

| Fait observé | Où |
|---|---|
| Magie `CVF2`, segment 4 Mio, corps chiffré à l’offset 16, `pack('J')` / `unpack('J')` | `FileEncryptionService::STORAGE_MAGIC_V2`, `PLAIN_CHUNK_BYTES`, `V2_CIPHER_BODY_START_OFFSET`, `readV2PlainTotalFromHandleAfterMagic` |
| Sidecar écrit à la fin du chiffrement, rename atomique `{path}.cvf2idx` | `completeEncryptTick` → `writeV2SegmentIndexSidecar` (privé). Appelé par `encryptPlainFileToV2StorageTick` quand `complete`, donc par `UploadEncryptJobService` (ticks) et par `ZipExtractService` via `encryptPlainFileToV2Storage` |
| `loadIndex` : JSON invalide ou champs incohérents → `null` (indiscernable d’un fichier absent) | `V2SegmentIndexService::loadIndex` |
| `saveIndex` / `writeV2SegmentIndexSidecar` : pas de contrôle du nombre d’offsets | mêmes classes |
| HTTP : si pas d’index et `plainTotal > lazyIndexMaxBytes` (défaut 1 073 741 824) → `download.index_missing` | `EncryptedRangeReader::ensureIndex` |
| HTTP : si `loadIndex` renvoie `null` après `ensureIndex`, lecture linéaire | `EncryptedRangeReader::readRange` → `streamDecryptStorageRangeToHandle` → `decryptV2SegmentRange` (boucle depuis le début du fichier) |
| Seek indexé | `V2SegmentIndex::resolveCipherOffset` puis `streamDecryptStorageRangeFromIndex` (`fseek` puis `decryptV2SegmentRangeFromSeek`) |
| Deux moteurs de réponse | `RangeStreamResponder::respond` et `EncryptedStreamDeliveryService::buildEncryptedStreamResponse` |
| Grant : `expiresAt` signé, non glissant. Extraction `?g=` ou `X-Download-Grant` | `DownloadGrantService::mint` / `parse` / `extractRawFromRequest` |
| `/dl/file/{id}` et `/dl/archive/{token}` | `DownloadDeliveryController` |
| Session + `files_download` appelle aussi `RangeStreamResponder` | `FilesController::download` |
| Public : grant `public-file` **et** ticket cache `pub_dl_tkt.` ; fichier via `EncryptedStreamDeliveryService` ; base64 si `byteLen <= publicDownloadInlineMaxBytes` (3 145 728) | `PublicDownloadController::issueAuthorizedFileDownloadJson`, `downloadFile` |
| Dossier public : `PublicFolderZipService` → `FolderZipService::buildFolderZipFromFiles` (`decryptFromStorage` + `ZipArchive::addFromString`), plafond 500 Mio / 2 000 fichiers / 120 s | `config/services.yaml` `app.public_folder_zip_*` |
| `decryptFromStorage` refuse un v2 dont le clair d’en-tête dépasse 52 428 800 (`DECRYPT_STRING_MAX_BYTES`) | `FileEncryptionService` |
| `DownloadTokenService` n’est injecté nulle part | `src/Service/File/DownloadTokenService.php` |
| `KIND_PUBLIC_ARCHIVE` existe, aucun appelant ne le mint | `DownloadGrantService` |
| `FilesStorageGateSubscriber::isFilesModulePath` ne contient pas `/dl` | `src/EventSubscriber/FilesStorageGateSubscriber.php` |
| `security.yaml` : pas de règle `^/dl` | `config/packages/security.yaml` |
| `RangeStreamResponder` : `set_time_limit(0)`, `ignore_user_abort(false)`, `session_write_close` si session active, vidage `ob_*`, `echo` + `flush`, `connection_aborted` | callback de `respond` |
| `EncryptedStreamDeliveryService` : `ignore_user_abort(true)`, pas de vidage `ob_*` | `buildEncryptedStreamResponse` |
| `.htaccess` : `no-gzip` et `Cache-Control: private, no-transform, no-store` seulement pour `^/dl/` | `public/.htaccess` |
| `.user.ini` : `memory_limit=1024M`, `max_execution_time=14400`, pas d’`output_buffering` | `public/.user.ini` |
| Diagnostic : pas de phase `grant_issued` ; `downloadFile` logue `stream_end` **avant** le callback ; `DownloadAuditService` est vide | `DownloadDiagnosticLogger`, `PublicDownloadController::downloadFile` |
| Page `/files/download/{id}/progress` et JS manager / checkpoint / sinks encore présents, non branchés sur le listing | `FilesController::downloadProgressPage`, `public/js/files-download-*.js` |
| `templates/public_folder/landing.html.twig` charge `public/js/public-folder-landing.js`, fichier absent du dépôt | template seul |
| Seuil UI `APP_DOWNLOAD_DIRECT_MAX_BYTES` (209 715 200) recopie dans `app.download_manager_ui_threshold_bytes` | `config/services.yaml`, `.env.exemple` |

## 3. Principes figés

1. **Un moteur d’octets.** Tout téléchargement de fichier ou d’archive (authentifié ou public) passe par `RangeStreamResponder::respond`. `EncryptedStreamDeliveryService` ne sert plus de téléchargement.
2. **Pas de scan linéaire sur la requête HTTP.** Sans index valide, la réponse est `503` + code explicite. La reconstruction d’index est réservée à `app:storage:build-segment-index` (hors requête utilisateur).
3. **Mémoire constante.** Un worker de livraison ne retient qu’un segment clair (≤ 4 Mio) et le segment chiffré correspondant. Pic visé **&lt; 32 Mio** quelle que soit la taille, mesuré par `memory_get_peak_usage(true)`.
4. **URL stable pour la reprise native.** Le navigateur rejoue `?g=`. Le glissement de validité se fait **côté serveur** sur ce même jeton, pas par un nouveau grant que le gestionnaire de téléchargement ignorerait.
5. **ACL à chaque requête d’octets.** Le glissement n’empêche pas `authorizeFileGrant` / la revalidation d’archive. Partage retiré → échec immédiat.
6. **100 Gio est une borne de test, pas un plafond produit**, sauf les plafonds d’archive déjà configurés (`APP_DOWNLOAD_ARCHIVE_MAX_*`, `0` = illimité).
7. **PHP 64 bits obligatoire.** `PHP_INT_SIZE === 8`. Un binaire 32 bits ne doit pas démarrer la livraison (`503` + `download.php_int_32`).
8. Listing : `FilesDownloadLauncher` uniquement. Pas de modal OPS sur le clic télécharger (EPIC-OPS US-16).

## 4. Architecture cible

```
Clic / TOTP
    → émission grant v2 (jti + hard cap signé) + lease
    → GET|HEAD /dl/file/{id}?g=   ou   /dl/archive/{token}?g=
        → parse grant, slide lease, ACL base
        → FileDownloadResource | ArchiveDownloadResource
        → index O(1) obligatoire (fichier CVF2)
        → RangeStreamResponder (RFC 9110)
        → CallbackWriteStream, chunks ≤ 4 Mio, flush, abort client
```

Exception unique, bornée : aperçu inline et champ `contentBase64` **uniquement** si `byteSize <= app.public_download_inline_max_bytes` (3 145 728) **et** `<= FileEncryptionService` plafond `decryptFromStorage` (52 428 800). Au-dessus, pas de base64, pas de `Blob`, pas de `decryptFromStorage`.

Prévisualisation authentifiée `/files/preview/{id}` et image publique `/p/{token}/preview` utilisent le même `RangeStreamResponder` avec une disposition `inline` (nouveau paramètre), pas un second moteur. Le texte prévisualisé reste plafonné à `FilesController::MAX_TEXT_PREVIEW_BYTES` (20 971 520). L’image publique reste refusée hors extensions de `PublicImagePreviewSupport`.

## 5. Périmètre

| Dedans | Dehors |
|---|---|
| Index CVF2, grants, `/dl/*`, public fichier et dossier, ZIP, diagnostics, config HTTP, tests jusqu’à la borne 100 Gio | Refonte upload chunk / chiffrement (EPIC-ENC, UP-504) sauf l’écriture d’index déjà appelée en fin de tick |
| Suppression des chemins fichiers parallèles | Centre OPS (EPIC-OPS) |
| Exemples Nginx / Apache / PHP-FPM dans `docs/deploy/` | Affichage SHA-256 dans les propriétés (DL-100 US-12, toujours P2) |
| | Quota de flux simultanés (DL-100 US-15) |

---

## 6. Stories

### US-01 — Index `.cvf2idx` garanti, seek O(1) jusqu’à 100 Gio

**En tant que** livraison HTTP,  
**je veux** un sidecar valide pour chaque CVF2 avant tout `Range`,  
**afin de** seeker le segment en O(1) sans relire 100 Gio depuis l’offset 0.

**Problème actuel**

- L’index est déjà écrit en fin de chiffrement (`writeV2SegmentIndexSidecar` depuis `completeEncryptTick`). Ce n’est pas le trou principal.
- Le trou est la **lecture** : `V2SegmentIndexService::loadIndex` avale un JSON corrompu en `null` ; `EncryptedRangeReader::ensureIndex` reconstruit l’index dans la requête sous 1 Gio (`APP_DOWNLOAD_LAZY_INDEX_MAX_BYTES`, défaut 1 073 741 824) et lève `download.index_missing` au-dessus ; `EncryptedRangeReader::readRange` retombe sur `streamDecryptStorageRangeToHandle` si `loadIndex` est encore `null`.
- `resolveCipherOffset` fait `(int) floor($plainStart / $plainChunkBytes)` puis indexe le tableau. Sur un PHP 32 bits, 100 Gio déborde. Sur 64 bits, 107 374 182 400 tient dans un `int` signé (max 2^63−1).

**Décision format**

Le JSON reste le format. 25 600 entiers tiennent en ~300–400 Ko : `file_get_contents` + `json_decode` reste négligeable devant un segment de 4 Mio. Pas de format binaire dans cet épic. Le durcissement est la **validation**, pas un nouveau conteneur.

Contrat JSON (version `V2SegmentIndexService::INDEX_VERSION`, aujourd’hui `1`) :

| Champ | Règle |
|---|---|
| `version` | égal à `INDEX_VERSION` |
| `plain_chunk_bytes` | égal à `FileEncryptionService::PLAIN_CHUNK_BYTES` (4194304) |
| `plain_total` | `>= 0`, égal au champ `plain_total` de l’en-tête CVF2 (`readV2PlainTotalFromStorage`) et, à la livraison, à `SharedFile::getByteSize()` |
| `cipher_offsets` | liste d’entiers. Longueur = `0` si `plain_total === 0`, sinon `intdiv(plain_total + plain_chunk_bytes - 1, plain_chunk_bytes)`. Pour 100 Gio : **25600** |
| Offsets | strictement croissants, chacun `>= V2_CIPHER_BODY_START_OFFSET` (16), chacun tenable en `int` 64 bits |

`loadIndex` ne retourne plus `null` silencieux quand le fichier existe : il lève `file.encryption.index_corrupt` (JSON, version, longueur, monotonie). Fichier absent → retour `null` dédié (méthode `indexPath` + `is_readable` inchangée, résultat distingué par l’appelant).

Écriture : conserver `.{cvf2idx}.tmp` + `rename`. Après `rename`, relire via `loadIndex` ; si invalide, supprimer le sidecar et lever `file.encryption.index_write_failed`. `writeV2SegmentIndexSidecar` et `saveIndex` passent par **une** méthode publique `V2SegmentIndexService::saveIndex` (plus de double encodage dans `FileEncryptionService`).

**Comportement livraison (déterministe)**

`EncryptedRangeReader::ensureIndex` :

- v2 sans sidecar, ou `loadIndex` lève `index_corrupt` → **ne pas** appeler `scanV2CipherOffsets`. Lever `download.index_missing` ou `download.index_corrupt`.
- Supprimer le paramètre constructeur `$lazyIndexMaxBytes` et la clé `app.download_lazy_index_max_bytes` / `APP_DOWNLOAD_LAZY_INDEX_MAX_BYTES` du chemin HTTP.
- `readRange` : si v2, exiger un `V2SegmentIndex` déjà chargé. Interdire l’appel à `streamDecryptStorageRangeToHandle` / `decryptV2SegmentRange` sur ce chemin.

`RangeStreamResponder` ou `DownloadDeliveryController` mappe ces deux exceptions en **`503`**, en-tête `Retry-After` absent (ce n’est pas une charge), corps vide, événement diagnostic `index_missing` ou `index_corrupt` (`error`). Pas de `200` tronqué.

**Production de l’index**

- `encryptPlainFileToV2StorageTick` : inchangé sur le moment de l’écriture (dernier tick, `completeEncryptTick`), mais l’échec d’écriture **empêche** le `SharedFile` (`UploadEncryptJobService` ne flush pas la ligne si le tick complet lève ; `ZipExtractService` ne construit pas l’entité si `encryptPlainFileToV2Storage` lève).
- `app:storage:build-segment-index` : seul endroit autorisé à appeler `scanV2CipherOffsets` sur un gros fichier. Options conservées `--dry-run`, `--limit`. Ajouter `--id=` (un `shared_file.id`). Pas de plafond 1 Gio. Journal console : built / corrupt-rebuilt / skipped-unreadable. Un index présent mais invalide est reconstruit (pas traité comme « déjà là » via l’actuel `loadIndex !== null`).

**64 bits**

- Garde au boot du chemin de lecture : `PHP_INT_SIZE !== 8` → `download.php_int_32`.
- Test unitaire de `resolveCipherOffset` :
  - `plainStart = 0` → offsets[0]
  - `plainStart = 4194304` → offsets[1]
  - `plainStart = 107374182400 - 1` → offsets[25599]
  - `plainStart = 107374182400` → `file.encryption.index_invalid`
- Test de `streamDecryptStorageRangeFromIndex` : fichier CVF2 réel de 3 segments ; l’index est un objet construit en mémoire dont `plainTotal` vaut `107374182400` **uniquement** pour le calcul d’index (le test d’offset ne lit pas 100 Gio). Un second test relit un vrai petit fichier et compare le clair. `fseek` / `ftell` assertés `===` l’offset du segment, pas une valeur tronquée à 2^31.

**Fichiers**

`V2SegmentIndex.php`, `V2SegmentIndexService.php`, `FileEncryptionService.php` (`writeV2SegmentIndexSidecar`, `streamDecryptStorageRangeFromIndex`, `scanV2CipherOffsets`), `EncryptedRangeReader.php`, `BuildV2SegmentIndexCommand.php`, `config/services.yaml`, `.env.exemple`, `UploadEncryptJobService.php`, `ZipExtractService.php` (pas de nouvelle logique : s’assurer que l’exception remonte).

**Cas limites**

- `plain_total = 0` : 0 offset, `supportsRanges` reste faux côté responder si taille 0 (déjà : `supportsRanges && size > 0`). Pas de seek.
- Dernier segment plus court que 4 Mio : la longueur d’index est quand même `ceil(plain/chunk)` ; le déchiffrement existant tronque via `min(PLAIN_CHUNK_BYTES, plainTotal - segmentPlainStart)`.
- Sidecar plus récent que le `.dat` remplacé : `plain_total` ≠ en-tête → `index_corrupt`, pas de lecture.
- Deux écritures concurrentes : `rename` atomique ; le perdant laisse un `.tmp` supprimé. Pas de verrou inter-processus ajouté.

**Critères d’acceptation**

- [ ] Un CVF2 de test finalisé par `encryptPlainFileToV2Storage` a un `.cvf2idx` qui passe la validation stricte, y compris un clair de taille non multiple de 4 Mio.
- [ ] `APP_DOWNLOAD_LAZY_INDEX_MAX_BYTES` n’est plus lu par `EncryptedRangeReader`.
- [ ] Requête `Range` sur un v2 dont le sidecar est absent → `503`, phase `index_missing`, **zéro** appel à `scanV2CipherOffsets` (test double / compteur).
- [ ] Sidecar JSON tronqué → `503`, phase `index_corrupt`, pas de scan.
- [ ] `resolveCipherOffset(107374182400 - 1)` avec 25 600 offsets synthétiques retourne l’offset du dernier segment, en PHP 64 bits, sans warning.
- [ ] `build-segment-index --id=` reconstruit un sidecar invalide et la requête `Range` suivante répond `206`.

**Tests**

Unitaires : validation JSON (nombre d’offsets, monotonie, chunk size), offset 100 Gio, `saveIndex` round-trip. Fonctionnel : `Range` milieu d’un fichier de 12 Mio (3 segments) après suppression du sidecar → `503` ; après la commande → `206` et octets identiques au clair. Contrat : `EncryptedRangeReader.php` ne contient plus `lazyIndexMaxBytes` ni `streamDecryptStorageRangeToHandle`.

---

### US-02 — Un seul moteur : `RangeStreamResponder`

**En tant qu’** appelant HTTP,  
**je veux** que chaque téléchargement de fichier aboutisse à `FileDownloadResource` + `RangeStreamResponder`,  
**afin qu’** il n’existe plus qu’une implémentation de `206` / `ETag` / flush / abort.

**Problème actuel**

- `DownloadDeliveryController::deliverFile` et `FilesController::download` utilisent déjà `RangeStreamResponder`.
- `FilesController::preview` et `PublicDownloadController::downloadFile` utilisent `EncryptedStreamDeliveryService::buildEncryptedStreamResponse` (disposition inline ou `DISPOSITION_ATTACHMENT`). Ce service ignore l’abort (`ignore_user_abort(true)`), ne vide pas `ob_*`, et n’émet pas l’ETag fort.
- `issueAuthorizedFileDownloadJson` choisit base64, URL `/dl/file/{id}?g=`, ou laisse le JS retomber sur `/download/public/file?key=` selon `downloadManagerUiThresholdBytes` (`public-file-landing.js`, `useNative`).
- `DownloadTokenService` (`mint`, `isValidForRequest` qui retourne `true` si le jeton est absent) n’a aucun injecteur.
- `RangeStreamResponder` est injecté dans `PublicDownloadController` et n’y est pas appelé.
- `FileDownloadResource` force `Content-Type: application/octet-stream`.

**Cible**

`RangeStreamResponder::respond` accepte un argument de disposition déjà connu du code Symfony : `HeaderUtils::DISPOSITION_ATTACHMENT` par défaut, `DISPOSITION_INLINE` pour la prévisualisation. Le reste du contrat d’en-têtes ne change pas (`applyCommonHeaders`).

Point d’entrée unique des **fichiers** :

| Avant | Après |
|---|---|
| `GET\|HEAD /dl/file/{id}` | inchangé, moteur unique |
| `GET\|HEAD /files/download/{id}` | **302** vers `download_delivery_file` avec un grant `KIND_FILE` fraîchement minté (même ACL `canUserDownloadSharedFile`). Plus de second appel direct à `respond` dans `FilesController` |
| `GET\|HEAD /download/public/file?key=` | résolution du ticket cache existante, puis **302** vers `/dl/file/{id}?g=` (`KIND_PUBLIC_FILE`, acteur `public-challenge`), puis le ticket est supprimé. Pas de flux dans ce contrôleur. Une version suivante (même épic, critère ci-dessous) supprime la route quand le JS n’émet plus de `?key=` |
| `POST /files/{id}/download/token` | inchangé : JSON `download_grant`, `download_url` = route `download_delivery_file`. Champs `use_native` / `use_manager` / `download_token` **retirés** |
| Prévisualisation `/files/preview/{id}` | `FileDownloadResource` + `respond` en inline, `Content-Type` passé au constructeur (aujourd’hui le 3ᵉ argument `$mimeType` existe déjà, les appelants passent la constante par défaut). `rangeEnabled` équivalent : `supportsRanges()` du fichier, pas une liste à part — sauf refus texte `> MAX_TEXT_PREVIEW_BYTES` **avant** `respond` (`413`, déjà en place) |
| `GET /p/{publicToken}/preview` | même responder, inline, après `PublicImagePreviewSupport` + `requireAccessiblePublicSharedFile`. Interdit si `byteSize > public_download_inline_max_bytes` (`413`) : pas de `decryptFromStorage` sur une image énorme |

`EncryptedStreamDeliveryService` : classe et tests `EncryptedStreamDeliveryServiceTest` supprimés quand plus aucun appelant `src/` ne reste. `streamDecryptStorageToStdout` et `streamDecryptStorageRangeToStdout` deviennent privés ou sont supprimés s’ils n’ont plus d’appelant hors tests.

`DownloadTokenService` : fichier supprimé, aucun alias de service.

`contentBase64` : uniquement dans `issueAuthorizedFileDownloadJson` quand `byteLen <= $this->publicDownloadInlineMaxBytes`. Le JS `public-file-landing.js` ne construit un `Blob` que si `contentBase64` est présent. Sinon il appelle **toujours** `FilesDownloadLauncher.startNativeDownload(downloadUrl, download_grant)`. Suppression de la branche `endpointFile + '?key='` et de la lecture de `data-download-manager-threshold-bytes`.

Paramètres retirés de `config/services.yaml` et `.env.exemple` : `APP_DOWNLOAD_DIRECT_MAX_BYTES`, `app.download_direct_max_bytes`, `app.download_manager_ui_threshold_bytes`. Arguments constructeur `FilesController::$downloadDirectMaxBytes`, `$downloadManagerUiThresholdBytes`, et les équivalents de `PublicDownloadController` / `PublicFileLandingController`. Attributs Twig `data-download-manager-threshold-bytes` et `data-files-download-progress-url-template`.

Page `files_download_progress`, templates `download_progress_page.html.twig`, scripts `files-download-manager.js`, `files-download-progress-page.js`, `files-download-checkpoint.js`, `files-download-sinks.js` : supprimés, ainsi que leurs contrats fonctionnels qui exigent leur présence. Le listing charge seulement `files-download-launcher.js`.

**Contrat HTTP (RFC 9110), produit par `RangeStreamResponder` uniquement**

Rappel du comportement **déjà codé** à conserver et à verrouiller par tests (ne pas le réécrire autrement) :

| Requête | Statut |
|---|---|
| `HEAD` sans `Range` | `200`, `Content-Length` = `getSize()`, `Accept-Ranges: bytes` si `supportsRanges() && size > 0`, sinon `none` |
| `GET` sans `Range` | `200`, corps = clair intégral en chunks |
| `Range: bytes=0-0` | `206`, `Content-Range: bytes 0-0/{size}`, 1 octet |
| `bytes={size-1}-` ou suffixe `bytes=-1` | `206`, dernier octet |
| `bytes={size}-` | `416`, `Content-Range: bytes */{size}` |
| `bytes=0-1,2-3` | `416` (`HttpByteRange` : virgule → `http.range.multipart_not_supported`) |
| `If-None-Match` égal à l’ETag fort | `304` sans `Content-Disposition` |
| `If-Match` non satisfait | `412` |
| `If-Range` ETag différent | Range ignoré, `200` intégral |
| `ETag` | `FileDownloadResource::getStrongEtag` : `"f-{id}-{sha256 sur 32 hex}"` ou repli `"f-{id}-{byteSize}-{updatedAt}"`. Pas de préfixe `W/` |

`Content-Disposition` : `HeaderUtils::makeDisposition`. Nom d’origine + repli ASCII. Prévisualisation : `inline`.

`Content-Type` fichier téléchargé : rester `application/octet-stream` (valeur actuelle du constructeur). Prévisualisation : MIME déjà choisi par `FilesController` (`PREVIEW_STREAM_BY_EXTENSION`) ou `PublicDownloadController::detectMimeTypeFromExtension` / `PublicFilePreviewController`.

**Fichiers**

`RangeStreamResponder.php`, `FileDownloadResource.php`, `DownloadDeliveryController.php`, `FilesController.php` (`download`, `preview`, `issueDownloadToken`, `downloadProgressPage`), `PublicDownloadController.php`, `PublicFilePreviewController.php`, `PublicFileLandingController.php`, `public/js/files-download-launcher.js`, `public/js/public-file-landing.js`, `public/js/files-space.js`, templates listés dans le constat, `config/services.yaml`, `.env.exemple`.

**Cas limites**

- `HEAD` ne doit pas ouvrir le déchiffrement (déjà : `Response` vide avant le callback).
- Redirection `/files/download/{id}` : le grant est dans la query ; la réponse de redirection n’a pas de corps fichier. Les clients `curl -L` suivent. Le listing ne doit plus naviguer vers cette URL : il poste déjà le token (`files-space.js`). L’ancre `href` reste une dégradation sans JS : la 302 est le comportement dégradé, pas un second moteur.
- Fichier illisible : `DownloadDeliveryController` retourne déjà `500` avant `respond`. Le conserver.
- v1 (pas la magie `CVF2`) : `FileDownloadResource::supportsRanges` est faux. `readRange` avec `start !== 0` lève `download.range_unsupported`. Le responder, si `supportsRanges()` est faux, **ignore** `Range` et envoie `200` + `Accept-Ranges: none` en flux complet (`readAll`). Pour un v1 dont le clair dépasse 32 Mio de pic, ce flux charge encore tout le blob (`streamDecryptStorageToHandle` → `stream_get_contents`). **Hors réparation v1 dans cet épic** : un v1 `> 0` demandé en téléchargement répond `415` + code `download.legacy_unsupported` (clé i18n déjà présente : `files.flash.download_legacy_unsupported` / messages `download_legacy_unsupported`) **sans** charger le fichier. La commande de migration v1 de DL-100 US-02 n’est pas rouverte ici.

**Critères d’acceptation**

- [ ] `rg EncryptedStreamDeliveryService src` ne retourne plus de fichier PHP.
- [ ] `rg DownloadTokenService src` ne retourne plus rien.
- [ ] `rg contentBase64` : seule la branche `<= publicDownloadInlineMaxBytes` dans `PublicDownloadController`.
- [ ] `public-file-landing.js` ne contient plus `atob` hors présence de `contentBase64`, ni `?key=`.
- [ ] Matrice RFC du tableau ci-dessus verte sur `GET|HEAD /dl/file/{id}` (test HTTP).
- [ ] Prévisualisation vidéo : `206` sur `Range: bytes=0-1023`, `Content-Disposition: inline`.
- [ ] Un fichier de 4 Mio + 1 octet n’apparaît pas en base64 dans le JSON public.

**Tests**

Étendre `tests/Functional/Files/FilesDownloadRangeHttpTest.php` et `tests/Functional/Share/PublicDownloadRangeTest.php` pour qu’ils ciblent `/dl/file/{id}` et plus `EncryptedStreamDeliveryService`. Contrat statique sur l’absence des scripts manager dans `templates/files/index.html.twig`.

---

### US-03 — Grant qui ne meurt pas pendant un transfert actif

**En tant qu’** utilisateur qui reprend un fichier de 100 Gio après une coupure,  
**je veux** que l’URL déjà enregistrée par le navigateur reste valable tant que le transfert est actif et que j’ai encore le droit,  
**afin de** ne pas prendre un `403` au milieu des `Range`.

**Problème actuel**

`DownloadGrantService::mint` signe `expiresAt = time() + max(3600, $ttlSeconds)` (`APP_DOWNLOAD_GRANT_TTL_SECONDS`, défaut 604800). `parse` rejette `(int) $expiresAt < time()`. Aucune requête suivante ne prolonge **ce** jeton. Le gestionnaire natif (`files-download-launcher.js`) rejoue la même query `g`. Un en-tête « nouveau grant » ne met pas à jour l’URL stockée par le navigateur.

Le contrôle d’accès, lui, est déjà refait à chaque requête (`DownloadDeliveryController::authorizeFileGrant`, et pour l’archive la boucle `canUserDownloadSharedFile` + `410` si l’entrée a changé).

`session_write_close` n’est appelé que **dans** le callback de `RangeStreamResponder`, donc après le travail contrôleur. `ignore_user_abort` n’est pas harmonisé tant que l’autre moteur existe (US-02 le supprime).

`^/dl` n’est pas dans `access_control` ni dans `FilesStorageGateSubscriber`.

**Cible : même chaîne `g`, bail glissant serveur**

Format signé **v2** (préfixe explicite, 10 champs + signature, `parse` refuse toute autre longueur) :

```
v2 | kind | resourceId | actorType | actorId | jti | issuedAt | hardExpiresAt | fingerprint | signature
```

- `jti` : 16 octets hex (`bin2hex(random_bytes(16))`), lié au grant.
- `hardExpiresAt` : `issuedAt + APP_DOWNLOAD_GRANT_HARD_CAP_SECONDS` (défaut **7 776 000**, 90 jours). Au-delà, `403` code `grant_hard_expired`, même si des requêtes récentes ont eu lieu. C’est un plafond d’abus, pas la durée d’un transfert de 100 Gio (≈ 28 h à 1 Mio/s, ≈ 12 j à 100 Kio/s : les deux sont sous 90 jours **si** le bail glisse).
- Le TTL court actuel (7 jours **figés à l’émission**) n’est plus le critère de `parse`.

Bail, table `download_transfer_lease` (migration dédiée) :

| Colonne | Rôle |
|---|---|
| `jti` (unique) | clé |
| `kind`, `resource_id`, `actor_type`, `actor_id` | copie de contrôle, doit égaler le grant |
| `soft_expires_at` | `last_access_at + APP_DOWNLOAD_GRANT_SLIDE_SECONDS` |
| `last_access_at` | dernière requête `/dl` autorisée |
| `hard_expires_at` | copie du champ signé |

`APP_DOWNLOAD_GRANT_SLIDE_SECONDS` défaut **604800** (7 jours). À **chaque** `GET` ou `HEAD` dont la signature est valide et `now < hardExpiresAt` :

1. Charger le bail. Absent → le créer (`soft_expires_at = now + slide`) **sauf** si l’écart depuis `issuedAt` dépasse déjà le slide **et** qu’aucune ligne n’existe : dans ce cas `403` `grant_idle_expired` (jeton jamais utilisé, abandonné). Première utilisation dans la fenêtre de slide : création.
2. Si la ligne existe et `soft_expires_at < now` → `403` `grant_idle_expired` (aucune requête depuis 7 jours).
3. Sinon mettre à jour `last_access_at = now`, `soft_expires_at = now + slide`, puis enchaîner l’ACL.

Conséquence : une requête longue de plusieurs heures n’a pas besoin de renouvellement **pendant** son corps (le contrôle est en tête de requête). Une reprise `Range` 6 jours après le dernier octet réussit et repousse le bail. Une reprise 8 jours après le dernier octet échoue, même si le hard cap n’est pas atteint. Un transfert continu ou repris au moins une fois par période de slide n’expire pas.

`parse` vérifie la signature **avant** le bail. Jeton v1 (8 champs sans préfixe `v2`) → `403` `grant_legacy` (pas d’acceptation silencieuse : les grants déjà copiés dans des gestionnaires de téléchargement expirent selon l’ancienne date ; la doc d’exploitation le dit). Pas de double parse permanent.

ACL inchangée dans l’ordre **après** le bail, pour ne pas faire vivre un bail sur un `403` d’accès… Non : on slide **seulement** si l’ACL réussit, pour qu’un partage retiré ne prolonge pas le bail. Ordre : signature → hard cap → ACL → slide. Un `403` d’ACL ne met pas à jour `soft_expires_at`.

`authorizeFileGrant` et `canUserDownloadSharedFile` restent les fonctions appelées. Révocation : partage public inactif → `false` → `403` (fichier) ; archive : `410` déjà en place si fichier membre inaccessible ou modifié (`ArchiveDownloadResource::fromReadyArchive`).

Empreinte : le champ signé `fingerprint` doit égaler `FileDownloadResource::getStrongEtag()` (ou l’ETag d’archive) **au moment de la requête**. Écart → `409` `grant_fingerprint_mismatch` (le fichier a changé ; le navigateur ne doit pas coller des octets d’un autre contenu). Aujourd’hui `parse` stocke l’empreinte et ne la compare pas : c’est le correctif.

**Session et `^/dl`**

- `DownloadDeliveryController::deliverFile` et `deliverArchive` appellent `session_write_close()` **dès l’entrée** de l’action si `session_status() === PHP_SESSION_ACTIVE`, avant Doctrine et avant le flux. Le callback de `RangeStreamResponder` conserve le même appel (idempotent).
- `config/packages/security.yaml` : règle explicite `- { path: ^/dl, roles: PUBLIC_ACCESS }` **avant** `^/files`. Le grant est l’authentification. But : un `curl -C -` sans cookie ne passe pas par le formulaire de login.
- `FilesStorageGateSubscriber::isFilesModulePath` : ajouter `/dl` et le préfixe `/dl/`. Module fichiers désactivé → `404` comme pour `/download/public`.

**Journal**

À l’émission (`mint` appelé par `issueDownloadToken`, JSON public, création d’archive) : phase `grant_issued` (`ok`), `extra.jti`, `extra.hard_expires_at`, pas d’e-mail en clair (hasher via `DownloadDiagnosticLogger` si une identité est passée). `403` de bail : phase `grant_rejected`, `errorCode` = `grant_idle_expired` | `grant_hard_expired` | `grant_legacy` | `grant_fingerprint_mismatch`.

**Fichiers**

`DownloadGrantService.php`, nouvelle entité + repository `DownloadTransferLease`, migration, `DownloadDeliveryController.php`, `RangeStreamResponder.php` (session déjà dans le callback), `FilesStorageGateSubscriber.php`, `security.yaml`, `services.yaml`, `.env.exemple`, appelants de `mint` (`FilesController::issueDownloadToken`, `downloadSelectionZip`, `downloadFolderZip`, `sharedFolderDownloadZip`, `DownloadArchiveController`, `PublicDownloadController::issueAuthorizedFileDownloadJson`).

**Cas limites**

- Horloge : comparer avec `time()` en UTC, comme aujourd’hui. Pas de grâce réseau au-delà du slide.
- Deux `Range` parallèles du même `jti` : deux `UPDATE` du bail, dernier `soft_expires_at` gagne. Pas de verrou.
- `HEAD` slide aussi (un client probe le lien).
- Archive : même bail, `resourceId` = token d’archive. L’expiration **métier** de `DownloadArchive` (`410` si `isExpiredAt`) n’est pas remplacée par le bail. Aligner le slide d’archive existant (`touchLastAccess` + 7 jours dans `deliverArchive`) sur les **mêmes** constantes, pour qu’un ZIP de 100 Gio ne passe pas en `410` pendant que le grant vit. Règle : à chaque requête autorisée, `expiresAt` de l’archive = `max(expiresAt actuel, now + slide)` plafonné par le hard cap du grant.

**Critères d’acceptation**

- [ ] Grant émis, horloge de test avancée de 6 jours sans requête, puis `Range` → `206` et `soft_expires_at` repoussé.
- [ ] Avancée de 8 jours sans requête → `403` `grant_idle_expired`.
- [ ] Requêtes toutes les 24 h pendant 20 jours simulés → jamais `grant_idle_expired` ; au jour 91 depuis `issuedAt` → `grant_hard_expired`.
- [ ] Partage ami retiré entre deux `Range` → `403`, bail non prolongé.
- [ ] `ETag` du fichier modifié (SHA-256) → `409` `grant_fingerprint_mismatch`.
- [ ] `GET /dl/file/{id}` sans cookie de session, avec grant valide → `206`.
- [ ] Module stockage off → `GET /dl/file/1` = `404`.
- [ ] Pendant le callback de stream, `session_status() !== PHP_SESSION_ACTIVE`.

**Tests**

Unitaires `DownloadGrantService` (v2, signature fausse, hard cap). Fonctionnel avec horloge injectée ou colonnes de bail écrites à la main. Contrat security.yaml contient `^/dl`.

---

### US-04 — PHP, reverse proxy et client pour un flux long reprenable

**En tant qu’** exploitant,  
**je veux** les paramètres qui empêchent un proxy de bufferiser ou de couper un flux de 100 Gio,  
**afin que** la reprise `Range` soit le seul mode de récupération, pas une réponse tronquée sans `206`.

**Problème actuel**

Le dépôt ne contient pas de vhost Nginx ni de pool FPM. `.htaccess` ne désactive la compression que pour `^/dl/`. `.user.ini` fixe `max_execution_time = 14400` (4 h) : à lui seul, sans `set_time_limit(0)`, un seul `GET` continu meurt avant 100 Gio sur un lien lent. Le callback de `RangeStreamResponder` appelle déjà `set_time_limit(0)` **au début du corps** ; un proxy qui coupe avant ça n’est pas couvert par PHP.

`ignore_user_abort(true)` ne doit plus exister sur un chemin de livraison (US-02). Mémoire : le budget produit est &lt; 32 Mio par réponse ; `memory_limit = 1024M` du `.user.ini` peut rester (il couvre aussi l’upload) mais la livraison ne doit pas s’en approcher.

**PHP — à verrouiller dans le callback unique (`RangeStreamResponder::respond`), dans cet ordre**

1. `set_time_limit(0)`.
2. `ignore_user_abort(false)`.
3. `session_write_close()` si session active (en plus de l’appel contrôleur US-03).
4. `while (ob_get_level() > 0) { ob_end_flush(); }`.
5. Pour chaque chunk reçu par le sink : `echo` puis `flush()`. Taille max du chunk = un segment clair, 4 Mio (`PLAIN_CHUNK_BYTES`). Ne pas concaténer les segments.
6. `connection_aborted()` → drapeau, plus d’`echo`. Le `finally` de `EncryptedRangeReader::readRange` ferme le handle. Le log `stream_abort` reste émis en fin de callback (déjà le cas). Ne pas poursuivre le déchiffrement au-delà du segment en cours : le sink doit pouvoir signaler l’arrêt à `streamDecryptStorageRangeFromIndex`. Ajouter un contrôle entre segments (le callback d’arrêt retourne `false` ou lève une exception dédiée `download.client_aborted` attrapée sans `stream_failed`). Aujourd’hui le flag ignore les `echo` suivants mais **le déchiffrement continue jusqu’à la fin du Range** : pour un `GET` sans `Range` sur 100 Gio, une coupure laisserait le worker tourner jusqu’au bout. C’est le changement de cette story côté PHP.

`.user.ini` et bloc `mod_php` de `public/.htaccess` : ajouter `output_buffering = 0` (ou `Off`). Ne pas baisser `memory_limit` global (l’upload s’en sert). Commentaire en tête : la livraison dépend de `set_time_limit(0)` dans `RangeStreamResponder`, pas de `max_execution_time`.

**En-têtes de réponse ajoutés par `applyCommonHeaders` pour toute réponse `/dl`**

- Déjà : `Cache-Control: private, no-transform, no-store`.
- Ajouter : `X-Accel-Buffering: no`.

**Fichiers d’exemple à créer (pas des vhosts actifs)**

`docs/deploy/nginx-download.conf.example` :

```
location /dl/ {
    proxy_buffering off;
    proxy_request_buffering off;
    gzip off;
    proxy_read_timeout 86400s;
    proxy_send_timeout 86400s;
    send_timeout 86400s;
}
```

`docs/deploy/apache-download.conf.example` : `Timeout 86400` au vhost, rappel du `.htaccess` existant (`SetEnvIf Request_URI ^/dl/ no-gzip dont-vary`).

`docs/deploy/php-fpm-download.conf.example` : `request_terminate_timeout = 0` (sinon FPM tue le worker malgré `set_time_limit(0)`), `php_admin_value[output_buffering] = 0`.

Ces durées sont des exemples pour un `GET` long. La reprise `Range` reste le mode nominal si un proxy impose un timeout plus court : le bail US-03 doit survivre à cette coupure.

**Client**

| Script | Rôle après épic |
|---|---|
| `files-download-launcher.js` | Seul déclencheur listing et page publique : `POST` grant puis `<a download href="/dl/...?g=">`. Pas de lecture du corps, pas d’ETA (déjà documenté dans le fichier : le natif n’expose pas les octets) |
| `public-file-landing.js` | TOTP puis launcher. `Blob` seulement si `contentBase64` |
| `public/js/public-folder-landing.js` | **À créer** (le template le référence, le fichier n’existe pas). Même schéma que la landing fichier, endpoint de ZIP = US-05, pas d’assemblage local |
| `files-download-manager.js`, checkpoint, sinks, progress page | Supprimés (US-02). Pas de second mode OPFS |

Reprise : responsabilité du gestionnaire du navigateur et de `curl -C -`, qui envoient `Range` (+ `If-Range` ETag si le client le fait). Le serveur ne réimplémente pas un curseur OPFS.

**Critères d’acceptation**

- [ ] `output_buffering` est `0` dans `public/.user.ini` et le bloc `mod_php` de `public/.htaccess`.
- [ ] Les trois fichiers `docs/deploy/*-download.conf.example` existent avec les directives ci-dessus.
- [ ] Un test fonctionnel qui coupe le client après le premier chunk (stream wrapper ou client HTTP de test) observe `stream_abort` et un pic mémoire &lt; 32 Mio sur un fichier ≥ 64 Mio (plusieurs segments), pas une lecture jusqu’à `byteSize`.
- [ ] Réponse `/dl/file` contient `X-Accel-Buffering: no` et `Cache-Control: private, no-transform, no-store`.
- [ ] `files-space.js` n’appelle pas `FilesDownloadManager`.

**Tests**

Contrat sur `.user.ini`, `.htaccess`, présence des exemples. Test d’abandon : voir US-06.

---

### US-05 — ZIP 100 Gio sur le moteur virtuel, diagnostics sur tout le cycle

**En tant qu’** utilisateur d’un dossier public ou d’une sélection,  
**je veux** le même ZIP Zip64/STORE à la volée que le listing authentifié,  
**afin qu’** aucun ZIP ne soit assemblé en RAM ni sous `sys_get_temp_dir()`.

**Problème actuel**

- Sélection, dossier possédé et dossier partagé passent déjà par `DownloadArchiveService` + redirection `download_delivery_archive` (`FilesController::downloadSelectionZip`, `downloadFolderZip`, `sharedFolderDownloadZip`) avec une boucle synchrone `tickPrepare` plafonnée à 25 s.
- Le JS `files-archive-flow.js` fait `POST /files/archives` + `tick` + launcher. Les deux coexistent.
- `FolderZipService::buildFolderZipFromFiles` déchiffre chaque fichier en chaîne (`decryptFromStorage`, donc ≤ 50 Mio par fichier) et `addFromString`. `PublicFolderZipService::buildPublicSubtreeZip` l’appelle. Plafonds codés : 524 288 000 octets, 2 000 fichiers, 120 s. `buildFolderZip` n’a aucun appelant.
- `KIND_PUBLIC_ARCHIVE` n’est jamais minté. `downloadFolder` (`GET /download/public/folder`) streame le fichier temporaire puis `unlink`.
- `DownloadDiagnosticLogger::log` existe ; les phases réellement écrites par `RangeStreamResponder` sont `range_invalid`, `stream_range`, `stream_start`, `stream_end`, `stream_abort`. Pas de `grant_issued`. `PublicDownloadController::downloadFile` écrit `stream_end` avant le corps. `DownloadAuditService::create` / `createDenied` sont vides.
- Le template dossier public pointe vers un JS absent.

**Cible ZIP**

Un seul assembleur : `VirtualZipLayout` + `ArchiveDownloadResource` + `RangeStreamResponder`. Méthode STORE, Zip64, déjà le cas.

- Supprimer `PublicFolderZipService` et `FolderZipService::buildFolderZip` / `buildFolderZipFromFiles`. Conserver `buildRelativeFolderPathFromRoot` (déplacer la méthode dans `DownloadArchiveService` ou la laisser sur `FolderZipService` réduit à ce helper — une seule classe, plus de `ZipArchive`).
- Après TOTP dossier (`issueAuthorizedFolderDownloadJson`) : `DownloadArchiveService` crée une archive `KIND` dédié dossier public, acteur `ACTOR_PUBLIC_CHALLENGE` + id de challenge, entrées = fichiers `isPublicShareActive()` du sous-arbre (même filtre qu’aujourd’hui). Pas de plafond 500 Mio caché : les plafonds sont `APP_DOWNLOAD_ARCHIVE_MAX_TOTAL_BYTES` (0 = illimité) et `APP_DOWNLOAD_ARCHIVE_MAX_ENTRIES` (10 000). Dépassement → `413` et code déjà utilisé `download.archive_too_large` / `download.archive_too_many_entries`. Les clés `download.public_folder.zip_limit_*` restent pour ce `413`, ou sont mappées sur ces deux codes — un seul couple de codes en JSON.
- Préparation : si toutes les entrées ont déjà `content_crc32`, statut `ready` immédiat (`markReady` existant). Sinon le JSON public retourne `token`, `status: preparing`, et `public-folder-landing.js` appelle `POST /download/public/archives/{token}/tick` avec le grant de **préparation** (même `jti` famille, kind `public-archive`, resource = token) jusqu’à `ready`, puis `FilesDownloadLauncher`. Budget de tick = `APP_DOWNLOAD_ARCHIVE_TICK_SECONDS` (20). `DatabaseConnectionGuardian` reste sur le tick (EPIC-DB-LONGOPS).
- Les routes GET authentifiées `files_download_selection_zip`, `files_folder_download_zip`, `files_shared_folder_download_zip` ne bouclent plus 25 s dans le processus HTTP. Elles répondent en redirection vers la page fichiers **uniquement** sans JS n’est plus le chemin nominal : le JS existant `files-archive-flow.js` est le chemin. Les GET deviennent des alias qui créent l’archive et, si `ready`, redirigent vers `/dl/archive/{token}?g=`, sinon `409` JSON ou flash `files.archive.create_failed` si des CRC manquent — le client JS doit avoir fait les ticks. But : plus aucune requête HTTP ne prépare **et** n’envoie les octets. Documenter dans la story d’implémentation le choix retenu au moment du code : **préférer** que ces trois GET appellent la même séquence que `DownloadArchiveController::create` (JSON si `Accept: application/json` ou `X-Requested-With`, sinon redirect si `ready`).

`DownloadDeliveryController::deliverArchive` accepte déjà `KIND_PUBLIC_ARCHIVE`. Brancher l’acteur `public-challenge` : aujourd’hui seul `ACTOR_USER` rejoue l’ACL par entrée. Ajouter la branche challenge : chaque fichier de l’archive doit encore être `isPublicShareActive()` et passer `requireAccessiblePublicSharedFile`, sinon `410`.

**Diagnostics — phases obligatoires**

Toutes via `DownloadDiagnosticLogger::log`. Champs déjà supportés : `bytesTotal`, `bytesSent`, `durationMs`, `httpStatus`, `errorCode`, `errorMessage` (4000), `extra` scalaire (`range_start`, `range_end`, `client_aborted`, `is_resume`, `resource_kind`).

| Phase | Quand | status |
|---|---|---|
| `grant_issued` | `mint` réussi | `ok` |
| `grant_rejected` | parse ou bail ou ACL `/dl` en échec | `error` |
| `stream_start` | `respond`, pas de Range, avant le corps | `ok` |
| `stream_range` | `respond`, Range accepté, avant le corps | `ok` |
| `range_invalid` | `416` | `error` |
| `stream_abort` | `connection_aborted` ou `download.client_aborted` | `error` |
| `stream_failed` | exception de lecture autre que l’abandon | `error` |
| `stream_end` | callback terminé sans abandon | `ok` |
| `index_missing` / `index_corrupt` | US-01 | `error` |
| `archive_invalidated` | déjà dans `deliverArchive` | `error` |

`stream_end` / `stream_abort` / `stream_failed` portent `bytesSent` (octets réellement `echo`), `bytesTotal`, `durationMs`, `extra.range_start`, `extra.range_end`. Interdire un `stream_end` enregistré **avant** le callback (supprimer celui de `downloadFile` avec la route, US-02).

`DownloadAuditService` : ne plus l’appeler. Supprimer l’injection dans `FilesController`, `PublicDownloadController`, `DownloadDeliveryController` si plus aucun appel. La classe peut rester vide une version ou être supprimée dans cet épic : **supprimer** les appels et la classe si le conteneur n’a plus de référence.

Pas de canal Monolog `download` dans cet épic : la table `download_diagnostic_event` reste la source (admin `DownloadDiagnosticsAdminController` inchangé, il liste déjà phase / status / octets).

**Fichiers**

`DownloadArchiveService.php`, `ArchiveDownloadResource.php`, `DownloadDeliveryController.php`, `PublicDownloadController.php`, `PublicFolderZipService.php`, `FolderZipService.php`, `public/js/public-folder-landing.js` (création), `public/js/files-archive-flow.js`, `templates/public_folder/landing.html.twig`, `DownloadDiagnosticLogger.php`, `RangeStreamResponder.php`, `config/services.yaml` (retrait des arguments `public_folder_zip_*` s’ils n’ont plus de service).

**Cas limites**

- Dossier public sans fichier actif : `download.archive_empty` / clé actuelle `download.public_folder.zip_empty`, `400`, pas de fichier temporaire.
- Entrée &gt; 4 Gio : déjà Zip64 dans `VirtualZipLayout`. Le test US-06 doit couvrir une taille d’entrée synthétique &gt; 4 Gio au niveau layout (pas forcément un fichier réel de 5 Gio si le disque ne le permet pas) : `getTotalSize()` &gt; 4294967295 et en-têtes Zip64 présents dans `buildLocalHeader`.
- CRC manquant sur un fichier de 100 Gio : `tickPrepare` appelle `computeFingerprintsFromStorage` qui lit le clair en flux. C’est hors du processus de livraison `/dl`, borné par `tickSeconds`. Ne pas lancer ce calcul dans `deliverArchive`.
- Ticket dossier one-shot supprimé : le grant v2 remplace `downloadKey`.

**Critères d’acceptation**

- [ ] `rg addFromString src` ne montre plus `FolderZipService`.
- [ ] `rg sys_get_temp_dir src/Service/Share src/Controller/PublicDownloadController.php` ne montre plus de ZIP de téléchargement.
- [ ] Un dossier public de 3 petits fichiers se télécharge via `/dl/archive/{token}` et `unzip -t` réussit.
- [ ] Un fichier public retiré du partage entre deux `Range` de l’archive → `410`, phase `archive_invalidated` ou `grant_rejected` selon le point de refus (documenté dans le test : refus ACL entrée = `410`).
- [ ] Séquence interrompue puis reprise visible dans l’admin pour un même `downloadId` **par requête** (chaque `GET` a son `downloadId`, c’est le comportement actuel de `newDownloadId()` dans le contrôleur). Le lien entre reprises est le `jti` du grant, copié dans `extra.jti` de `stream_range` et `stream_end`. Critère : les deux requêtes partagent `extra.jti`, la seconde a `extra.range_start` &gt; 0 et `extra.is_resume = 1`.
- [ ] `bytesSent` du `stream_abort` est strictement inférieur à `bytesTotal` quand le client coupe, et n’est pas recopié depuis l’en-tête `Content-Length` avant le flux.

**Tests**

Fonctionnel public dossier (remplace l’hypothèse « ZIP temporaire »). Contrat : `PublicFolderZipService.php` absent. Unitaire layout &gt; 4 Gio. Diagnostic : assert en base sur les phases après un `Range` de test.

---

### US-06 — Tests automatisés et protocole 100 Gio

**En tant que** mainteneur,  
**je veux** une suite qui échoue si le seek 64 bits, la reprise ou le pic mémoire régressent,  
**afin de** ne pas déclarer 100 Gio sans mesure, et de pouvoir le mesurer quand le disque le permet.

**Hors de cette story** : prétendre qu’un transfert réel de 100 Gio a réussi sur une machine qui n’a pas l’espace. Le bilan DL-100 constate ~47 Gio libres et « E2E HTTP 100 Go non exécuté ». On ne change pas ce fait. On ajoute les tests qui tiennent sur un poste de développement **et** le protocole conditionnel.

**Tests unitaires (`tests/Unit/Service/Download`, `tests/Unit/Service/File`)**

1. `V2SegmentIndex::resolveCipherOffset` aux bornes US-01, y compris `plainStart = 107374182400 - 1` avec 25 600 offsets (générés par formule, pas lus sur disque). Assert `PHP_INT_SIZE === 8` en `setUp` ; skip explicite sinon.
2. `V2SegmentIndexService::loadIndex` : JSON trop court, offset non monotone, `plain_chunk_bytes` ≠ 4194304 → `index_corrupt`.
3. `DownloadGrantService` v2 : slide simulé par la couche lease (repository en mémoire ou sqlite de test), pas par un `expiresAt` signé de 7 jours figé.
4. `VirtualZipLayout::fromEntries` avec une entrée de taille 5 000 000 000 et une de 100 octets : `getTotalSize()` &gt; 2^32, en-tête local contenant le marqueur Zip64 (assertion sur les octets de `buildLocalHeader`, pas sur un binaire externe).
5. `HttpByteRange::parseHeader` : `bytes=107374182399-107374182399` sur `totalSize = 107374182400` → start/end corrects, `getLength() === 1`.

**Tests fonctionnels (WebTestCase, fichiers réels petits)**

6. CVF2 de 12 Mio (3 segments) : `Range` début (`0-4095`), milieu (offset `4194304`), fin (derniers 100 octets). Corps comparé au clair. `Content-Range` exact.
7. Même fichier, sidecar supprimé → `503` `index_missing`.
8. Reprise : première requête interrompue (client de test qui lit N octets et ferme) → `stream_abort`, `bytesSent` ≤ N + un segment. Seconde requête `Range: bytes={bytesSent}-` → `206`, concaténation = clair, SHA-256 égal.
9. Grant : deux requêtes espacées par un `soft_expires_at` réécrit en base à `now + 60` puis horloge ou mise à jour manuelle à une date passée → `403` puis, après nouveau grant, `206` au même offset.
10. Pic : `memory_get_peak_usage(true)` autour de `readRange` sur le fichier de 64 Mio (ou 12 Mio si le poste est juste) &lt; 32 Mio. Assertion dans le test, pas un commentaire.

**Protocole conditionnel 100 Gio (non bloquant pour la CI)**

Groupe PHPUnit `large` ou script `tests/e2e/bin/smoke-download-php.php` déjà présent, documenté dans cette story :

- Variable `DL110_LARGE=1`.
- Prérequis disque : ≥ 250 Gio libres (même calcul que DL-100 §9.6 : source + chiffré + téléchargé).
- Étapes : chiffrer un fichier dont le clair fait 107 374 182 400 octets **ou**, si le temps CPU l’interdit, un fichier sparse dont l’en-tête CVF2 et l’index annoncent cette taille **n’est pas accepté** comme preuve de déchiffrement (les octets seraient des zéros non chiffrés de façon réaliste). La preuve 100 Gio exige un CVF2 produit par `encryptPlainFileToV2Storage` et un SHA-256 du clair comparé après `curl -C -`.
- Coupure à l’offset 107 266 808 218 (99,9 Gio = 100 Gio − 100 Mio, soit `107374182400 - 104857600`) puis reprise. `extra.range_start` journalisé égal à cet offset.
- Sans `DL110_LARGE=1`, ces tests sont skippés et le bilan d’épic doit le dire. Ne pas marquer la case « 100 Gio exécuté » dans le Definition of Done tant que le rapport n’est pas dans `tests/e2e/reports/`.

**Critères d’acceptation**

- [ ] Les points 1 à 10 sont dans le dépôt et verts en CI, sans `DL110_LARGE`.
- [ ] Le protocole 100 Gio est écrit dans cet épic (section ci-dessus) et le script échoue clairement si la variable est posée mais le disque est insuffisant (message, pas un hash faux).
- [ ] Aucun test ne dépend de `EncryptedStreamDeliveryService` ni de `files-download-manager.js`.

**Fichiers de tests**

Nouveaux ou étendus sous `tests/Unit/Service/Download/`, `tests/Unit/Service/File/`, `tests/Functional/Files/FilesDownloadRangeHttpTest.php`, `tests/Functional/Share/PublicDownloadRangeTest.php`. Pas de test qui exige 100 Gio en CI.

---

## 7. Ordre d’implémentation

```
US-01 index (bloquant pour un Range 100 Gio)
    → US-02 moteur unique
        → US-03 bail + ^/dl
            → US-04 abort réel, output_buffering, exemples proxy
US-05 ZIP public + phases de log (après US-02 et US-03, car le dossier public mint un grant v2)
US-06 en parallèle dès US-01, complété à chaque story
```

US-04 dépend de US-02 (un seul callback à instrumenter). US-05 dépend de US-03 pour le grant public d’archive.

## 8. Definition of Done

- [ ] US-01 à US-06 : critères cochés, PHPUnit ciblé vert.
- [ ] Plus de livraison fichier via `EncryptedStreamDeliveryService`, `DownloadTokenService`, `FolderZipService::buildFolderZipFromFiles`, ni base64 au-dessus de 3 145 728 octets.
- [ ] `GET /dl/file/{id}` et `GET /dl/archive/{token}` : RFC 9110 du tableau US-02, index obligatoire, bail glissant, `session` fermée avant le corps, pic &lt; 32 Mio sur le test 64 Mio.
- [ ] `docs/deploy/nginx-download.conf.example`, `apache-download.conf.example`, `php-fpm-download.conf.example` présents.
- [ ] `.user.ini` et `.htaccess` : `output_buffering=0`. `.env.exemple` décrit `APP_DOWNLOAD_GRANT_SLIDE_SECONDS` et `APP_DOWNLOAD_GRANT_HARD_CAP_SECONDS`, et n’a plus `APP_DOWNLOAD_LAZY_INDEX_MAX_BYTES` ni `APP_DOWNLOAD_DIRECT_MAX_BYTES`.
- [ ] La case « transfert réel 100 Gio » n’est cochée que si un rapport `tests/e2e/reports/` le prouve. Sinon elle reste ouverte, sans être présentée comme faite.
- [ ] EPIC-OPS US-16 respecté : le listing ne réintroduit pas de modal de téléchargement.

## 9. Décisions

| Id | Décision | Écarté |
|---|---|---|
| ADR-1 | JSON `.cvf2idx` conservé, validation stricte, pas de scan HTTP | Sidecar binaire ; reconstruction paresseuse jusqu’à 100 Gio dans la requête |
| ADR-2 | Un responder, disposition en paramètre | Garder `EncryptedStreamDeliveryService` pour l’inline |
| ADR-3 | Bail en base sur un grant v2 à URL stable | Nouveau `g` à chaque `Range` (le navigateur ne le rejoue pas) ; TTL 7 jours figé à l’émission |
| ADR-4 | v1 non servi en téléchargement (`415`) | Charger le blob v1 ou livrer la commande de migration dans cet épic |
| ADR-5 | ZIP public = archive virtuelle, plafonds `APP_DOWNLOAD_ARCHIVE_*` | Conserver 500 Mio et `addFromString` |
| ADR-6 | Preuve 100 Gio hors CI, opt-in disque | Skip silencieux présenté comme succès |

## 10. Hors épic

- Migration de masse v1 → v2 (DL-100 US-02, toujours non livrée en CLI dédiée).
- SHA-256 affiché dans les propriétés (DL-100 US-12).
- Limite de flux simultanés (DL-100 US-15).
- Canal Monolog `download`.
- Modification du format de segment CVF2 ou de `PLAIN_CHUNK_BYTES`.
