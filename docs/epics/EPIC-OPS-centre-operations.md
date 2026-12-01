# EPIC OPS — Centre des opérations (chrome Famille B, 4b upload / chiffrement)

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-OPS |
| Statut | **Implémenté** — refonte E2–E5.8 (sections En cours / Historique, 4b, hors téléchargements listing) |
| Auteur | Stephane H. |
| Date | 2026-11-09 (révision documentaire E6 : 2026-11-27 ; chrome mobile US-19 : 2026-11-27) |
| Projet | StuWebStorage (Symfony 8.1 / PHP 8.4 / JS vanilla / Bootstrap 5) |
| Remplace / complète | L’ancien centre « encrypt seulement » est remplacé par le **Centre des opérations** unifié. `EPIC-ENC` décrit le job chiffrement ; OPS décrit l’**UI** et le **contrat liste**. |
| Lié à | `EPIC-ENC` (`file_encrypt`), `EPIC-ETA` (`transfer-eta.js`), `EPIC-DL100` (téléchargement **natif** listing, **hors** centre OPS), `EPIC-OPS-PURGE`, `EPIC-UP-BATCH` (ligne produit `upload_batch` livré), [`EPIC-OPS-LIVE`](./EPIC-OPS-LIVE-centre-multi-operations.md) (**proposé** : reprise fidèle multi-lots, barres live, plafond envois) |
| Règle | `.cursor/rules/operations-center.mdc` |
| Référence technique | `operation-center-audit/` (détail livraison E2–E5.8) |
| Index | [`docs/epics/README.md`](./README.md) |

---

## 0. Pourquoi cet épic existe

### 0.1 Matrice arbitrages → sections (E6)

| ID | Décision | Section(s) Epic |
|---|---|---|
| Q1 / T5 | Téléchargements **hors** centre ; launcher listing | §3.2, §7, **US-16** ; US-07 annulée |
| Q2 / Q4 | Actif / Historique ; clôture auto ; pas Masquer | §4.2, **US-14** |
| T1 / A1 / A2 | 4b : `chunk_upload` + `file_encrypt` ; A1 échec encrypt ≠ échec upload | §8, **US-17** ; EPIC-ENC §5 |
| T2 | Refresh conservé ; sync liste serveur (G1) | §5.4 |
| Q5 / T4 | Rétention 86400 s ; purge meta ; fichiers métier intacts | §5.3, **US-18** ; EPIC-OPS-PURGE |
| L1 | Ack HTTP **encrypt-only** | §5.2 |
| — | Chantier 100 Go / Apache | Hors périmètre — audit **08** |

Les opérations longues (envoi, chiffrement, extraction ZIP, préparation d’archive) doivent partager un **chrome modal** (Réduire, Reprendre, Annuler) et un **centre nav** pour les suivre sans perdre l’état.

**État livré (2026-11-27) :**

| Surface | Réduire | Reprendre live | Annuler | Dans le centre |
|---|---|---|---|---|
| Envoi chunks (`chunk_upload`) | Oui | Oui | `POST /files/upload/cancel` | Oui |
| Chiffrement (`file_encrypt`) | Oui | Oui | Cancel encrypt existant | Oui |
| Extraction ZIP | Oui | Oui | Cancel extract | Oui |
| Préparation archive | Oui | Oui | Cancel / fail prepare | Oui |
| Téléchargement listing | — | — | — | **Non** (launcher natif seul) |

**Décision produit validée (Q1, E2)** : les téléchargements **ne sont pas** des opérations du centre ; pas de modal OPS sur le listing. Voir **US-16** et `EPIC-DL100` pour le mécanisme HTTP inchangé.

---

## 1. Vision (une phrase)

> Chaque opération longue **du centre** se déroule dans la même famille de modales ; Réduire l’envoie dans le **Centre des opérations** (sections **En cours** / **Historique**) ; Reprendre rouvre la même modal sur le même `taskId` ; Annuler applique la sémantique **réelle** du type (§6).

---

## 2. Principes figés (non négociables)

### P1 — Deux familles de modales

**Famille A — Dialogue** : formulaires courts (créer dossier, renommer, supprimer, partager, etc.) — pas de Réduire, pas de centre.

