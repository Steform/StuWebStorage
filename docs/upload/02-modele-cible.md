# Modèle cible — lot d’envoi

Spécification à implémenter. L’existant est [01-ecart-existant.md](./01-ecart-existant.md). Les façons de la rater sont [03-risques-organisation.md](./03-risques-organisation.md).

## 1. Unité d’opération

Un clic **Envoyer** et un **drop** sont le même événement : `startBatch(entries)` après filtrage (`shouldFilterSystemUploadPath` et les plafonds déjà appliqués à la file). Le filtre a lieu **avant** la création du lot. Sinon le manifeste ment.

Le lot est un objet serveur, pas un regroupement visuel :

| Champ | Rôle |
|---|---|
| `batchId` | 32 hex, imprévisible, unique par geste. Clé OPS, clé d’annulation, clé de relecture. |
| `type` | `upload_batch` |
| `owner` | Propriétaire stockage effectif (godview compris, même règle que la liste OPS). |
| `status` | `running`, puis un terminal : `done`, `cancelled`, `failed`. |
| `label` | Résumé stable : nombre de fichiers et octets totaux. Pas le nom du fichier en cours. |
| `items[]` | Manifeste. Voir §5. |
| `finished_at` | Posé une seule fois, au passage terminal. Démarre la rétention 86400 s, comme les autres metas OPS. |

Un envoi d’un seul fichier est un lot de cardinalité 1. Pas de second chemin « hors batch » dans l’UI ni dans `GET /files/operations`.

Les jobs existants restent les moteurs :

- une session chunk = un item, `uploadId` ;
- un job `file_encrypt` = un item dont l’envoi est finalisé, `encryptTaskId`.

Ils référencent `batchId` + une clé d’item (`clientKey` stable dans le lot). Ils ne sont pas la ligne produit. `GET /files/operations` expose le lot et **masque** les enfants tant que le snapshot de lot est listable. Si le snapshot de lot est absent (corruption, purge partielle), les enfants redeviennent visibles : mieux que des opérations invisibles.

`zip_extract`, `archive_prepare` et le téléchargement listing ne entrent pas dans `upload_batch`.

## 2. Progression

### 2.1 Unité de travail

Pour chaque item de taille `S_i` octets (clair annoncé, `expected_bytes`) :

- `u_i` = octets d’envoi acceptés, bornés à `[0, S_i]` ;
- `e_i` = octets de clair chiffrés, bornés à `[0, S_i]`.

Le travail du lot est :

```text
workTotal = Σ 2 × S_i        (seulement les S_i > 0)
workDone  = Σ (u_i + e_i)
percent   = workTotal > 0 ? min(100, floor(100 × workDone / workTotal)) : voir §2.3
```

C’est exactement « 50 % envoi + 50 % chiffrement », pondéré par la taille :

```text
Σ S_i × (0,5 × u_i/S_i + 0,5 × e_i/S_i)  /  Σ S_i
```

Conséquence assumée : 1 Mio à côté de 2 Gio pèse `1 / (2048 + 1)` du lot. Le rang du fichier (`3/15`) n’entre pas dans le pourcentage.

`e_i` et `u_i` sont des octets de **clair**. Si le tick chiffrement expose une taille de chiffré différente, on ne l’additionne pas telle quelle : on projette sur `[0, S_i]` via la fraction de clair déjà traitée. Additionner clair + chiffré dans le même numérateur fausse le 50/50.

### 2.2 Où le pourcentage est calculé

Une fonction, des vecteurs de test partagés (jeux : 1 Mio + 2 Gio, chiffrement seul, fichier à 0 octet, annulation en cours de route).

- Le client l’utilise pour la barre **globale** de la modale, pour la barre **primaire de chaque ligne**, et pour le libellé du centre.
- Le serveur stocke `u_i`, `e_i`, `S_i` et recalcule à la lecture. Il ne stocke pas un pourcentage comme source de vérité.
- Après F5, le centre affiche le même nombre que la modale, parce que les deux lisent les mêmes compteurs.

La barre primaire d’une ligne est la même formule restreinte à cet item : `floor(100 × (u_i + e_i) / (2 × S_i))`. À côté, le détail de phase (envoi `u_i/S_i`, chiffrement `e_i/S_i`) est du texte ou deux indicateurs secondaires. Si la ligne n’affiche que l’envoi, elle atteint 100 % alors que l’item ne vaut encore que 50 % du lot : la modale n’est plus raccord avec la barre globale.

Arrondi : une seule division pour le lot, une par ligne. Ne pas sommer des pourcentages de lignes.

### 2.3 Cas limites de la formule

