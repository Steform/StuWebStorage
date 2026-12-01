# EPIC TXT-CREATE — Créer un fichier texte vide depuis le menu Action

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-TXT-CREATE |
| Statut | **Proposé** |
| Auteur | Stephane H. |
| Date | 2026-11-30 |
| Projet | StuWebStorage (Symfony 8.1 / PHP 8.4 / JS vanilla) |
| Famille UI | **Famille A** — dialogue modal (pas de centre OPS, pas de `file_encrypt` asynchrone pour un corps vide) |
| S’appuie sur | Éditeur texte existant (`text-file-editor.js`, `POST /files/{id}/content`), chiffrement CVF2 (`FileEncryptionService::encryptPlainFileToV2Storage`), création dossier (`create-folder`, modale `filesCreateFolderModal`) |
| Lié à | `EPIC-ENC` (stockage v2 uniquement ; pas de job tick pour 0 octet), `EPIC-PERM` (`var/shared/{owner}`), `EPIC-OPS` § Famille A |
| Règles Cursor | `.cursor/rules/operations-center.mdc` (Famille A), `.cursor/rules/crypto-progress-eta.mdc` (quota = chiffré final uniquement) |
| Index | [`docs/epics/README.md`](./README.md) |

---

## 0. Pourquoi

Aujourd’hui, obtenir un nouveau `.txt` dans l’arborescence impose **Envoyer** (upload) ou copier un fichier existant. L’éditeur intégré ne s’applique qu’aux fichiers **déjà** présents (`files.action.edit_text`).

Le menu **Action** expose déjà **Créer un dossier** sans sélection. Le même geste pour un **fichier texte vide** (nom saisi, validation, apparition dans le dossier courant) complète le parcours « noter / brouillon » sans transfert réseau inutile.

---

## 1. Vision

> Depuis le menu Action (périmètre **Possédés**, comme créer un dossier), l’utilisateur ouvre une modale, saisit le nom du fichier (extension **`.txt`**), valide. Le serveur crée un `SharedFile` **privé** dans le **dossier courant** du listing, contenu initial **vide**, stockage **chiffré CVF2** comme le reste. Le listing se met à jour ; l’utilisateur peut ouvrir l’éditeur texte depuis la ligne créée.

---

## 2. Principes figés

### P1 — Famille A uniquement

Pas d’enregistrement `FilesOperations`, pas de modale Famille B, pas de job `file_encrypt` pour un corps vide de 0 octet : chiffrement **synchrone** sur la requête POST (même famille que l’upload simple court dans `FilesController`).

### P2 — Extension `.txt` seule (v1)

Le nom affiché côté listing est le nom saisi par l’utilisateur. S’il omet l’extension, le client ou le serveur normalise en ajoutant `.txt` (une seule règle figée en implémentation, documentée dans US-02). Pas de création `.md` / `.json` via ce geste en v1 (l’éditeur existant couvre d’autres extensions **après** upload).

### P3 — Dossier courant et listing retain

`parent_folder_id` + champs `_listing_retain` identiques à **créer un dossier** : le fichier est créé là où l’utilisateur navigue. Redirection / flash via `redirectToFilesIndexMerged` pour conserver filtre, tri, scope.

### P4 — Mêmes garde-fous de nom que dossier / upload

- `Folder::normalizeName` sur le nom **sans** extension pour l’unicité, ou politique alignée sur `findConflictingOwnedFileByNormalizedName` (conflit fichier ou dossier frère au même niveau).
- Longueur max cohérente avec rename (190 caractères sur le nom affiché).
- Nom vide → 422 + flash.

### P5 — Chiffrement et quota

- Corps initial : chaîne UTF-8 vide (`""`), `byte_size = 0` après chiffrement du clair vide.
- Quota : `UserStorageQuotaService::assertOwnerCanStoreBytes` sur la taille **chiffrée** finale (petit volume ; même règle produit que le reste).
- Stockage : `var/shared/{ownerId}/{random}.dat`, empreintes via `SharedFile::applyContentFingerprints`.

### P6 — Visibilité et ACL