**Famille B — Opération** : travail long, `taskId`, Réduire / Reprendre / Annuler, enregistrement `FilesOperations`.

### P2 — Dismiss ≠ cancel

Fermer / Esc / backdrop pendant `running` → mini-dialogue OPS (Réduire / Rester / Annuler). Jamais `window.confirm()`.

### P3 — Reprendre = modal pleine + hydrate

`FilesOperations.resume(taskId)` : `show(modalKey)` + `executor.hydrate(task)` avec état live.

### P4 — Registre et exécuteurs

Le centre ne connaît que le **contrat tâche** (§5). Chaque `type` a un exécuteur JS (`register`).

### P5 — Téléchargements listing : DL100 natif, hors OPS

**Inchangé** : `DownloadGrantService`, `/dl/*`, `FilesDownloadLauncher` sur le listing.

**Hors centre OPS** : pas de `download_file` / `download_archive` dans `GET /files/operations`, pas de `sessionStorage` OPS download, pas de modal téléchargement sur le listing. **US-07 (modal download) est annulée.**

Chantier gros volumes : [08-chantier-futur-transferts-100go.md](../../operation-center-audit/08-chantier-futur-transferts-100go.md) — **hors** cette mission.

### P6 — ETA via `transfer-eta.js` uniquement

Octets connus côté page (chunks, encrypt tick, extract, archive prepare) : `TransferEta`. Pas d’ETA inventée.

### P7 — Annuler = sémantique par type (§6)

Interdit : Annuler qui ne fait qu’un `hide()` pendant un job serveur.

### P8 — Historique sans masquage manuel

Les lignes **terminales** restent dans **Historique** jusqu’à TTL (§5.3). Pas de bouton « Masquer » pour retirer une entrée de l’historique.

### P9 — Séparation 4b upload / chiffrement (Q3)

Deux types **distincts** dans le centre : `chunk_upload` puis `file_encrypt` après finalize réussi. Voir **US-17**.

---

## 3. Périmètre

### 3.1 Types **inclus** dans le centre (livré)

| ID | Opération | `type` | Identifiant principal | Persistance |
|---|---|---|---|---|
| OP-UP-CHUNK | Envoi par chunks | `chunk_upload` | `upload_id` (32 hex) | Session active + snapshot terminal |
| OP-ENC | Chiffrement post-finalize | `file_encrypt` | `encrypt_task_id` / `taskId` job | `var/tasks/{owner}/` |
| OP-EXTRACT | Extraction ZIP | `zip_extract` | `taskId` job extract | meta extract |
| OP-ARCHIVE | Préparation archive | `archive_prepare` | token archive | table / tick archive |

**Lecture legacy** : `upload_encrypt` peut encore apparaître en API pour anciennes metas ; l’UI enregistre `chunk_upload` + `file_encrypt`. Pas de nouveau développement sur `upload_encrypt` monolithique.

### 3.2 **Exclus** du centre (livré)

| Opération | Comportement listing |
|---|---|
| Téléchargement fichier | `FilesDownloadLauncher` direct |
| Téléchargement archive prête | `startNativeDownload` après prepare |
| OP-DL-* (`download_file`, `download_archive`) | **Absents** du centre et du bus listing |

### 3.3 Chrome / navigation (livré)

- Bouton **Centre des opérations** après le brand Accueil (`ROLE_SHARE` / godview owner effectif).
- Panneau en **deux sections** : **En cours** (`pending`, `running`) et **Historique** (`done`, `failed`, `cancelled`).
- **Badge** = nombre d’opérations **En cours** uniquement.
- Mini-dialogue OPS unique ; reprise par `taskId`.
- i18n : fr, en, de, lt, no pour les types 4b et statuts historique.
- **Header mobile** (`navbar-expand-lg`, viewport sous 992 px) : barre à **3 colonnes stables** (logo + titre | centre OPS | burger) ; le panneau OPS et le menu burger se déplient **sous** la barre, même chrome `collapse` Bootstrap. Ouverture mutuellement exclusive. Desktop : panneau ancré sous le bouton (équivalent dropdown). Voir **§4.3** et **US-19**.