| Cas | Règle |
|---|---|
| `S_i = 0` | Exclu de `workTotal`. Affiché dans la liste. Traité comme les deux phases immédiatement terminées pour l’orchestration, sans faire bouger la barre. |
| Lot dont tous les `S_i` sont 0 | `workTotal = 0`. Pourcentage 0 tant que le lot est `running`, 100 seulement au statut `done`. Interdit de diviser par zéro. |
| Item `failed` après envoi complet | `u_i = S_i`, `e_i` figé au dernier tick. Le lot ne va pas à 100 %. Le statut lot n’est pas `done`. |
| Item encore `pending` | `u_i = e_i = 0`. Il reste dans le dénominateur. |
| Lot `cancelled` | On **fige** les compteurs. On ne retire pas les `pending` du dénominateur (sinon la barre remonte en mentant). Le pourcentage affiché plus tard est celui du manifeste figé, pas un recalcul qui ignorerait des items. |
| Item déjà `done` au moment de l’annulation | Reste `done` dans le manifeste. Ses octets restent dans `workDone` et `workTotal`. Le `SharedFile` n’est pas supprimé. |

### 2.4 ETA

`TransferEta` reste le seul estimateur (`transfer-eta.mdc`). On lui donne `(workDone, workTotal)`, pas les octets réseau seuls, et pas les octets du fichier chiffré en cours à la place du lot.

Le débit affiché est alors un débit de **travail** (envoi et chiffrement mélangés), pas un débit socket. Le libellé doit le dire. Réinitialiser l’estimateur au début du lot, pas à chaque changement de phase et pas à chaque fichier : une réinitialisation par phase reproduit le saut actuel de `paintEncryptProgress`.

Si le produit exige plus tard un débit réseau distinct du débit de chiffrement, ce sont deux estimateurs et deux libellés. Les mélanger dans une seule chaîne « Mo/s » sans dire laquelle est faux.

## 3. Pipeline

Profondeur fixée, pas un pool libre.

```text
au plus 1 session chunk en écriture
au plus 1 job file_encrypt en ticks
le chiffrement de l'item n démarre dès que son finalize a réussi
l'envoi de l'item n+1 peut être en cours pendant ce chiffrement
```

C’est un pipeline de profondeur 1, pas « quinze chiffrements en parallèle », pas « tous les uploads puis tous les chiffrements ».

Le tick de chiffrement est une requête HTTP distincte des POST de chunks. Le chiffrement ne doit pas s’exécuter de façon bloquante à l’intérieur de la requête qui finalise, sinon `n+1` ne peut pas partir.

### 3.1 Contre-pression disque

Le préflight actuel refuse un envoi si le pic de chiffrement **de ce fichier** ne tient pas sur le disque. Avec pipeline, le pic réel est :

```text
clair déjà reçu mais pas encore consommé par le chiffrement
+ temporaire de chiffré du job actif
+ clair en cours de réception du fichier suivant
```

Si le chiffrement est plus lent que l’envoi, la file de clairs grandit jusqu’à la somme du lot. Règle : avant d’ouvrir la session de `n+1`, le budget disque doit couvrir la formule ci-dessus. Sinon l’envoi **attend** (l’item reste `pending`, la barre ne recule pas). On ne lance pas la session pour la tuer ensuite.

Le quota compte le chiffré final, pas le `.part` (règle ENC). Le contrôle de quota du lot est la **somme** des tailles finales encore à produire, pas un contrôle isolé du fichier courant après que les précédents ont déjà pris le quota. Un refus au milieu du lot laisse les `SharedFile` déjà `done`, marque la suite en échec, et ne fait pas de rollback des fichiers livrés.

### 3.2 Navigateur

Une session chunk (XHR) plus un poll de tick suffisent pour la profondeur 1. Monter le parallélisme d’envoi pour « optimiser » se heurte au plafond de connexions et au fallback passerelle (`EPIC-UP-504` / `EPIC-UP-504b` : 502/504, réduction de chunk, nouvel `upload_id`). Ce n’est pas le modèle décrit ici.

## 4. Annulation

Un seul geste utilisateur : le bouton Annuler de la modale de lot, et la même action sur la ligne de lot dans le centre. Pas d’annulation item par item dans cette UI.

`POST` idempotent, par exemple `/files/operations/batch/{batchId}/cancel`, propriétaire contrôlé, CSRF aligné sur les uploads.

Ordre serveur, sous verrou du lot :

1. Si déjà terminal, renvoyer le snapshot tel quel.
2. Passer le lot en `cancelling` **avant** de parcourir les items. Tout `finalize` concurrent relit ce statut et **ne crée pas** de job `file_encrypt`.
3. Item `uploading` : `cancelActiveUploadForOwner` sur l’`uploadId` courant **et** sur l’id de fallback s’il existe encore.
4. Item `encrypting` : cancel chiffrement existant (cleanup du partiel, pas de `SharedFile`).
5. Item `pending` : phase `cancelled` dans le manifeste, sans session.
6. Item `done` : inchangé, fichier livré conservé.
7. Item `failed` avec clair retenu pour `EPIC-ENC-RETRY` : ce clair **n’est pas** une cible du cancel de lot. L’encrypt n’est plus « en cours ». Le détruire ici casse la fenêtre de 24 h sans que l’utilisateur ait demandé une purge.
8. Figer le manifeste (`u_i`, `e_i`, phase, chemins, tailles). `status = cancelled`, `finished_at`, même s’il existe des items `done`.
9. Réponse = la tâche OPS du lot. Le client upsert **cette** ligne et retire les enfants locaux.

