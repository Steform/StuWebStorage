# STORY-SEC-GCM-006 — Filet de tests du format GCM

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-GCM-006 |
| Epic | [EPIC-SEC-GCM](../epics/EPIC-SEC-GCM-fichiers.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne (environ 1 jour) |

## Histoire

En tant qu’équipe qui maintient le stockage,

je souhaite une suite unique qui rejoue l’altération, la reprise d’IV, le Range et la lecture héritée,

afin qu’un correctif ultérieur ne réouvre pas le CBC sans faire échouer un test.

## Description technique

Classe `tests/Unit/Service/File/FileEncryptionV3SecurityTest.php`. Elle peut appeler les helpers des stories 001 à 005, mais les cas ci-dessous restent dans cette classe pour qu’une revue voie le filet en un seul fichier.

Les fixtures sont temporaires. La clé est celle de `.env.test` (64 hex décodés en 32 octets) ou une clé de 32 octets locale au test. Aucun fichier de `var/shared` du dépôt n’est ouvert.

L’epic passe à **Implémenté** dans `docs/epics/EPIC-SEC-GCM-fichiers.md` et dans la ligne SEC-GCM de `docs/epics/README.md` seulement quand cette classe est verte. Pas avant.

## Cas

| Id | Cas | Résultat attendu |
|---|---|---|
| T1 | Clair vide, clair court, 4 Mio, 4 Mio + 1, écrits en CVF3 | Clair relu identique. Magic `CVF3`, corps à l’offset 32. |
| T2 | Un octet du chiffré inversé | `file.encryption.invalid_payload`. Aucun clair de ce segment en sortie. |
| T3 | Deux segments échangés | Exception. Le tag lie l’index. |
| T4 | Tag raccourci, ou nonce d’en-tête modifié | Exception. |
| T5 | Deux fichiers, même clair | `file_nonce` différents. IV du segment 0 = nonce puis quatre octets nuls. |
| T6 | Tick interrompu, octets parasites après le dernier segment complet, reprise | Troncature, un seul corps par index, clair exact. |
| T7 | Plage au milieu d’un fichier d’au moins trois segments | Seuls les segments qui coupent la plage sont déchiffrés. Tag vérifié avant écriture. |
| T8 | CVF3 sans `.cvf3idx` | Index reconstruit, `cipher_offsets[0] === 32`. |
| T9 | Job ou passe des quatre familles d’écriture | Le `.dat` produit commence par `CVF3`. |
| T10 | Source de `FileEncryptionService` | `openssl_encrypt` n’est pas appelé avec `aes-256-cbc`. |
| T11 | Fixture CVF2 et blob v1, clé de test | Clair exact. La lecture n’écrit pas de CVF3. |
| T12 | `FileEncryptionKey::parse` d’une chaîne de 40 caractères | `InvalidArgumentException`. |
| T13 | Purge d’un job `done` | Le `.dat` livré reste. Le test `testExpiredDonePurgeRemovesMetaButKeepsCipher` est vert. |

T9 peut cibler le job de chiffrement en unitaire et vérifier par lecture de source que `FilesController`, `ZipExtractService` et `SharedFileContentUpdateService` n’appellent plus `encryptPlainFileToV2Storage`.

## Critères d'acceptation

**Given** la classe de filet,  
**When** PHPUnit l’exécute,  
**Then** T1 à T13 passent.

**Given** un échec de T2, T3, T4 ou T6,  
**When** on conclut la story,  
**Then** l’epic reste au statut **Proposé**.

## Hors de ce filet

- Clé par fichier et HKDF, retirés de la checklist.
- Réécriture de fond des CVF2.
- Coffre de suppression et mots de passe de partage.
- Mesure de débit sur un fichier de 100 Gio. Le test de plage utilise quelques segments, pas un volume réel.

## Dépendances

Stories 001 à 005.

## Definition of Done

- `FileEncryptionV3SecurityTest` est vert.
- L’en-tête de l’epic et `docs/epics/README.md` indiquent **Implémenté**.
- `docs/todo.md` point 5 peut alors être marqué fait. Cette story ne le marque pas tant que les tests ne sont pas verts.
