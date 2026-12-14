# STORY-SEC-LEGACY-003 — Retrait du code de lecture CVF2 et v1

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-LEGACY-003 |
| Epic | [EPIC-SEC-LEGACY-CIPHER](../epics/EPIC-SEC-LEGACY-CIPHER.md) |
| Statut | **Proposé** |
| Complexité | Élevée |

## Histoire

En tant qu’équipe,

je souhaite que le serveur ne sache plus déchiffrer du CBC stocké,

afin de réduire la surface et d’éviter qu’un nouveau fichier legacy ne repasse inaperçu.

## Description technique

Après purge prod (story 002), retirer ou rendre mort :

| Zone | Action |
|---|---|
| `FileEncryptionService` | Supprimer les boucles de déchiffrement CVF2, `isV2StorageFormat` si plus utilisé, chemins `decryptFromStorage` v1/CVF2 ; garder CVF3 et le garde `zk.server_blind` pour ZK01 |
| `V2SegmentIndexService` / `V2SegmentIndex` | Retirer si plus aucun consommateur ; sinon réduire au strict nécessaire pour tests morts — préférer suppression complète |
| `EncryptedRangeReader` | Branches CVF2 ; `supportsRanges` = CVF3 (+ livraison ZK01 sans déchiffrement serveur) |
| `PublicDownloadController` | Chemin inline `decryptFromStorage` pour petits fichiers : CVF3 seulement |
| Constante `CIPHER` / `aes-256-cbc` | Plus utilisée pour `var/shared` |
| Méthodes publiques `encrypt()` / `decrypt()` v1 | Retirer si seuls les tests les appellent ; adapter `FileEncryptionKeyTest` si besoin |

Tout `.dat` non CVF3 et non ZK01 en téléchargement : **404** `storage_unreadable` (aligné avec la règle « missing .dat »).

Ne pas casser : `FileEncryptionV3SecurityTest` sauf suppression explicite de T11 ; remplacer par un test « magic CVF2 → unreadable ».

## Critères d'acceptation

**Given** un fixture CVF2 sur disque après story 003,  
**When** téléchargement ou `decryptFromStorage`,  
**Then** échec contrôlé (`storage_unreadable` ou exception documentée), pas de clair.

**Given** une fixture CVF3,  
**When** Range et lecture complète,  
**Then** comportement inchangé.

**Given** ZK01,  
**When** `FileEncryptionService` est invoqué,  
**Then** `zk.server_blind` avant OpenSSL.

## Hors périmètre

- Coffre client, grants, Argon2.