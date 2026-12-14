# STORY-SEC-ZK-003 — Partage sans donner la clé au serveur

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-ZK-003 |
| Epic | [EPIC-SEC-ZK](../epics/EPIC-SEC-ZK.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne (chapitre d’architecture, pas de code) |

## Histoire

En tant que propriétaire qui partage un fichier,

je souhaite que le destinataire puisse le déchiffrer,

afin que le serveur autorise le téléchargement sans connaître la clé.

## Description technique

Écrire le chapitre partage du document d’architecture.

Lien public : la clé de fichier est dans le fragment `#` de l’URL. Les journaux et les requêtes HTTP n’ont pas ce fragment. Le serveur continue d’autoriser ou de refuser le téléchargement du chiffré (jeton public, expiration, grant). Désactiver le lien arrête les prochains téléchargements. Le chapitre dit aussi qu’une copie déjà téléchargée avec le fragment reste déchiffrable hors ligne.

Mot de passe de partage : il déverrouille la clé dans le navigateur. La requête ne l’envoie pas au serveur pour comparaison. Le chapitre dit qu’un mot de passe court se devine hors ligne sur l’enveloppe, et que le serveur ne peut plus compter les essais sur ce secret.

Autre compte : paire X25519 du destinataire, clé publique stockée, enveloppe de la clé de fichier pour cette clé publique, stockée par destinataire. Retirer le destinataire efface cette enveloppe. Cela n’efface pas une copie qu’il a déjà déchiffrée.

## Fichiers

| Fichier | Rôle |
|---|---|
| `docs/architecture/ARCH-SEC-ZK.md` | Chapitre partage |

## Critères d'acceptation

**Given** un lien public,  
**When** on décrit la requête de téléchargement,  
**Then** la clé de fichier n’y figure pas.

**Given** un mot de passe de partage,  
**When** on décrit la vérification,  
**Then** elle a lieu dans le navigateur.

**Given** un compte destinataire,  
**When** on décrit ce que le serveur stocke pour lui,  
**Then** c’est une enveloppe X25519, pas la clé de fichier.

## Cas limites

- Révoquer un lien ne réécrit pas le fichier. La révocation est un refus de téléchargement.
- Deux destinataires ont deux enveloppes de la même clé de fichier.

## Dépendances

[STORY-SEC-ZK-001](./STORY-SEC-ZK-001.md).

## Definition of Done

- Le chapitre partage est dans le document d’architecture.
- Aucun code applicatif n’a changé.