### 3.4 Exclu (hors épic / futur)

- Transformer actions Famille A en jobs centre.
- Recoder DL100 / serveur Range.
- Messenger / workers.
- Deep-link `?task=` (US-12 optionnel).
- Regroupement visuel forcé upload+encrypt en une ligne (A2 — hors E6, cosmétique optionnel).

### 3.5 Legacy download in-page

`download_progress_page` / `FilesDownloadManager` **ne sont pas** la voie listing (US-09). Le listing n’y navigue plus.

---

## 4. Chrome modal d’opération

Partial commun (upload phases running, extract running, archive prepare). **Pas** de chrome OPS modal pour téléchargement listing.

### 4.1 Règles chrome (Famille B)

| Élément | Règle |
|---|---|
| Titre | i18n par `type` (`files.ops.types.chunk_upload`, `file_encrypt`, etc.) |
| Réduire | Visible si `status === running` (ou équivalent actif) |
| ✕ / Esc / backdrop | Si actif → mini-dialogue OPS ; sinon fermeture normale |
| Barre % | Si octets JS connus ; sinon pas de fausse progression |
| ETA | `TransferEta` si `progressKnown` |
| Annuler | Si `cancelSupported` ; comportement §6 |

### 4.2 Centre des opérations (nav)

```
Centre des opérations
────────────────────────────────
  En cours
    film.mkv          Envoi        42%
    film.mkv          Chiffrement  18%
  Historique
    autre.zip         Terminée
    report.zip        Échouée
────────────────────────────────
[Purge globale]  (si éligible — EPIC-OPS-PURGE)
```

- Ligne **En cours** : Reprendre | Annuler (si supporté).
- Ligne **Historique** : libellés **Terminée** / **Échouée** / **Annulée** ; pas d’action Masquer.

### 4.3 Header mobile — barre + panneaux (US-19)

Sur viewport **sous `lg` (992 px)** (même seuil que `navbar-expand-lg`) :

```
┌──────────────────────────────────────────┐
│  [Logo + titre]   [OPS]         [☰]      │  ← barre toujours visible
├──────────────────────────────────────────┤
│  Panneau Centre des opérations           │  ← si déplié
├──────────────────────────────────────────┤
│  Panneau menu burger (liens nav)         │  ← si déplié
└──────────────────────────────────────────┘
```

| Règle | Comportement |
|---|---|
| Barre | 3 emplacements : brand à gauche (titre ellipsis), toggle OPS centré (icône + badge), burger à droite. Ne se réorganise pas à l’ouverture d’un panneau. |
| Panneau OPS | `collapse` Bootstrap, `flex-basis: 100%`, se déplie **juste sous** la barre (même animation que `#storageNavCollapse`). Masqué si fermé. |
| Panneau burger | Inchangé (`#storageNavCollapse`), **sous** le panneau OPS dans l’ordre DOM / `order` CSS. |
| Exclusion | L’ouverture de l’un **ferme** l’autre (évite d’empiler deux listes sur un petit écran). |
| Desktop ≥ `lg` | Le panneau OPS est positionné en overlay sous le bouton (carte ombrée) ; le burger est masqué ; les liens restent dans la barre. Clic extérieur / Échap ferme le panneau OPS. |

Fichiers : `templates/components/_storage_nav.html.twig`, `_operations_center_nav.html.twig`, `public/css/operations-center.css`, `public/js/files-operations-center.js`.

---

## 5. Contrat tâche (source de vérité)

Champs stables (camelCase côté JS public ; JSON API aligné) :

```json
{
  "taskId": "hex32-or-job-id",
  "type": "chunk_upload|file_encrypt|zip_extract|archive_prepare|upload_encrypt",
  "status": "pending|running|done|failed|cancelled",
  "label": "film.mkv",
  "phaseKey": "files.ops.phase.encrypt",
  "doneBytes": 0,
  "totalBytes": 0,
  "percent": 42,
  "progressKnown": true,
  "cancelSupported": true,
  "modalKey": "files_upload|files_extract_zip|files_archive",
  "errorKey": null,
  "notified": false,
  "ownerUserId": 1,
  "createdAt": 0,
  "updatedAt": 0,
  "finishedAt": null,
  "payload": {}
}
```

