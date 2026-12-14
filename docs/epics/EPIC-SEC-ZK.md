# EPIC SEC-ZK — Conception du chiffrement dans le navigateur

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-SEC-ZK |
| Statut | **Implémenté** |
| Auteur | Stephane H. |
| Date | 2026-12-10 |
| Projet | StuWebStorage (Symfony 8.1.0, PHP ≥ 8.4) |
| Checklist | [`docs/todo.md`](../todo.md) point 13 |
| S’appuie sur | [EPIC-SEC-CLIENT](./EPIC-SEC-CLIENT.md), CVF3, segments de 4 Mio, grants de téléchargement |
| Stories | [`001`](../stories/STORY-SEC-ZK-001.md), [`002`](../stories/STORY-SEC-ZK-002.md), [`003`](../stories/STORY-SEC-ZK-003.md), [`004`](../stories/STORY-SEC-ZK-004.md) |
| Index | [`docs/epics/README.md`](./README.md) |

Aucune modification de code n’est portée par cette epic. Le livrable est [`docs/architecture/ARCH-SEC-ZK.md`](../architecture/ARCH-SEC-ZK.md). L’implémentation attend la conclusion de l’étude : si elle dit que le point 13 ne s’ouvre pas, ce document reste une conception non codée.

---

## 1. Contexte

Le serveur détient `APP_FILE_ENCRYPTION_KEY` et reçoit le mot de passe de compte à la connexion. Un secret dérivé de ce mot de passe ne peut pas chiffrer les fichiers : le serveur le verrait à chaque login. Les points 10 et 11 sont retirés pour la même raison.

Le segment clair actuel fait 4 Mio (`FileEncryptionService::PLAIN_CHUNK_BYTES`). Le téléchargement reprend par Range sous le grant de 48 heures et 17 jours. La recherche du listing porte sur le nom et l’extension.

---

## 2. Décisions

1. **Clé de fichier.** Le navigateur tire 32 octets aléatoires par fichier. Il chiffre le contenu avec cette clé. Le serveur n’en reçoit jamais la valeur claire.
2. **Clé de coffre.** Le navigateur tire 32 octets aléatoires par compte. Cette clé enveloppe chaque clé de fichier en AES-256-GCM. Le serveur stocke l’enveloppe.
3. **Secret de coffre.** Il est distinct du mot de passe de compte. Argon2id en dérive une clé qui enveloppe la clé de coffre. Paramètres minimaux : 19 Mio de mémoire, 2 itérations, parallélisme 1, sel aléatoire de 16 octets stocké avec l’enveloppe. Le secret n’est pas un champ de la requête de login, ni d’une requête d’envoi.
4. **Perte.** Oublier le secret de coffre, sans le code de récupération, laisse tous les fichiers de ce compte illisibles. Réinitialiser le mot de passe de compte ne dévoile pas le coffre. Il n’y a pas de copie chez l’administrateur. À la création du coffre, le navigateur affiche une fois la clé de coffre pour que la personne la copie. Le serveur n’en garde pas le clair.
5. **Changement du secret.** Le navigateur déenveloppe avec l’ancien secret et réenveloppe. Sans l’ancien secret ni le code de récupération, le changement est impossible.
6. **Format.** Nouveau en-tête, distinct du CVF3. Segments de 4 Mio de clair, IV aléatoire par segment, AES-256-GCM, tag par segment. Le serveur stocke ces octets sans les déchiffrer et sans les réécrire avec sa clé.
7. **Reprise jusqu’à 100 Gio.** L’envoi reprend par index de segment chiffré. Le téléchargement reprend par Range sur le chiffré. Le client déchiffre les segments dont il a besoin. Les durées de grant ne changent pas. Le serveur ne calcule pas d’offset de clair.
8. **Lien public.** La clé de fichier est dans le fragment d’URL (`#`), que le navigateur n’envoie pas. Couper le lien empêche un nouveau téléchargement. Quelqu’un qui a déjà le chiffré et le fragment peut encore déchiffrer hors ligne. Un mot de passe de partage, s’il existe, déverrouille le fragment dans le navigateur. Il n’est pas envoyé au serveur pour être vérifié.
9. **Autre compte.** Le destinataire a une paire X25519. La clé publique est sur le serveur. L’expéditeur enveloppe la clé de fichier pour cette clé publique. Le serveur stocke l’enveloppe et ne voit pas la clé de fichier.
10. **Fonctions qui quittent le serveur.** Aperçu, édition de texte, extraction ZIP et ZIP d’une sélection se font dans le navigateur, après déchiffrement local. L’édition de texte garde le plafond actuel de 20 Mio. L’extraction et le ZIP d’une sélection s’arrêtent à 512 Mio de clair au total. Au-delà, le fichier se télécharge, il ne s’extrait pas et ne se regroupe pas dans l’application.
11. **Ce qui reste visible.** Noms, extensions, dossiers, tailles, propriétaire, destinataires, dates. La recherche de listing ne change pas. Les grants continuent de dire qui a le droit de télécharger, pas comment déchiffrer.
12. **Intégrité.** L’empreinte du script de chiffrement est celle de la release du dépôt, lue hors de l’instance. L’instance n’est pas la source de cette empreinte. Une empreinte dans la page du même hôte ne compte pas. Pas de client natif dans cette conception.
13. **Fichiers déjà stockés.** Ils restent en CVF3, lisibles par le serveur, jusqu’à ce que le propriétaire les renvoie depuis son navigateur. Pas de réécriture de fond. Un fichier au nouvel en-tête n’est jamais passé à `FileEncryptionService`.

---

## 3. Hors de cette epic

| Sujet | Où |
|---|---|
| Décider si l’on code cette conception | [EPIC-SEC-CLIENT](./EPIC-SEC-CLIENT.md), story 003 |
| Code navigateur, code PHP, migration | Section 4 de l’étude et section 5 de ce document. Pas encore codé |
| Cacher les noms de fichiers | Hors conception : la recherche en a besoin |
| Clé par fichier enveloppée par `APP_FILE_ENCRYPTION_KEY` | Retiré |

---

## 4. Critères globaux

1. `docs/architecture/ARCH-SEC-ZK.md` reprend les treize décisions, avec la disposition des octets de l’en-tête et du segment.
2. Le document dit que le mot de passe de compte n’enveloppe rien.
3. Le document dit que le fragment d’URL n’est pas une donnée HTTP.
4. Aucun fichier sous `src/`, `config/`, `templates/` ou `assets/` ne change pour cette epic.

---

## 5. Ordre

1. [STORY-SEC-ZK-001](../stories/STORY-SEC-ZK-001.md) — coffre, secret, perte.
2. [STORY-SEC-ZK-002](../stories/STORY-SEC-ZK-002.md) — format et reprise.
3. [STORY-SEC-ZK-003](../stories/STORY-SEC-ZK-003.md) — lien public et autre compte.
4. [STORY-SEC-ZK-004](../stories/STORY-SEC-ZK-004.md) — fonctions locales, empreinte, fichiers déjà écrits.

L’epic passe à **Implémenté** quand le document d’architecture est écrit. Cela ne veut pas dire que le code existe.

---

## 6. Definition of Done

- Les quatre stories sont dans `docs/architecture/ARCH-SEC-ZK.md`.
- Le point 13 de `docs/todo.md` peut alors être marqué spécifié et rédigé. Le code attend la conclusion du point 12.
