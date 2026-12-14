# STORY-SEC-LEGACY-004 — Filet de tests et clôture checklist

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-LEGACY-004 |
| Epic | [EPIC-SEC-LEGACY-CIPHER](../epics/EPIC-SEC-LEGACY-CIPHER.md) |
| Statut | **Proposé** |
| Complexité | Moyenne |

## Histoire

En tant qu’équipe,

je souhaite des tests qui interdisent le retour du CBC sur disque et une procédure prod claire,

afin de fermer le point 14 de la checklist sans ambiguïté.

## Description technique

Tests :

| Id | Cas |
|---|---|
| L1 | Probe : CVF2 → legacy, CVF3 → ok, ZK01 → zk01 |
| L2 | Commande `--dry-run` ne supprime rien |
| L3 | Commande `--execute` sur fixture CVF2 supprime row + fichier |
| L4 | Après story 003, CVF2 ne déchiffre plus |
| L5 | `testExpiredDonePurgeRemovesMetaButKeepsCipher` toujours vert (CVF3 done job) |

Supprimer ou réécrire `FileEncryptionLegacyReadTest` : plus d’assertion « clair exact » sur CVF2/v1.

Mettre à jour :

- `docs/epics/EPIC-SEC-LEGACY-CIPHER.md` → **Implémenté**
- `docs/epics/README.md` ligne SEC-LEGACY-CIPHER
- `docs/todo.md` point 14 → **Fait** avec date d’exécution prod
- [EPIC-SEC-GCM](./EPIC-SEC-GCM-fichiers.md) section héritage : renvoi vers cette epic (« lecture CVF2 retirée »)

Note dans le README sécurité : seuls CVF3 (serveur) et ZK01 (client) restent ; pas de rétrocompatibilité disque CBC.

## Critères d'acceptation

**Given** la suite PHPUnit ciblée legacy + GCM filet + purge OPS,  
**When** CI locale,  
**Then** tout est vert.

**Given** prod purgée et release story 003 déployée,  
**When** on relit `docs/todo.md`,  
**Then** le point 14 est **Fait** et mentionne la perte acceptée.

## Hors périmètre

- Second audit indépendant.