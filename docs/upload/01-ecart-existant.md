# Écart — code livré vs cible

La cible est dans [02-modele-cible.md](./02-modele-cible.md). Ici, seulement le comportement actuel.

## Surface produit du centre

`EPIC-OPS` (P9, US-17) et `.cursor/rules/operations-center.mdc` imposent **deux types OPS par fichier** :

- `chunk_upload`, identifiant = `upload_id` (32 hex), dès la session ;
- `file_encrypt`, identifiant = id de job, créé seulement si le finalize réussit.

Il n’existe pas de `batchId`. `OperationsListService::listForOwner` concatène les uploads, les chiffrements, les extractions ZIP et les archives, puis applique `OperationsChunkEncryptDedup` (règle A1).

A1 retire la ligne `file_encrypt` corrélée (`payload.uploadId`) tant que le `chunk_upload` du **même** `upload_id` est `pending`, `running`, `failed` ou `cancelled`. Conséquence : au plus une ligne visible par fichier pendant l’envoi, puis une ligne chiffrement quand le snapshot upload est `done`. Quinze fichiers terminés peuvent laisser jusqu’à trente lignes d’historique (snapshot upload `done` + job encrypt), pas une.

Les téléchargements listing ne sont pas des opérations. Les types `zip_extract` et `archive_prepare` le sont encore.

## File d’envoi : séquentielle, pas un pipeline

`uploadFileQueue` dans `public/js/files-space.js` enchaîne `uploadSingleFile` via `runNext`. Pour un fichier, `uploadSingleFile` envoie tous les chunks, `finalize`, puis `FilesUploadEncrypt.pollUntilTerminal` jusqu’au statut terminal. Le fichier suivant ne démarre qu’après ce `then`.

Il n’y a donc jamais, dans ce flux, un POST de chunk du fichier *n+1* pendant un tick de chiffrement du fichier *n*.

Le parallélisme n’existe pas non plus côté services d’upload (pas de pool). Le chiffrement est piloté par les ticks HTTP du client, pas par un worker qui avancerait tout seul pendant que le navigateur envoie l’octet suivant.

## Progression globale de la modale

Deux calculs se remplacent, ils ne se composent pas.

**Pendant les chunks.** `onGlobalProgress(completedBytes + loaded, totalBytes, …)` avec `totalBytes = Σ taille des entrées`. La barre est bien pondérée par la taille, mais le numérateur est uniquement de l’envoi. `completedBytes` n’augmente qu’après retour de `uploadSingleFile`, donc après envoi **et** chiffrement de ce fichier (`completedBytes += entry.size`). Pendant le chiffrement, les ticks ne passent pas par `onGlobalProgress`.

**Pendant le chiffrement.** `paintEncryptProgress(done, total, task)` réécrit la même barre globale avec `done/total` du **fichier en cours** (octets de clair du job). Un lot déjà avancé à ~80 % d’envoi peut repasser visuellement à 0–100 % d’un seul fichier. `encryptEta` est réinitialisé à l’entrée en `processing`, ce qui coupe aussi la lecture d’ETA globale.

Il n’y a pas de poids 1/2 envoi + 1/2 chiffrement. Un fichier de 1 Mio et un fichier de 2 Gio ne sont pas comparés dans une même formule sur tout le cycle : le 2 Gio domine l’envoi, puis la barre oublie le lot dès que le chiffrement de l’un des deux s’affiche.

La ligne de file (`updateQueueItemProgress`) suit `loaded/total` de l’envoi. L’état `processing` change le badge, pas une demi-barre de chiffrement reliée à la barre globale.

`currentUploadOpsTask()` publie **une** tâche, celle du fichier actif, et **change** `type` et `taskId` (`upload_id` puis id encrypt). `percent` y est écrit à `0`. Le centre et la modale ne partagent donc pas un pourcentage de lot.

## Annulation

La modale d’envoi a un seul bouton `data-ops-cancel`, mais `FilesOperations.cancel(taskId)` ne connaît qu’une tâche. L’exécuteur enregistré pour `chunk_upload`, `file_encrypt` et `upload_encrypt` :

- pose `uploadCancelRequested` et abort le XHR actif ;
- si le `taskId` est un `chunk_upload`, `POST /files/upload/cancel` avec cet `upload_id` ;
- si c’est un chiffrement, `FilesUploadEncrypt.cancelTask` pour cet id.