| Champ | Sens |
|---|---|
| `taskId` | Chunk : **`upload_id`** dès `createSession` ; encrypt : id job ; extract/archive : ids existants |
| `type` | `chunk_upload` / `file_encrypt` préférés ; `upload_encrypt` = legacy lecture |
| `payload.uploadId` / `encryptTaskId` | Corrélation 4b après finalize |
| `notified` | Toasts terminaux ; voir §5.2 ack |
| `handed_to_browser` | **Non utilisé** (pas de download centre) |

### 5.1 Persistance par type

| Type | Où vit l’état |
|---|---|
| `chunk_upload` | Session `var/chunk_upload/{owner}/` ; snapshot terminal `var/ops/chunk_upload/` |
| `file_encrypt` | `var/tasks/{owner}/*.json` |
| `zip_extract` | meta job extract |
| `archive_prepare` | entité / tick archive |
| `download_*` | **Non listé** |

### 5.2 API liste et acquittement (ack L1)

- **`GET /files/operations`** : fusion serveur (types ci-dessus) ; client merge local pour exécuteurs actifs.
- **`POST /files/operations/ack`** : persistance `notified` côté serveur pour jobs **encrypt** (ids `task_ids[]`).
- **Politique client L1 (livré E5.8)** : `postServerAck` n’est appelé que pour le type normalisé **`file_encrypt`** après toast `done` / `failed`. Les lignes **`chunk_upload`** terminal ne déclenchent **pas** cet ack HTTP ; `notified` peut être posé côté client pour éviter le re-toast.
- L’ack **ne retire pas** la ligne de l’historique (notify-only, pas `remove`).

### 5.3 Rétention historique

Métadonnées terminées : **86400 s après `finished_at`** (encrypt, extract snapshot, chunk snapshot, etc.).

**Rétention (2026-11-27 — purge applicative, remplace cron obligatoire E4/T4) :**

- **Visibilité centre :** expiration **côté serveur** sur `GET /files/operations` (**livré** CORR-OPS-PURGE-APP : filtre logique uniforme + purge owner opportuniste throttlée) — aucun cron **requis** pour masquer l’historique expiré après reconnexion/F5.
- **Purge physique :** opportuniste sur activité utilisateur (liste OPS, création session/job) ; progressive, sans balayage global à chaque requête.
- **CLI `app:operations:purge-expired` :** **maintenance facultative** (hygiène disque, comptes sans visite) — voir `operation-center-audit/POST-E6-revision-purge-applicative.md`.
- **Historique E4 :** lazy purge + proposition cron documentée en livrable E4 ; **le cron n’est plus un prérequis produit.**

Les fichiers métier (`SharedFile`) livrés **ne sont pas** supprimés par la purge OPS. Voir **US-18** et `EPIC-OPS-PURGE`.

### 5.4 Synchronisation client (T2, G1)

| Événement | Comportement attendu |
|---|---|
| `upsert` local (bus + centre) | Merge par `taskId` ; reclassement actif ↔ historique au prochain `render` |
| Ouverture dropdown | `GET /files/operations` puis merge |
| Refresh réussi (`status === 'ok'`) | Toute ligne locale dont le `taskId` est **absent** du JSON serveur est retirée (centre + bus) — **G1** |
| Polling | Pas d’intervalle dédié ajouté ; pattern **T2** conservé |

**Invariant** : la liste serveur est la source de vérité pour la **visibilité** au centre après refresh ; les exécuteurs locaux peuvent rester actifs dans l’onglet tant que le job existe côté serveur.

---

## 6. Sémantique Annuler (matrice livrée)

| `type` | Pendant actif | Terminal |
|---|---|---|
| `chunk_upload` | `POST /files/upload/cancel` (`upload_id`) → session annulée / idempotent si déjà terminal | Pas d’annuler « métier » sur `done` |
| `file_encrypt` | `POST` cancel encrypt (CSRF existant) + cleanup partiel | Bouton absent |
| `zip_extract` | cancel extract + rollback règles extract | Absent |
| `archive_prepare` | cancel / fail prepare selon API archive | Absent |
| `upload_encrypt` (legacy) | Traité comme encrypt ou lecture seule selon meta | Non réouvert |