Fichier **private** par défaut (`new SharedFile(..., 'private', ...)`), owner = acteur ou cible admin godview (`resolveUploadOrFolderTargetOwnerId`). `ROLE_SHARE_SEND` requis. Pas d’entrée dans le menu si l’utilisateur n’a pas Envoyer (même garde Twig que le dropdown Action).

### P7 — Pas de contenu dans la modale de création

La modale ne contient que le **nom** (et le bloc admin propriétaire cible si godview). La saisie du texte reste dans l’éditeur existant après création (US-04 option ouverte).

### P8 — Annuler / fermer

Fermer la modale sans valider = aucun effet serveur. Pas de `window.confirm` sur ce dialogue.

---

## 3. Périmètre

| Inclus | Exclu |
|---|---|
| Entrée menu Action global `create-text-file` (scope owned) | Création depuis le menu ligne fichier / dossier |
| Modale nom + POST création | Saisie du contenu initial dans la modale |
| Fichier `.txt` vide chiffré | Autres extensions via ce geste |
| Parité admin godview (propriétaire cible) avec create-folder | Création en scope **Partagés pour moi** |
| i18n FR/EN (clés `files.action.create_text_file`, modale dédiée) | Modèle asynchrone `file_encrypt` pour 0 octet |
| Contrats PHPUnit (Twig, JS, contrôleur) | Import depuis modèle / duplication cloud |

---

## 4. Conception cible

### 4.1 UI

```
Menu Action (toolbar)
  └─ « Créer un fichier texte »  [data-files-action-global="create-text-file"]
        └─ Modale #filesCreateTextFileModal
              ├─ CSRF + parent_folder_id + listing retain
              ├─ (admin) bloc target_owner identique create-folder
              ├─ champ file_name (required, maxlength 190)
              └─ Valider → POST files_text_file_create
```

Comportement JS : même branche que `create-folder` dans `files-space.js` (`GlobalCreateTextFileActionJsTest`).

### 4.2 API

| Route | Méthode | Rôle |
|---|---|---|
| `files_text_file_create` | `POST` | CSRF dédié ; résolution owner + dossier parent ; validation nom ; service création ; flash + redirect listing |

Réponse succès : redirect avec flash `files.flash.text_file_created` (clé à créer). Réponse erreur : flash existantes (`csrf_invalid`, conflit nom, quota, `storage_failed`).

Alternative JSON (hors v1) : non requise ; rester aligné create-folder (form POST classique).

### 4.3 Service (cible)

`SharedFileTextCreateService` (nom figé en implémentation) :

1. Valider extension / nom.
2. Vérifier conflits et quota.
3. Écrire clair temporaire vide → `encryptPlainFileToV2Storage` → `rename` vers chemin final.
4. Instancier `SharedFile`, `persist`, retourner l’entité.

Réutiliser les motifs de `SharedFileContentUpdateService` pour quota et chiffrement, sans dupliquer la logique d’édition.

### 4.4 Après création (produit)

- Succès : fichier visible dans le listing au prochain rendu.
- **US-04** : option produit recommandée — paramètre query `open_text_edit={id}` ou événement JS unique pour ouvrir `text-file-editor` sur le nouveau fichier (évite un second geste).

---

## 5. Stories

Ordre d’implémentation recommandé.

| Ordre | Story | Bloque |
|---|---|---|
| 1 | **US-01** — Menu Action + modale | US-02 |
| 2 | **US-02** — Route POST + service chiffré | US-03, US-04 |
| 3 | **US-03** — Conflits, quota, admin godview | US-05 |
| 4 | **US-04** — Post-création (listing + éditeur) | US-05 |
| 5 | **US-05** — Contrats automatiques | — |

### US-01 — Entrée menu Action et modale Famille A

- [ ] `templates/files/index.html.twig` : item dropdown `data-files-action-global="create-text-file"` sous create-folder, `data-files-action-scope="owned"`.
- [ ] Modale `#filesCreateTextFileModal` : formulaire `POST` vers `files_text_file_create`, CSRF, `parent_folder_id`, `_listing_retain`, champ `file_name`.
- [ ] Bloc admin `target_owner` : copie comportement `filesCreateFolderModal` (datalist, submit désactivé si requis).
- [ ] i18n : libellés menu, titre modale, label champ, boutons, messages flash référencés.
- [ ] `public/js/files-space.js` : ouverture modale sur clic global action (sans exiger de sélection).
- [ ] Contrats : `SelectionAndGlobalActionTest` (ou fichier dédié) + `GlobalCreateTextFileActionJsTest`.