`uploadFileQueue`, si `context.isCancelled()` au début de `runNext`, marque en `cancelled` les entrées encore `pending` ou `uploading`. C’est un état **mémoire de l’onglet**. Aucun manifeste serveur ne liste ces fichiers. Un fichier dont la session n’a pas été créée n’a pas de snapshot `var/ops/chunk_upload/…`.

Cas à part : si `uploadSingleFile` retourne `cancelled` alors que le drapeau global n’est pas la cause, `runNext` rappelle quand même la suite. L’annulation « métier » d’un seul id ne définit pas l’arrêt du lot ; seul le drapeau client le fait, et il est branché sur la tâche courante.

Annuler ne parcourt pas les autres sessions ni les autres jobs. Avec le séquencement actuel il y a au plus un envoi et un chiffrement actifs, donc l’effet pratique est souvent « le fichier en cours + le reste de la file en local ». Dès qu’un pipeline ou un second onglet existe, ce n’est plus vrai. Le fallback `EPIC-UP-504b` peut remplacer un `upload_id` par un autre : le cancel HTTP vise l’id connu de la tâche OPS, pas forcément l’id de reprise.

Les snapshots terminaux de `ChunkUploadOpsService` sont immuables (`chunk_upload.snapshot.immutable` si réécriture). On ne peut pas « compléter » un snapshot fichier avec la liste du lot après coup.

`POST /files/operations/purge` (EPIC-OPS-PURGE) vise les tâches non-`done` de l’owner, pas un lot. Les `SharedFile` déjà créés ne sont pas retirés par la rétention OPS. Un chiffrement `failed` peut conserver le clair 24 h pour **Réessayer** (`EPIC-ENC-RETRY`) : ce n’est pas une annulation de lot.

## Historique et réouverture

Une annulation persistée est une ligne `chunk_upload` et/ou `file_encrypt` au statut `cancelled`, libellé = nom du fichier (`label` du snapshot, sinon `upload`). `toOperationArray` expose `doneBytes` / `totalBytes` / `percent` de **cet** upload, `cancelSupported: false`, `payload` limité à `uploadId`, `encryptTaskId`, dossier, `correlationKey`. Pas de chemins frères, pas de tailles du reste du drop.

Rétention : métadonnées terminales masquées ~86400 s après `finished_at`, purge opportuniste. Passé ce délai, il n’y a plus rien à rouvrir.

Dans le centre, une ligne d’historique qui n’est pas un `file_encrypt` en échec avec retry reçoit **Voir**. Le clic appelle `FilesOperations.resume(taskId)`, le même chemin que **Reprendre** : `show` de la modale du `modalKey` (`files_upload` → `#filesUploadModal`) puis `hydrate`.

`hydrate` pour un encrypt ne montre la progression et ne relance le poll que si `status === 'running'` et `taskId` 32 hex. Un `cancelled` ne charge pas de file. Pour un `chunk_upload`, `hydrate` mémorise la tâche et sort. `hidden.bs.modal` sur cette modale, si rien n’est `running`, remet `queueEntries` / `uploadOpsTask` à zéro via le flux de fermeture. Il n’y a pas de modale liste en lecture seule.

Donc « Voir » un envoi annulé ne peut pas afficher « ce qui était dans le drop » : cette information n’a jamais été enregistrée, et l’UI réutilise la modale d’envoi vivante.

## Synthèse chiffrée de l’écart

| Invariant cible | Code actuel |
|---|---|
| 1 geste = 1 opération | 1 fichier = 1 `upload_id` + 0..1 `file_encrypt` |
| % lot = Σ tailles, 50 % envoi + 50 % chiffrement | % envoi du lot, puis % chiffrement du fichier actif |
| Dès que le fichier *n* est reçu, chiffrement de *n* pendant l’envoi de *n+1* | Chiffrement de *n* bloque *n+1* |
| 1 bouton annule tout envoi et tout chiffrement du geste | 1 bouton annule la tâche OPS courante + le drapeau client de la file |
| 1 historique `cancelled` réouvrable en liste figée | N snapshots fichier ; `resume` sans manifeste |

Le détail par fichier dans la modale (file, états `pending|uploading|processing|done|error|cancelled`) est le seul morceau déjà proche de la cible, et il est limité à la vie de l’onglet, avec une barre de ligne qui ne mesure que l’envoi.