**Annuler encrypt** pendant qu’un upload est encore actif : règles E5.8 — cancel chunk distinct du cancel encrypt.

Tests : **US-08** ; `ChunkUploadCancelContractTest`, contrats encrypt/extract existants.

---

## 7. Téléchargements hors centre (US-16 — remplace l’ancienne US-07 modal)

### 7.1 Parcours listing (livré E2)

1. Clic télécharger fichier ou archive `ready`.
2. **Pas** d’ouverture de modal OPS téléchargement.
3. `FilesDownloadLauncher` (grant + `/dl/*` natif).
4. Aucune ligne dans le centre ; aucun enregistrement `FilesOperations` pour download.

### 7.2 Archive (deux phases, une seule au centre)

1. Sélection → `archive_prepare` dans le centre (barre ticks).
2. Quand `ready` → téléchargement **direct** launcher, **sans** seconde opération centre `download_archive`.

### 7.3 Références

- Mécanisme serveur : **`EPIC-DL100`** (non modifié par la refonte OPS).
- Limites / chantier 100 Go : document **08** dans `operation-center-audit/`.

### 7.4 US-07 — **Annulée**

L’exigence « modal téléchargement réductible dans le centre » est **abrogée** par arbitrage Q1 (E2). Les critères historiques US-07 ne s’appliquent plus ; seule **US-16** fait foi.

---

## 8. Harmonisation 4b upload / chiffrement (US-17)

### 8.1 `chunk_upload`

- Ops id = **`upload_id`** dès création de session (plus de `upload-local-*` côté centre).
- Progression octets chunks ; finalize → snapshot terminal + orchestration encrypt.
- Reduce : XHR continuent dans l’onglet ; kill navigateur = fin envoi côté client.

### 8.2 `file_encrypt`

- Créé **uniquement** si finalize chunk OK.
- Si upload `failed` / `cancelled` : **pas** de job encrypt (critère V6).
- Même chrome modal upload (phase chiffrement) ; ligne centre distincte possible selon timing.
- Échec sans réupload : **EPIC-ENC-RETRY**. Le bouton de cette ligne est **Réessayer**, pas Reprendre.

### 8.3 Legacy `upload_encrypt`

- Lecture liste / compat ; pas d’objectif produit de recréer des jobs monolithiques.

### 8.4 Suite surface produit — EPIC-UP-BATCH

US-17 décrit les moteurs livrés. Le geste utilisateur « Envoyer / déposer plusieurs fichiers = une opération » n’est **pas** livré ici.

Spécification : [EPIC-UP-BATCH](./EPIC-UP-BATCH-envoi-groupe.md), contrat [`docs/upload/`](../upload/README.md). Tant que UP-BATCH n’est pas implémenté, le centre continue d’afficher `chunk_upload` et `file_encrypt`. Ne pas lire US-17 comme l’interdiction d’un parent `upload_batch`.

---

## 9. Stories

### US-01 — Chrome Famille B

**Statut : livré.** Chrome + mini-dialogue OPS + partials.

### US-02 — Centre nav

**Statut : livré (US-14).** Placement nav, `files-operations-center.js`, `GET /files/operations`, sections En cours / Historique, badge actif seul.

### US-03 — Bus JS

**Statut : livré.** `FilesOperations.register`, resume/hydrate, pas de `download_*` au bus listing.

### US-04 — Upload/encrypt monolithique

**Statut : supplantée par US-17.** Ne plus planifier sur `upload_encrypt` unique.

### US-05 / US-06 — Extract / Archive

**Statut : livré** (chrome OPS, reduce/resume/cancel).

### US-07 — Modal download listing

**Statut : annulée.** Remplacée par **US-16**.

### US-08 — Matrice Annuler

**Statut : livré** (+ cancel chunk E5.8).

### US-09 — Legacy download page

**Statut : livré** pour le listing (pas de voie manager).

### US-10 — i18n / a11y

**Statut : livré** pour types 4b et statuts historique (5 locales). Finitions i18n V6/V7 : voir §9.1.

