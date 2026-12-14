# STORY-SEC-PURGE-002 — Supprimer les illisibles et les absents

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-PURGE-002 |
| Epic | [EPIC-SEC-PURGE-REST](../epics/EPIC-SEC-PURGE-REST.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne |

## Histoire

En tant qu’exploitant,

je souhaite que `--execute` retire aussi les lignes `unreadable` et `missing`,

afin qu’un fichier que le serveur ne lira plus ne reste pas au listing avec un 404.

## Description technique

`LegacyStorageFormatProbe::isPurgeCandidate()` devient vrai pour `cvf2`, `v1`, `unreadable` et `missing`.

`LegacyCipherPurgeService::deleteAggregate` :

- `unlink` le `.dat` seulement si la classe n’est pas `cvf3` ni `zk01` et que `is_file` est vrai ;
- `unlink` les sidecars `.cvf2idx` et `.cvf2idx.tmp` de ce chemin ;
- supprime grants, défis publics, `zk_file_key`, `zk_file_grant_key`, puis la ligne.

Un `SharedFile` avec `storage_format = zk01` continue d’être ignoré avant la sonde.

`--dry-run` n’efface rien. Il affiche le compteur et une ligne par candidat `v1`, `unreadable` et `missing` (`id`, classe, chemin, nom).

Le téléchargement d’une ligne encore là dont le `.dat` manque ou n’est pas un format lu reste **404** `storage_unreadable`.

## Fichiers

| Fichier | Rôle |
|---|---|
| `src/Service/File/LegacyStorageFormatProbe.php` | Candidats élargis |
| `src/Service/File/LegacyCipherPurgeService.php` | Suppression des deux classes |
| `src/Command/PurgeLegacyCipherCommand.php` | Liste dry-run de ces classes |

## Critères d'acceptation

**Given** une ligne dont le `.dat` n’a pas de magic connu,  
**When** `--execute`,  
**Then** la ligne et le `.dat` disparaissent.

**Given** une ligne dont le chemin n’est pas un fichier,  
**When** `--execute`,  
**Then** la ligne disparaît et aucun autre chemin n’est effacé.

**Given** un CVF3 et un ZK01 lisibles,  
**When** `--execute`,  
**Then** les deux `.dat` et les deux lignes restent.

**Given** `--dry-run` sur un `unreadable`,  
**When** la commande se termine,  
**Then** le fichier est encore sur le disque et son id est imprimé.

## Cas limites

- Magic `CVF3` avec un corps tronqué : classe `cvf3`, conservé.
- Chemin vide : classe `missing`, suppression de la ligne seulement.

## Dépendances

[STORY-SEC-PURGE-001](./STORY-SEC-PURGE-001.md) pour que le gros v1 ne tombe pas dans `unreadable` par le plafond. Les deux classes sont supprimées dans les deux cas ; l’ordre évite de mal nommer un v1 dans le dry-run.

## Definition of Done

- `cvf3` et `zk01` ne sont pas candidats.
- Le dry-run montre les ids `unreadable` et `missing`.
