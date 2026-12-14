# STORY-SEC-LEGACY-001 — Détection et inventaire des fichiers legacy

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-LEGACY-001 |
| Epic | [EPIC-SEC-LEGACY-CIPHER](../epics/EPIC-SEC-LEGACY-CIPHER.md) |
| Statut | **Proposé** |
| Complexité | Faible |

## Histoire

En tant qu’exploitant qui va pousser la prod,

je souhaite une liste fiable des fichiers encore en CVF2 ou v1,

afin de savoir ce qui sera détruit avant d’exécuter la purge.

## Description technique

Ajouter un helper unique (service ou méthodes sur `FileEncryptionService`) qui classe un chemin `.dat` :

| Classe | Règle |
|---|---|
| `cvf3` | Quatre premiers octets `CVF3` |
| `zk01` | Quatre premiers octets `ZK01` |
| `cvf2` | Quatre premiers octets `CVF2` |
| `v1` | Fichier lisible qui n’est ni CVF3, ni ZK01, ni CVF2 ; taille et forme cohérentes avec l’ancien `decrypt()` base64 (documenter la heuristique dans l’epic / README commande) |
| `unreadable` | Fichier absent, trop court, ou magic inconnu |

Parcourir `SharedFile.storage_path` (ou jointure owner + chemin attendu `var/shared/{owner}/{hex}.dat`). Ne pas ouvrir le déchiffrement : **magic seulement**.

Exposer une commande Symfony `app:files:purge-legacy-cipher` avec option `--dry-run` (défaut **true** pour la première livraison, ou `--dry-run` obligatoire sans `--force`).

Sortie : tableau compté par classe, puis une ligne par fichier legacy : `shared_file_id`, propriétaire, nom affiché, octets disque, classe.

## Fichiers attendus

- `src/Command/PurgeLegacyCipherCommand.php` (ou nom équivalent)
- `src/Service/File/LegacyStorageFormatProbe.php` (nom au choix, final si possible)
- Tests unitaires du probe sur fixtures temporaires CVF2 / CVF3 / ZK01 / v1 minuscule

## Critères d'acceptation

**Given** une base avec au moins une ligne CVF2 et une CVF3,  
**When** `app:files:purge-legacy-cipher --dry-run`,  
**Then** seules les lignes CVF2 (et v1 le cas échéant) apparaissent dans la section « à supprimer », jamais les CVF3 ni ZK01.

**Given** un fichier `ZK01`,  
**When** le probe lit les 4 octets,  
**Then** la classe est `zk01`.

## Hors périmètre

- Suppression effective (story 002).
- Retrait du code CBC (story 003).