### US-11 / US-12 — Landing / deep-link

**Optionnel** hors clôture mission centre.

### US-13 — Règle Cursor

**Statut : livré** — `.cursor/rules/operations-center.mdc` aligné E6.

### US-14 — Sections En cours / Historique (Q2, Q4)

**Règle métier :** la clôture métier (état terminal) alimente automatiquement l’**Historique** ; il n’existe **aucune** action utilisateur « Masquer » pour retirer une ligne terminée.

**Critères (validés) :**

- [x] Aucun bouton Masquer pour clôturer l’historique.
- [x] Transition automatique vers Historique sur `done`, `failed`, `cancelled`.
- [x] Badge = En cours uniquement.
- [x] Statuts historique visuellement distincts (Terminée, Échouée, Annulée).
- [x] Après `refresh` OK, alignement liste locale sur le serveur (**G1**, §5.4).

### US-19 — Centre des opérations mobile (panneau sous le header)

**Statut : livré.** Le centre n’utilise plus un dropdown Popper sur mobile : il partage le chrome `collapse` du menu burger.

**Critères :**

- [x] Barre header mobile à 3 colonnes stables (logo, OPS, burger) pendant l’ouverture des panneaux.
- [x] Clic sur le centre OPS → panneau dédié sous la barre, même animation que le burger.
- [x] Ordre vertical : barre → panneau OPS → panneau burger.
- [x] Ouverture d’un panneau ferme l’autre.
- [x] Zones cliquables (logo, OPS, burger) non recouvertes ; titre tronqué par ellipsis plutôt que par chevauchement.
- [x] Desktop ≥ `lg` : overlay ancré sous le bouton, liens nav inchangés.

### US-16 — Téléchargements hors centre (Q1)

**Critères (validés) :**

- [x] Pas de modal OPS listing ; launcher seul.
- [x] Aucune entrée centre ; pas de `sessionStorage` OPS download.
- [x] EPIC-DL100 / Apache inchangés dans cette mission.

### US-17 — Séparation chunk_upload / file_encrypt (4b)

**Règle métier (T1 / A1) :** une session d’envoi = **une** opération `chunk_upload` (jamais une ligne par fragment réseau). Le chiffrement post-finalize = **une** opération `file_encrypt`. Si `finalize` OK puis encrypt échoue, le snapshot upload reste **`done`** ; l’échec est porté par **`file_encrypt`** uniquement.

**Dépendances :**

| État upload (snapshot / session) | `file_encrypt` |
|---|---|
| `running` / `pending` | Masqué en liste (dedup A1) tant que chunk actif ou terminal non `done` |
| `failed` / `cancelled` | **Interdit** — pas de création job (orchestration + snapshot) |
| `done` | Job autorisé ; deux lignes possibles en centre (A2 : pas de fusion forcée) |

**Critères (validés) :**

- [x] Types distincts persistés et listés.
- [x] Identifiants et progressions indépendants (`upload_id` / `encryptTaskId`).
- [x] Encrypt non démarré si upload non abouti.
- [x] Finalize orchestré (E5.6) ; snapshots terminaux.

### US-18 — Historique TTL (Q5)

**Critères (validés) :**

- [x] 86400 s après `finished_at` documenté et implémenté.
- [x] Purge meta ne supprime pas `SharedFile` succès.
- [x] Tests : `OpsExpiredPurgeTest`, `OperationsExpiredPurgeContractTest`.

### 9.1 Finition i18n / UX (clôture E6)

| ID | Description | État E6 |
|---|---|---|
| **V2** | Toast terminal `cancelled` (centre) non émis — badge Historique suffit | **Accepté** — pas d’arbitrage produit pour toast homogène |
| **V3** | `notified: true` extract/archive → pas de re-toast au `refresh` | **Documenté** — comportement anti-spam |
| **V4 (archive)** | Annulation prepare archive mappée OPS en `failed` (pas `cancelled`) | **Accepté** — hors correctif mission ; distinct chunk `cancelled` |
| **V6** | Texte `purge_all_confirm_body` mentionnait les téléchargements navigateur | **Corrigé** — libellé centré sur opérations centre / historique `done` |
| **V7** | Clé orpheline `files.ops.hide` (ancien « Masquer ») | **Corrigé** — clé retirée des 5 locales |
| **L1** | `POST …/ack` réservé à `file_encrypt` | **Documenté** — EPIC §13 + rule ; extension multi-type = épic distinct |
| **R1** | Cron CLI `purge-expired` facultatif ; lazy purge owner | **Documenté** — POST-E6-revision-purge-applicative |

