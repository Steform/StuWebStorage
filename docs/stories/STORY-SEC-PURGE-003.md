# STORY-SEC-PURGE-003 — Test d’exécution et clôture

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-PURGE-003 |
| Epic | [EPIC-SEC-PURGE-REST](../epics/EPIC-SEC-PURGE-REST.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne |

## Histoire

En tant qu’équipe,

je souhaite un test qui lance vraiment `--execute`,

afin que CVF3 et ZK01 restent, et que v1, illisible et absent partent, sans se rouvrir en silence.

## Description technique

Un test PHPUnit construit un jeu minimal sur un disque temporaire :

| Cas | `--execute` |
|---|---|
| CVF3 (magic `CVF3`) | `.dat` et ligne conservés |
| ZK01 (`storage_format = zk01`) | `.dat` et ligne conservés |
| CVF2 | `.dat`, `.cvf2idx` et ligne retirés |
| v1 base64 plus grand que 16 Mio | `.dat` et ligne retirés |
| blob sans magic | `.dat` et ligne retirés |
| ligne dont le chemin n’existe pas | ligne retirée, pas d’unlink d’un autre fichier |

Le test appelle `LegacyCipherPurgeService::run(true)` ou la commande. Il ne se contente pas de lire le source.

`testExpiredDonePurgeRemovesMetaButKeepsCipher` reste vert : la purge OPS d’un job `done` n’efface pas le `.dat`.

À la fin du code :

- `docs/epics/EPIC-SEC-PURGE-REST.md` passe à **Implémenté**
- `docs/epics/README.md`, ligne SEC-PURGE-REST
- `docs/todo.md`, trou « Purge legacy incomplète », **Fait**, avec la date du code

Le README prod rappelle : `--dry-run`, relire les lignes `unreadable` et `missing`, puis `--execute`.

## Critères d'acceptation

**Given** le jeu ci-dessus,  
**When** PHPUnit,  
**Then** les six résultats tiennent.

**Given** un patch qui retire `unreadable` des candidats,  
**When** ce test tourne,  
**Then** il échoue.

## Hors périmètre

- Lancer `--execute` sur la prod dans ce dépôt. L’exploitant le fait après lecture du dry-run.
- Réécrire les fichiers supprimés.

## Dépendances

[STORY-SEC-PURGE-001](./STORY-SEC-PURGE-001.md) et [STORY-SEC-PURGE-002](./STORY-SEC-PURGE-002.md).

## Definition of Done

- Le test d’exécution existe et passe.
- La checklist ne dit **Fait** qu’après ce code.