Le client, en parallèle du POST : drapeau local, abort du XHR de chunk, arrêt du poll de tick. Le drapeau seul ne suffit pas : un refresh doit voir `cancelled` côté serveur, pas des jobs encore `running`.

Libellé d’historique : compteurs figés (`done` / `cancelled` / `failed`), pas la phrase « rien n’a été envoyé » si un item est `done`.

`POST /files/operations/purge` sur un lot `running` doit appeler la même séquence, pas seulement effacer la ligne.

## 5. Manifeste

Fichier de métadonnées, par owner, par `batchId`. Pas de binaire, pas de clé, pas d’objet `File` du navigateur. Après annulation ou fermeture d’onglet, les octets non finalisés n’existent plus : la relecture ne peut pas proposer de recommencer.

Champs minimaux d’un item :

| Champ | Usage |
|---|---|
| `clientKey` | Stable dans le lot. |
| `relativePath`, `displayName` | Liste. `relativePath` tel que l’envoi l’aurait utilisé. |
| `expectedBytes` | `S_i`. |
| `phase` | `pending`, `uploading`, `encrypting`, `done`, `failed`, `cancelled`. |
| `uploadId`, `encryptTaskId`, `fallbackUploadId` | Corrélation et cancel. Null si pas encore créés. |
| `uploadBytes`, `encryptBytes` | `u_i`, `e_i` au dernier tick, puis figés. |
| `errorKey` | Si `failed`. |

`GET /files/operations` ne transporte pas les milliers d’items. Il transporte le résumé (statut, label, `workDone`, `workTotal`, compteurs de phases, `finished_at`). Le détail est `GET /files/operations/batch/{batchId}` paginé. Le plafond produit actuel (`maxFilesBlock`, détail UI autour de 50 lignes) s’applique à l’affichage, pas à l’oubli des items dans le manifeste.

Écriture : le manifeste est mutable tant que le lot n’est pas terminal ; le passage terminal est un remplacement atomique (fichier temporaire + rename), comme les snapshots chunk. Ensuite il est immuable. Les snapshots `chunk_upload` restent immuables de leur côté : on ne les réécrit pas pour y coller le lot.

Création du lot **avant** le premier chunk, et avant le premier `upsert` affiché. Sinon un `GET /files/operations` réussi applique la règle G1 (toute ligne locale absente du JSON est supprimée) et le lot disparaît.

## 6. Centre et modales

### 6.1 En cours

Une ligne `upload_batch` / `running`. Pourcentage = formule §2. Réduire / reprendre rouvrent la modale de **progression** du lot (`hydrate` du `batchId`), avec la file et les deux phases. Pas la modale de composition (picker).

Badge du centre : cette ligne compte pour un, pas pour le nombre de fichiers.

Ack / toast : un drapeau `notified` sur le lot. Ne pas laisser chaque `file_encrypt` enfant poster son propre toast si la ligne produit est le lot (la politique L1 actuelle est encrypt-only et produirait un toast par fichier).

### 6.2 Historique

Une ligne terminale. Pas de bouton Reprendre sur `cancelled`. Pas de bouton Annuler. Action **Détails** → ouverture lecture seule, **pas** `FilesOperations.resume`.

`resume` sur un lot `cancelled` est un bug : il réutilise `#filesUploadModal`, le chrome Famille B (`data-ops-cancel`, Reduce) et `hydrate`, qui ne connaît pas le manifeste.

### 6.3 Modale de relecture

Modale distincte de `#filesUploadModal`. Fermeture seule (croix, bouton Fermer, Échap, backdrop). Pas Famille B `running` : pas Réduire, pas Annuler, pas Envoyer, pas Réessayer, pas lien de téléchargement.

Contenu, type liste cloud :

- en-tête : label, date `finished_at`, statut, octets `workDone/workTotal` figés, compteurs de phases ;
- lignes : chemin, taille, phase figée, détail envoi / chiffrement en octets ou en % de phase ;
- pagination ou repli au-delà du seuil d’affichage, sans retirer les lignes du manifeste.

Les items `done` peuvent être marqués livrés. Ce marquage n’est pas une action.

Un lot `done` peut utiliser la même modale. Ce document n’ajoute pas d’autre action dessus.

## 7. Ce que le client et le serveur se doivent

| Événement | Client | Serveur |
|---|---|---|
| Début de geste | Affiche le lot dès que le POST de création a répondu | Snapshot `running` + items `pending` |
| Tick chunk | Met à jour `u_i` local **et** envoie l’avancement retenu par la session | `received_bytes` déjà porté par la session chunk |
| Début chiffrement | Passe l’item en `encrypting`, démarre l’envoi suivant si le budget disque le permet | Job `file_encrypt` lié au `batchId` ; refuse si lot `cancelling` |
| Tick chiffrement | `e_i` depuis la réponse de tick | Meta de job existante |
| Annulation | Abort local + POST cancel | Séquence §4, manifeste figé |
| Refresh | Remplace l’état local par le GET | Liste = vérité de visibilité (G1), y compris le lot |

Le pourcentage n’est jamais un champ que l’un des deux « croit » sans les compteurs.
