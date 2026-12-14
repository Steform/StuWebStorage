# STORY-SEC-ZK-001 — Coffre et perte du secret

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-ZK-001 |
| Epic | [EPIC-SEC-ZK](../epics/EPIC-SEC-ZK.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne (chapitre d’architecture, pas de code) |

## Histoire

En tant que propriétaire des fichiers,

je souhaite un secret que le serveur ne reçoit jamais,

afin qu’une connexion, ou une réinitialisation du mot de passe de compte, ne révèle pas le contenu.

## Description technique

Écrire le chapitre coffre de [`docs/architecture/ARCH-SEC-ZK.md`](../architecture/ARCH-SEC-ZK.md).

Le mot de passe de compte reste celui du formulaire de connexion. Il n’entre dans aucun KDF de fichier. Le secret de coffre est une autre saisie, faite dans le navigateur.

Argon2id dérive la clé d’enveloppe : au moins 19 Mio de mémoire, 2 itérations, parallélisme 1, sel de 16 octets stocké à côté de l’enveloppe. Cette clé enveloppe la clé de coffre (32 octets aléatoires) en AES-256-GCM. La clé de coffre enveloppe chaque clé de fichier, elle aussi de 32 octets aléatoires.

À la création, le navigateur montre une fois la clé de coffre. Le serveur n’en stocke que l’enveloppe. Oublier le secret et perdre cet affichage rend les fichiers illisibles. Changer le secret se fait en local, ancien secret ou code de récupération en main. Changer ou réinitialiser le mot de passe de compte ne touche pas l’enveloppe.

Le chapitre décrit les champs stockés (sel, paramètres, enveloppe) sans écrire le code qui les calcule.

## Fichiers

| Fichier | Rôle |
|---|---|
| `docs/architecture/ARCH-SEC-ZK.md` | Chapitre coffre, créé par cette story |

## Critères d'acceptation

**Given** le chapitre coffre,  
**When** on cherche le mot de passe de compte,  
**Then** il n’enveloppe ni la clé de coffre ni une clé de fichier.

**Given** un secret de coffre oublié et un code de récupération perdu,  
**When** on lit le chapitre,  
**Then** les fichiers de ce compte sont illisibles, y compris pour un administrateur.

**Given** les paramètres Argon2id,  
**When** on les lit,  
**Then** la mémoire est d’au moins 19 Mio, les itérations d’au moins 2, et le sel fait 16 octets.

## Cas limites

- Le code de récupération affiché une fois est la clé de coffre, pas le mot de passe de compte.
- Un changement de secret sans l’ancien secret et sans ce code n’a pas de chemin de contournement.

## Dépendances

Aucune.

## Definition of Done

- Le chapitre coffre est dans le document d’architecture.
- Aucun code applicatif n’a changé.
