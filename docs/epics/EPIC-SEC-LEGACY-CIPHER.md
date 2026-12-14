# EPIC SEC-LEGACY-CIPHER — Retrait des formats CVF2 et v1

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-SEC-LEGACY-CIPHER |
| Statut | **Proposé** |
| Auteur | Stephane H. |
| Date | 2026-12-10 |
| Projet | StuWebStorage (Symfony 8.1.0, PHP ≥ 8.4) |
| Checklist | [`docs/todo.md`](../todo.md) point 14 |
| S’appuie sur | [EPIC-SEC-GCM](./EPIC-SEC-GCM-fichiers.md), [EPIC-SEC-ZK](./EPIC-SEC-ZK.md), `FileEncryptionService`, `V2SegmentIndexService`, `EncryptedRangeReader` |
| Stories | [`STORY-SEC-LEGACY-001`](../stories/STORY-SEC-LEGACY-001.md) à [`004`](../stories/STORY-SEC-LEGACY-004.md) |
| Index | [`docs/epics/README.md`](./README.md) |

Ce chantier **supprime** les fichiers encore en ancien chiffrement et **retire** le code qui les lit. C’est voulu : en production, les données concernées disparaissent. Il ne s’agit pas d’une migration vers CVF3 ni vers ZK01.

---

## 1. Contexte

Après [EPIC-SEC-GCM](./EPIC-SEC-GCM-fichiers.md), tout **nouvel** envoi serveur produit du **CVF3** (magic `CVF3`, AES-256-GCM, index `.cvf3idx`). [EPIC-SEC-ZK](./EPIC-SEC-ZK.md) ajoute **ZK01** (`storage_format = zk01`), que le serveur ne déchiffre pas.

Il reste sur disque et dans le code :

| Format | Magic / forme | Chiffrement | Index |
|---|---|---|---|
| v1 | Fichier sans en-tête segmenté ; souvent base64 avec IV CBC collé | `aes-256-cbc` via `encrypt()` / `decrypt()` | Aucun |
| CVF2 | `CVF2` en tête, corps à l’offset 16 | `aes-256-cbc` par segment | `.cvf2idx` |
| **Conservé** CVF3 | `CVF3` | `aes-256-gcm` | `.cvf3idx` |
| **Conservé** ZK01 | `ZK01` | Client | Aucun côté serveur |

La lecture héritée vit encore dans `FileEncryptionService` (`isV2StorageFormat`, boucles CBC, `decryptFromStorage` pour petits v1/v2), `V2SegmentIndexService`, et les branches CVF2 de `EncryptedRangeReader`. Les tests `FileEncryptionLegacyReadTest` et le cas T11 de `FileEncryptionV3SecurityTest` figent ce comportement.

Les fichiers illisibles avec la clé actuelle (ancienne clé tronquée de 40 caractères, fichier absent) ne sont pas l’objet de cette epic : ils sont déjà en échec. La purge cible ce qui est **encore lisible** en CVF2 ou v1 avec `APP_FILE_ENCRYPTION_KEY` valide.

---

## 2. Objectif

1. **Données** : sur une instance (production acceptée), supprimer chaque `SharedFile` dont le `.dat` est CVF2 ou v1, avec le sidecar `.cvf2idx` s’il existe, et les lignes liées (grants, clés ZK éventuelles, OPS meta incomplets).
2. **Code** : ne plus accepter CVF2 ni v1 en lecture. Un `.dat` qui n’est ni `CVF3`, ni `ZK01`, ni vide de sens métier devient **illisible** : HTTP **404** `storage_unreadable`, jamais **500**.
3. **Écriture** : aucun chemin ne doit encore appeler CBC pour le stockage partagé (`encryptPlainFileToV2Storage*` déjà absents des écrivains ; reliquats et constantes `CIPHER` legacy à retirer).

---

## 3. Périmètre

| Inclus | Hors périmètre |
|---|---|
| Commande console idempotente, `--dry-run` puis exécution | Réécriture automatique CVF2 → CVF3 |
| Détection par magic / heuristique v1 documentée | Conversion CVF3 → ZK01 |
| Réutilisation de la logique de suppression d’un fichier (quota, grants, purge envelopes ZK) | `UserHardDeleteVaultService` (autre format, autre clé) |
| Mise à jour des tests : plus de T11 legacy | Ré-audit score 49/100 |
| README / note de déploiement prod | Purge des jobs `done` qui **conservent** le `.dat` CVF3 (règle OPS inchangée) |

---

## 4. Risques et décisions

- **Perte irréversible** : validée par l’exploitant avant `migrate` + commande sur la prod.
- **Listing** : après purge, les lignes disparaissent ; pas de fantômes « fichier cassé » si la story 002 supprime l’agrégat.
- **Téléchargement en cours** sur un CVF2 : couper avant la commande ou accepter l’échec du flux.
- **ZK01** : `storage_format = zk01` et magic `ZK01` ne sont **jamais** sélectionnés par la purge legacy.
- **CVF3** : inchangé ; `testExpiredDonePurgeRemovesMetaButKeepsCipher` reste vert.

---

## 5. Ordre d’implémentation

1. [`STORY-SEC-LEGACY-001`](../stories/STORY-SEC-LEGACY-001.md) — Détection et inventaire.
2. [`STORY-SEC-LEGACY-002`](../stories/STORY-SEC-LEGACY-002.md) — Commande de suppression des agrégats legacy.
3. [`STORY-SEC-LEGACY-003`](../stories/STORY-SEC-LEGACY-003.md) — Retrait du code de lecture CBC / v1 / index CVF2.
4. [`STORY-SEC-LEGACY-004`](../stories/STORY-SEC-LEGACY-004.md) — Filet de tests et procédure prod.

Ne pas déployer la story 003 **avant** d’avoir exécuté la commande sur la prod (ou dans le même release avec commande en post-déploiement obligatoire documentée).

---

## 6. Critère de clôture de l’epic

- Aucune référence fonctionnelle à `CVF2`, `.cvf2idx`, ou au blob v1 dans le chemin de téléchargement / aperçu serveur.
- La commande a été documentée pour la prod avec `--dry-run` obligatoire la première fois.
- `docs/todo.md` point 14 passé à **Fait** après exécution prod **et** tests verts.