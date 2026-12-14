# EPIC SEC-PLAIN — Clair temporaire hors du répertoire système

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-SEC-PLAIN |
| Statut | **Implémenté** |
| Auteur | Stephane H. |
| Date | 2026-12-10 |
| Projet | StuWebStorage (Symfony 8.1.0, PHP ≥ 8.4) |
| Checklist | [`docs/todo.md`](../todo.md) point 9 |
| S’appuie sur | `ZipExtractService`, `SharedFileContentUpdateService` |
| Stories | [`STORY-SEC-PLAIN-001`](../stories/STORY-SEC-PLAIN-001.md) et [`STORY-SEC-PLAIN-002`](../stories/STORY-SEC-PLAIN-002.md) |
| Index | [`docs/epics/README.md`](./README.md) |

Aucune modification de code n’est portée par ce document.

---

## 1. Contexte

Deux chemins écrivent du clair dans le répertoire temporaire du système, puis le chiffrent en CVF3 :

| Chemin | Fichier | Suppression actuelle |
|---|---|---|
| Une entrée de ZIP | `ZipExtractService`, `tempnam(sys_get_temp_dir(), 'zex_')` | `unlink` dans le `finally` de cette entrée |
| Édition d’un texte | `SharedFileContentUpdateService`, `tempnam(sys_get_temp_dir(), 'sws_txt_edit_')` | `unlink` dans le `finally` de la requête |

Ce répertoire est souvent lisible par les autres comptes du serveur. Un crash entre l’écriture et le `unlink` y laisse le clair.

La personne ne télécharge pas ces fichiers. Elle télécharge le `.dat` chiffré : le serveur déchiffre dans la réponse HTTP. La durée de ce transfert est celle du grant ([EPIC-SEC-GRANT](./EPIC-SEC-GRANT.md)). Rien à garder sur le disque pour « laisser le temps de télécharger ».

Le ZIP source d’une extraction est déjà sous `var/extract`. Le clair gardé 24 heures après un chiffrement échoué est déjà sous `var/tasks`, pour le bouton Réessayer ([EPIC-ENC-RETRY](./EPIC-ENC-RETRY-reprise-chiffrement.md)). Sa purge se fait à l’ouverture du centre d’opérations. Pas de cron.

---

## 2. Décisions

1. Le clair de l’extraction et de l’édition va dans `var/plain`, répertoire de l’application. `mkdir` puis `chmod 0700`. `tempnam` dans ce répertoire crée le fichier en `0600`. Le propriétaire est l’utilisateur du processus PHP, parce que c’est lui qui crée le répertoire.
2. Le `finally` actuel reste : le fichier est supprimé à la fin de l’entrée ZIP ou de la requête d’édition, y compris quand le chiffrement échoue. Pas de délai. Pas de cron. Pas de balayage des fichiers laissés par un crash : un `unlink` trop large pourrait effacer le clair d’une autre requête encore en cours. Un crash peut donc laisser un fichier. Il n’est lisible que par l’utilisateur du processus, tant que `var/plain` est en `0700`.
3. Le téléchargement ne change pas. Aucun fichier clair n’est créé pour la réponse HTTP.
4. Le clair de `var/tasks` (24 heures, Réessayer) ne bouge pas. Cette epic ne raccourcit pas ce délai.
5. La sauvegarde utile à un attaquant est `var/shared` plus `.env`. Le README dit de copier `var/shared` sans `.env`, sans `var/plain` et sans `var/tasks`. Pas de script de sauvegarde dans cette epic.

---

## 3. Hors de cette epic

| Sujet | Où |
|---|---|
| Durée de l’URL de téléchargement | [EPIC-SEC-GRANT](./EPIC-SEC-GRANT.md) |
| Clair gardé 24 heures pour Réessayer | [EPIC-ENC-RETRY](./EPIC-ENC-RETRY-reprise-chiffrement.md) |
| Cron, `app:operations:purge-expired` | Inchangé. Pas une condition de cette epic |
| Clé par fichier et HKDF | Retirés de la checklist |
| Chiffrement côté client | [EPIC-SEC-CLIENT](./EPIC-SEC-CLIENT.md), puis [EPIC-SEC-ZK](./EPIC-SEC-ZK.md) |

---

## 4. Critères globaux

1. Ni `zex_` ni `sws_txt_edit_` ne passent par `sys_get_temp_dir()`.
2. `var/plain` est en `0700`. Le fichier de clair est absent à la fin de l’opération, succès ou échec.
3. Aucune commande planifiée n’est ajoutée.
4. Le README exclut `.env`, `var/plain` et `var/tasks` d’une copie de `var/shared`.

---

## 5. Ordre

1. [STORY-SEC-PLAIN-001](../stories/STORY-SEC-PLAIN-001.md) — répertoire et les deux écrivains.
2. [STORY-SEC-PLAIN-002](../stories/STORY-SEC-PLAIN-002.md) — phrase de sauvegarde dans le README.

L’epic passe à **Implémenté** dans ce tableau et dans `docs/epics/README.md` seulement quand les deux stories sont vertes.

---

## 6. Definition of Done

- Les deux stories sont implémentées.
- Le téléchargement ne dépend pas d’un fichier clair conservé.
- Le point 9 de `docs/todo.md` peut alors être marqué fait. Pas avant.
