# EPIC OPS-PURGE — Tout arrêter et tout supprimer (centre des opérations)

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-OPS-PURGE |
| Statut | **Implémenté** — aligné E4 (TTL 24 h) + types 4b (E5) |
| Auteur | Stephane H. |
| Date | 2026-11-09 (révision E6 : 2026-11-27) |
| Projet | StuWebStorage |
| Dépend de | `EPIC-OPS` (centre, cancel par type, sections En cours / Historique) |
| Hors scope | Changer DL100 ; téléchargements au centre ; Messenger |

---

## 0. Pourquoi

Le centre peut accumuler des opérations **non terminées avec succès** (zombies `running`, `failed` encore actifs côté purge, sessions chunk bloquées). L’action **« Tout arrêter et tout supprimer »** nettoie d’un geste les lignes **éligibles** sans toucher l’**historique `done`**.

**Hors périmètre depuis E2** : plus de lignes `download_*` / `handed_to_browser` — la purge ne gère **pas** de registre download client OPS.

---

## 1. Vision (une phrase)

> Un bouton en bas du dropdown centre **annule et retire** tout ce qui n’est pas un succès `done` encore en **En cours** (ou zombie), en déléguant aux services existants par type 4b.

---

## 2. Principes figés

### P1 — Cibles purge globale (action utilisateur)

| `status` | Zone UI | Action `POST /files/operations/purge` |
|---|---|---|
| `pending` / `running` | En cours | Cancel **réel** + cleanup selon type |
| `failed` / `cancelled` | En cours ou zombie | Retrait / cleanup meta si encore listé comme purge-eligible |
| `done` | Historique | **Non ciblé** |
| `download_*` | N/A | **Absent** du centre |

La purge globale **ne vide pas** l’historique consultable des terminaux `done`/`failed`/`cancelled` déjà classés historique — elle cible les tâches **non clôturées avec succès** encore considérées comme à nettoyer (alignement E3 / EPIC-OPS).

### P2 — Confirm obligatoire

Dialogue dédié ; pas de `window.confirm()`.

### P3 — Endpoint agrégé

`POST /files/operations/purge` (CSRF) pour l’owner effectif ; `OperationsPurgeService` délègue à :

- `ChunkedUploadService` / sessions **`chunk_upload`** actives,
- `UploadEncryptJobService` (**`file_encrypt`** / legacy encrypt),
- `ZipExtractService`,
- préparation archive selon API existante.

**Client** : stop polls locaux, fermeture modales liées, `refresh()` centre — **sans** branche `download_*`.

### P4 — Rétention automatique 24 h (E4 + révision applicative post-E6)

**Distinct** de la purge globale utilisateur :

| Mécanisme | Rôle |
|---|---|
| `OpsRetention::TERMINAL_SECONDS` (= 86400) | Métadonnées **terminales** après `finished_at` |
| **Expiration logique (cible)** | Masquer les terminaux expirés dans `GET /files/operations` même si unlink échoue |
| **Purge physique opportuniste** | Sur activité utilisateur (`listForOwner`, création session/job) — owner, throttlée |
| `app:operations:purge-expired` | **CLI facultative** — purge cross-owners (maintenance), **pas** requise pour l’UI |
| Lazy purge (livré E4) | Déjà sur chemins liste/création ; à centraliser (chantier CORR-OPS-PURGE-APP) |

Sans visite longue : métadonnées peuvent rester sur disque jusqu’à la prochaine activité ou une commande CLI — **compromis** documenté.

### P5 — UI

Bouton bas de menu ; visible si `purgeEligibleCount() >= 1`.

### P6 — Idempotence et droits

Retry safe ; même auth que `GET /files/operations`.

### P7 — Lot d’envoi (non livré)

Quand [EPIC-UP-BATCH](./EPIC-UP-BATCH-envoi-groupe.md) sera implémenté, un lot `upload_batch` encore `running` ciblé par `POST /files/operations/purge` devra suivre la séquence d’annulation de lot ([`docs/upload/02-modele-cible.md` §4](../upload/02-modele-cible.md), US-06 / US-10). Retirer seulement la ligne parent laisserait des sessions et des jobs enfants actifs. Ce comportement n’existe pas dans le code actuel.

---

## 3. Périmètre

### Inclus (livré)

- Bouton + confirm i18n.
- `POST /files/operations/purge`.
- Purge serveur par type (dont chunk session + encrypt + extract + archive).
- Orchestration client polls / modales.
- Contrats PHPUnit.

### Exclu

- Purger les `done` réussis de l’historique TTL.
- Abort téléchargement navigateur (pas de download centre).
- Cron système OPS (la purge globale utilisateur reste **à la demande** ; expiration TTL = **applicative** + CLI optionnelle).

---

## 4. Stories — état livré

### US-01 — API purge

- Route `files_operations_purge`, JSON `{ status, purged, tasks }`.
- Pour **`file_encrypt` / legacy `upload_encrypt` running** : même cleanup que cancel unitaire.
- Pour **`chunk_upload`** session active : cancel session via service chunk.
- `done` intacts.

### US-02 — Services

`OperationsPurgeService` + délégations ; reuse cancel paths (pas de duplication monolithique controller).

### US-03 — UI centre

Footer `data-ops-purge-all`, confirm i18n.

**Texte de confirmation (V6, clôturé E6)** : le libellé `purge_all_confirm_body` décrit uniquement les **opérations du centre** (actives / zombies) et précise que l’**historique terminé (`done`)** n’est pas retiré par cette action. **Aucune** mention des téléchargements navigateur (hors centre depuis E2).

### US-04 — Client

`purgeAll()` : POST, abort locaux, refresh — sans sessionStorage download OPS.

### US-05 / US-06 — i18n + contrats

Vert pour wiring ; règle Cursor : purge = non-done eligible ; **pas** de download centre.

### US-02b — Sessions chunk orphelines

Recommandation technique : garbage-collect `.part` via `ChunkedUploadService` lors des purges owner — **déjà partiellement** couvert par lazy purge E4/E5 ; pas de nouvelle exigence E6.

---

## 5. Ordre de livraison (réalisé)

Services → route → UI → client → contrats → purge applicative (E4 lazy ; révision post-E6).

---

## 6. Definition of Done

- [x] Bouton + confirm
- [x] `POST /files/operations/purge` multi-types 4b
- [x] Polls / modales nettoyés (sans download OPS)
- [x] `done` historique préservé
- [x] TTL 24 h documenté (E4)
- [x] Purge applicative sans cron obligatoire (**CORR-OPS-PURGE-APP clôturé** — VALIDÉ AVEC RÉSERVES ; voir `operation-center-audit/CORR-OPS-PURGE-APP-closure.md`)
- [x] Contrats verts

---

## 7. Hors épic / suivi

- Pagination purge massive (v1.1).
- Configuration crontab prod = **optionnelle** (maintenance CLI) — voir `POST-E6-revision-purge-applicative.md` ; **non obligatoire** pour expiration ni visibilité OPS (CORR-OPS-PURGE-APP livré).
- **Réserves post-clôture CORR-OPS-PURGE-APP** (non bloquantes) : R1 concurrence multi-workers, R2 performance / purges lazy redondantes, R3 intégration & recette navigateur — détail [`CORR-OPS-PURGE-APP-closure.md`](../../operation-center-audit/CORR-OPS-PURGE-APP-closure.md).
- **Backlog optionnel** (non démarré) : OPT-1, OPT-2, REC-07.10 — même référence clôture.