---

## 10. Parcours de validation (alignés 07 §8)

| # | Scénario | Attendu |
|---|---|---|
| S1 | Clic télécharger listing | Launcher natif ; **centre vide** (V1) |
| S2 | Upload + encrypt terminés | Badge 0 ; lignes **Historique** (une ou deux selon timing) ; pas Masquer (V2) |
| S3 | Encrypt `failed` | Historique **Échouée** ; jamais En cours (V3) |
| S4 | Upload `cancelled` | Badge / libellé **Annulée** distinct de `failed` (V4) |
| S5 | +24 h après `finished_at` encrypt | Absent de `GET /files/operations` ; fichier stocké intact (V5) |
| S6 | Upload failed avant finalize | Pas de `file_encrypt` créé (V6) |
| S7 | Gros fichier listing download | Pas de régression OPS ; chantier 100 Go = **08** (V7) |
| S8 | Contrats PHPUnit campagne OPS | Verts (V8) |
| S9 | ✕ pendant chiffrement | Mini-dialogue OPS ; Annuler cleanup |
| S10 | Extract reduce / resume | Pas de `window.confirm` |
| S11 | Purge globale | Non-`done` en cours ; `done` historique préservé |
| S12 | F5 pendant encrypt | Réhydratation serveur + centre |
| S13 | Ack après encrypt terminal | Toast + `POST …/ack` **encrypt only** ; ligne reste en Historique |
| S14 | Locales 4b | Types `chunk_upload` / `file_encrypt` présents fr–no |
| S15 | Header mobile OPS | Barre 3 colonnes ; panneau `collapse` sous la barre ; exclusion burger (US-19) |

---

## 11. Ordre d’implémentation (historique et clôture)

**Implémentation code (terminée)** : E2 retrait downloads → E3 sections → E4 TTL → E5 4b → E5.8 cancel / ack L1.

**Clôture documentaire E6** : cet épic réécrit pour refléter le code ; aucune nouvelle phase fonctionnelle OPS sans épic distinct.

**Interdit (toujours)** : réactiver `FilesDownloadManager` sur le listing ; réintroduire US-07 modal download au centre.

---

## 12. Risques et décisions tranchées

| Risque | Décision livrée |
|---|---|
| Double ligne upload + encrypt | Deux types 4b acceptés (A2 regroupement hors scope) |
| Kill onglet pendant chunks | Envoi client arrêté ; encrypt serveur déjà lancé continue |
| Poll avec modal fermée | Tick / refresh continue dans l’onglet |
| Concurrence finalize parallèle | Documenté E5.6 — non réouvert en E6 |
| Permissions `var/` | EPIC-PERM / runtime user |

---

## 13. Définition de « terminé » (état actuel)

Le centre OPS refonte est **fait** lorsque (état **atteint**) :

1. Les types **§3.1** (sans download) apparaissent au centre quand ils sont actifs ou en historique TTL.
2. Les modales Famille B partagent le chrome (Réduire / ✕ / Annuler).
3. Reprendre hydrate l’état live par type.
4. Annuler respecte §6 (dont cancel chunk HTTP).
5. **Aucun** téléchargement listing via modal OPS ; launcher seul (US-16).
6. Aucun `window.confirm` sur dismiss opération.
7. `/dl/*` + grant + Range **inchangés** (EPIC-DL100).
8. Historique **sans** masquage manuel ; ack **notify-only** avec **HTTP ack réservé à `file_encrypt`** (L1).
9. Documentation épic alignée code (E6).

Ce n’est **pas** un critère de « terminé » de n’avoir qu’une doc à jour sans les comportements ci-dessus — les preuves sont les livrables E2–E5.8 et les contrats PHPUnit OPS.