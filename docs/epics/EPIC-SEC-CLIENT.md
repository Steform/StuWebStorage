# EPIC SEC-CLIENT — Étude du chiffrement côté client

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-SEC-CLIENT |
| Statut | **Implémenté** |
| Auteur | Stephane H. |
| Date | 2026-12-10 |
| Projet | StuWebStorage (Symfony 8.1.0, PHP ≥ 8.4) |
| Checklist | [`docs/todo.md`](../todo.md) point 12 |
| S’appuie sur | Chiffrement serveur CVF3, aperçu, extraction ZIP, édition de texte, ZIP virtuel, téléchargement Range |
| Stories | [`001`](../stories/STORY-SEC-CLIENT-001.md), [`002`](../stories/STORY-SEC-CLIENT-002.md), [`003`](../stories/STORY-SEC-CLIENT-003.md) |
| Index | [`docs/epics/README.md`](./README.md) |

Aucune modification de code applicatif n’est portée par cette epic. Le livrable est [`docs/etudes/ETUDE-SEC-CLIENT.md`](../etudes/ETUDE-SEC-CLIENT.md). La section 4 est le contrat pour coder la conception [EPIC-SEC-ZK](./EPIC-SEC-ZK.md). Elle ne remplace pas cette conception.

---

## 1. Contexte

Le chiffrement actuel protège le disque sans `APP_FILE_ENCRYPTION_KEY`. Le processus PHP détient cette clé : un administrateur ou un serveur compromis lit les fichiers. Le navigateur envoie le clair, le serveur le chiffre en CVF3, puis le déchiffre pour l’aperçu, l’édition, l’extraction et le téléchargement.

Les points 10 et 11 (clé de fichier enveloppée par la clé maître, HKDF) sont retirés. Ils laissaient la même clé maître capable d’ouvrir toutes les enveloppes.

La recherche du listing filtre le nom et l’extension déjà stockés en base. Elle ne lit pas le contenu des fichiers.

---

## 2. Décisions

1. Le format, le KDF, la clé, le partage et la reprise de 100 Gio sont figés dans [EPIC-SEC-ZK](./EPIC-SEC-ZK.md). L’étude ne les change pas. La story 003 dit seulement si cette conception sera implémentée.
2. Pour chaque fonction qui voit le clair aujourd’hui, l’étude dit l’une de ces trois issues : elle reste au serveur (alors le serveur voit encore le clair ou la métadonnée), elle passe dans le navigateur, ou elle disparaît.
3. Une empreinte écrite dans la page servie par le même hôte ne prouve pas le script. La voie retenue par [EPIC-SEC-ZK](./EPIC-SEC-ZK.md) est l’empreinte de la release, lue hors de l’instance. L’étude dit si cette voie est opérable ici. Elle n’en choisit pas une autre.
4. Le GCM serveur, les grants, `var/plain` et le clair de 24 heures dans `var/tasks` restent tels quels pendant l’étude.
5. Les noms, dossiers, tailles, propriétaires et destinataires de partage sont des métadonnées. L’étude dit lesquelles resteraient visibles même si le contenu ne l’est plus.

---

## 3. Hors de cette epic

| Sujet | Où |
|---|---|
| Format, KDF, perte du secret, partage, reprise 100 Gio | [EPIC-SEC-ZK](./EPIC-SEC-ZK.md) |
| Réécriture des `.dat` déjà stockés | Après une conception, pas dans l’étude |
| Clé par fichier enveloppée, HKDF | Retirés |
| Changement du téléchargement, de l’aperçu ou de l’extraction | Pas de code dans cette epic |

---

## 4. Critères globaux

1. `docs/etudes/ETUDE-SEC-CLIENT.md` existe et couvre l’inventaire, l’intégrité du code livré et la conclusion.
2. Aucun fichier sous `src/`, `config/`, `templates/` ou `assets/` ne change pour cette epic.
3. La conclusion dit explicitement si le point 13 s’ouvre.
4. L’étude ne présente pas une empreinte de la même origine comme une preuve d’intégrité.

---

## 5. Ordre

1. [STORY-SEC-CLIENT-001](../stories/STORY-SEC-CLIENT-001.md) — ce que le serveur voit, et le sort de chaque fonction.
2. [STORY-SEC-CLIENT-002](../stories/STORY-SEC-CLIENT-002.md) — intégrité du code livré.
3. [STORY-SEC-CLIENT-003](../stories/STORY-SEC-CLIENT-003.md) — ouvrir ou non le point 13.

L’epic passe à **Implémenté** seulement quand le document d’étude est écrit et que la story 003 a tranché.

---

## 6. Definition of Done

- Les trois stories sont rédigées dans le document d’étude.
- Le point 12 de `docs/todo.md` peut alors être marqué fait. Pas avant.
- La conclusion dit si [EPIC-SEC-ZK](./EPIC-SEC-ZK.md) sera implémentée. Elle ne remplace pas cette conception.