### US-02 — Création serveur fichier `.txt` vide chiffré

- [ ] Constante CSRF `files_text_file_create` dans `FilesController`.
- [ ] Action `createTextFile` : `ROLE_SHARE_SEND`, validation CSRF, `resolveUploadOrFolderTargetOwnerId`, dossier parent.
- [ ] Normalisation nom + extension `.txt` (règle unique documentée en commentaire service).
- [ ] `SharedFileTextCreateService::createEmptyTxt(...)` : quota, chiffrement v2, `persist` + `flush`.
- [ ] Fichier **private**, token public aléatoire, dossier courant `setFolder`.
- [ ] Unit test service : création 0 octet, empreintes, extension refusée si politique l’exige.

### US-03 — Unicité, erreurs et parité create-folder

- [ ] Conflit fichier ou dossier au même niveau → flash warning / 409 logique redirect (aligné create-folder / upload).
- [ ] `parent_folder_id` invalide → `files.folder.flash.parent_invalid` ou clé dédiée cohérente.
- [ ] Quota dépassé → `files.flash.quota_exceeded` (ou clé quota existante).
- [ ] Échec mkdir / encrypt → `files.flash.storage_failed`, pas de `SharedFile` orphelin.
- [ ] Admin godview : création pour `target_owner_user_id` valide uniquement.

### US-04 — Expérience après validation

- [ ] Redirect listing avec paramètres retain (même helper que create-folder).
- [ ] Flash succès avec nom du fichier.
- [ ] (Recommandé) Ouverture automatique de l’éditeur texte sur le `id` créé, ou focus clair « Éditer le texte » sur la nouvelle ligne.
- [ ] Pas d’enregistrement centre OPS ; pas de toast Famille B.

### US-05 — Contrats et non-régression

- [ ] `TextFileCreateActionContractTest` : route, CSRF, appels conflit / normalize.
- [ ] `TextFileCreateModalTemplateContractTest` : include modale, ids, CSRF dans index.
- [ ] Vérifier que `SharedFileContentUpdateService::EDITABLE_TEXT_EXTENSIONS` inclut `txt` (déjà le cas) pour l’édition post-création.
- [ ] README produit (section édition navigateur) : mention création vide via Action.

---

## 6. Matrice scénarios

| Scénario | Attendu |
|---|---|
| Action sans sélection, dossier courant racine | Modale → nom `notes.txt` → fichier à la racine possédée |
| Nom `notes` sans extension | Fichier listing `notes.txt` |
| Nom déjà pris (fichier ou dossier) | Flash conflit, pas d’écriture disque |
| Godview sans propriétaire cible | Submit désactivé / flash erreur |
| Quota plein | Flash quota, pas de `.dat` |
| Valider puis éditer | Éditeur ouvre, sauvegarde POST `/files/{id}/content` inchangée |
| Utilisateur sans `ROLE_SHARE_SEND` | Pas de menu Action / pas de route |

---

## 7. Hors scope (épics futurs)

- Création `.md` / `.json` depuis le même menu (sélecteur d’extension).
- Création avec contenu initial dans la modale (gros texte → plutôt éditeur).
- API JSON pour SPA sans reload.
- Dupliquer un fichier texte existant (action ligne).

---

## 8. Dépendances techniques (référence code livré)

| Composant | Rôle |
|---|---|
| `FilesController::createFolder` | Modèle redirect, CSRF, parent, conflits |
| `FilesController` upload simple (~L1435) | Chiffrement synchrone `encryptPlainFileToV2Storage` |
| `SharedFileContentUpdateService` | Quota, extensions éditables, re-chiffrement (édition ultérieure) |
| `text-file-editor.js` | Édition après création |

---

## 9. Definition of Done (épic)

- [ ] Les cinq stories cochées.
- [ ] Entrée **TXT-CREATE** dans [`docs/epics/README.md`](./README.md).
- [ ] Aucune régression contrats Famille B / upload batch.
- [ ] Manuel : créer `test.txt` vide, prévisualiser, éditer, sauver → taille et chiffrement cohérents.