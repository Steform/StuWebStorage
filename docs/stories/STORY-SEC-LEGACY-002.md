# STORY-SEC-LEGACY-002 — Suppression des agrégats legacy

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-LEGACY-002 |
| Epic | [EPIC-SEC-LEGACY-CIPHER](../epics/EPIC-SEC-LEGACY-CIPHER.md) |
| Statut | **Proposé** |
| Complexité | Moyenne |

## Histoire

En tant qu’exploitant,

je souhaite supprimer d’un coup les fichiers CVF2 et v1 et leurs métadonnées,

afin que la prod ne conserve plus de stockage CBC après déploiement.

## Description technique

Étendre `app:files:purge-legacy-cipher` :

- `--dry-run` : affiche uniquement.
- `--execute` (ou `--no-dry-run` + `--force`) : pour chaque `SharedFile` classé `cvf2` ou `v1` :
  1. `unlink` du `.dat` ;
  2. `unlink` de `.dat.cvf2idx` et `.dat.cvf2idx.tmp` si présents ;
  3. ne pas toucher `.cvf3idx` sur un fichier non sélectionné ;
  4. supprimer l’agrégat comme `FilesController::removeSharedFileAggregate` (grants, folder links, `zk_file_key`, `zk_file_grant_key`, token public, quota) — factoriser si nécessaire pour éviter la duplication controller-only.

Ne jamais `unlink` un `.dat` classé `cvf3` ou `zk01`.

Journaliser sur stdout : `deleted id=… class=cvf2 path=…`.

Code de sortie non nul si un `unlink` échoue ; continuer ou s’arrêter selon une option `--stop-on-error` (défaut : continuer et résumer les échecs).

## Prod

Procédure documentée dans le README ou un paragraphe de `docs/todo.md` point 14 :

1. Sauvegarde ou acceptation de perte.
2. Déployer le binaire contenant la commande.
3. `php bin/console app:files:purge-legacy-cipher --dry-run`
4. Relire le compteur.
5. `php bin/console app:files:purge-legacy-cipher --execute`

## Critères d'acceptation

**Given** un fichier CVF2 avec row `SharedFile` et `.cvf2idx`,  
**When** `--execute`,  
**Then** le `.dat`, le sidecar, et la row disparaissent ; quota owner ajusté comme une suppression UI.

**Given** un job OPS `file_encrypt` **done** dont le `.dat` est CVF3,  
**When** la commande tourne,  
**Then** ce `.dat` reste (non sélectionné).

**Given** un fichier ZK01,  
**When** `--execute`,  
**Then** aucune modification.

## Hors périmètre

- Retrait des méthodes CBC (story 003).