# EPIC SEC-PURGE-REST — Finir la purge des fichiers ni CVF3 ni ZK01

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-SEC-PURGE-REST |
| Statut | **Implémenté** |
| Auteur | Stephane H. |
| Date | 2026-12-10 |
| Projet | StuWebStorage (Symfony 8.1.0, PHP ≥ 8.4) |
| Checklist | [`docs/todo.md`](../todo.md) section Trous connus, « Purge legacy incomplète » |
| S’appuie sur | [EPIC-SEC-LEGACY-CIPHER](./EPIC-SEC-LEGACY-CIPHER.md), `LegacyStorageFormatProbe`, `LegacyCipherPurgeService` |
| Stories | [`001`](../stories/STORY-SEC-PURGE-001.md), [`002`](../stories/STORY-SEC-PURGE-002.md), [`003`](../stories/STORY-SEC-PURGE-003.md) |
| Index | [`docs/epics/README.md`](./README.md) |

`app:files:purge-legacy-cipher --execute` ne retire que les classes `cvf2` et `v1`. Un v1 de plus de 16 Mio reste `unreadable`. Un fichier sans magic connu, ou un `.dat` absent, reste en base. Le téléchargement répond 404 `storage_unreadable`. La commande n’a pas de test d’exécution.

---

## 1. Contexte

`LegacyStorageFormatProbe` lit quatre octets. `CVF3`, `ZK01` et `CVF2` sont reconnus. Le reste n’est `v1` que si le fichier tient dans 16 Mio, ne contient que de l’alphabet base64, et se décode. Au-dessus, ou si un octet sort de cet alphabet, la classe est `unreadable`. Un chemin illisible est `missing`.

`isPurgeCandidate()` ne renvoie vrai que pour `cvf2` et `v1`. `storage_format = zk01` est écarté avant la sonde.

Les lecteurs CBC sont retirés. Un v1, même gros, n’est plus déchiffrable. Un blob sans magic non plus. La ligne qui reste occupe le listing et le quota visuel pour un fichier qui 404.

Cette epic ne réécrit rien en CVF3 ni en ZK01. Elle élargit la même commande.

---

## 2. Décisions

1. Un v1 base64 de plus de 16 Mio est classé `v1`. La vérification lit le fichier par blocs. Elle ne charge pas le fichier entier et ne le déchiffre pas.
2. `--execute` supprime aussi les classes `unreadable` et `missing` : la ligne `SharedFile`, les grants, les enveloppes ZK liées, le jeton public. Le `.dat` n’est retiré que s’il existe et que la classe n’est pas `cvf3` ni `zk01`.
3. `cvf3` et `zk01` ne sont jamais candidats. Un fichier dont les quatre premiers octets sont `CVF3` ou `ZK01` reste, même si le reste est abîmé.
4. Un chemin absent : on retire la ligne. On n’efface pas un autre fichier à sa place.
5. `--dry-run` liste les identifiants `v1`, `unreadable` et `missing` avant tout `--execute`. Un CVF3 dont le magic a disparu sortirait en `unreadable` et serait supprimé : l’exploitant lit cette liste.
6. La purge OPS d’un job `done` ne change pas. Elle n’efface pas le `.dat` vivant. `testExpiredDonePurgeRemovesMetaButKeepsCipher` reste vert. Cette commande est un autre chemin.
7. Tant que la ligne existe et que le `.dat` manque ou n’est pas lisible, le téléchargement reste **404** `storage_unreadable`, jamais 500.

---

## 3. Périmètre

| Inclus | Hors périmètre |
|---|---|
| Classification v1 sans plafond 16 Mio, en flux | Déchiffrer le v1 pour prouver la clé |
| `--execute` sur `unreadable` et `missing` | Convertir ces fichiers en CVF3 ou ZK01 |
| Test qui exécute la suppression et garde CVF3 et ZK01 | Purge OPS des jobs `done` |
| Compteurs du `--dry-run` relus dans la doc prod | Second audit du score 49/100 |

---

## 4. Risques

- **Perte.** Un blob `unreadable` est détruit. S’il s’agissait d’un format futur sans magic en tête, il disparaît. Les formats gardés ont un magic fixe.
- **CVF3 tronqué en tête.** Si les quatre premiers octets ne sont plus `CVF3`, le fichier est `unreadable`. Le `--dry-run` est la relecture.
- **Mémoire.** Le classement d’un gros v1 ne doit pas faire un `file_get_contents` du fichier entier.

---

## 5. Ordre

1. [STORY-SEC-PURGE-001](../stories/STORY-SEC-PURGE-001.md) — classer le gros v1.
2. [STORY-SEC-PURGE-002](../stories/STORY-SEC-PURGE-002.md) — `--execute` retire aussi `unreadable` et `missing`.
3. [STORY-SEC-PURGE-003](../stories/STORY-SEC-PURGE-003.md) — test d’exécution et clôture de la checklist.

---

## 6. Critère de clôture

- Un v1 base64 de plus de 16 Mio est candidat, sans charger le fichier entier.
- `--execute` retire `cvf2`, `v1`, `unreadable` et `missing`.
- Un CVF3 et un ZK01 présents sur le disque restent, ligne et `.dat`.
- Un test d’exécution couvre ces quatre retraits et ces deux conservations.
- `docs/todo.md`, trou « Purge legacy incomplète », passe à **Fait** avec la date du code.
