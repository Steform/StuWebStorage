# STORY-SEC-ZK-002 — Segments chiffrés et reprise à 100 Gio

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-ZK-002 |
| Epic | [EPIC-SEC-ZK](../epics/EPIC-SEC-ZK.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne (disposition des octets, pas de code) |

## Histoire

En tant que personne qui envoie ou reprend un gros fichier,

je souhaite que le serveur ne voie que des segments déjà chiffrés,

afin qu’une reprise jusqu’à 100 Gio ne lui donne pas le clair.

## Description technique

Écrire le chapitre format du document d’architecture.

En-tête distinct du CVF3, pour qu’un lecteur serveur ne tente pas `FileEncryptionService` sur ce fichier. Clair découpé en segments de 4 Mio, le dernier plus court. Chaque segment : IV aléatoire, AES-256-GCM, tag. La clé est la clé de fichier de la story 001.

L’envoi reprend par numéro de segment chiffré. Le téléchargement reprend par Range sur les octets stockés. Le client traduit sa position de clair en segments, demande ces octets, vérifie le tag, puis produit le clair. Le serveur ne convertit pas un offset de clair. Les grants restent ceux d’[EPIC-SEC-GRANT](../epics/EPIC-SEC-GRANT.md).

Le chapitre donne l’ordre des champs de l’en-tête et d’un segment, et les tailles. Il ne fournit pas de code.

## Fichiers

| Fichier | Rôle |
|---|---|
| `docs/architecture/ARCH-SEC-ZK.md` | Chapitre format |

## Critères d'acceptation

**Given** un fichier de 100 Gio interrompu,  
**When** le chargement reprend,  
**Then** le serveur reçoit ou renvoie des segments chiffrés, et aucun clair de ce format.

**Given** l’en-tête,  
**When** on le compare au CVF3,  
**Then** un lecteur ne peut pas les confondre.

**Given** un segment modifié,  
**When** le client vérifie le tag,  
**Then** le chapitre dit que ce segment est refusé et que son clair n’est pas produit.

## Cas limites

- Le dernier segment est plus court que 4 Mio.
- Un Range qui ne tombe pas sur un bord de segment est élargi par le client aux segments entiers, pas par le serveur.

## Dépendances

[STORY-SEC-ZK-001](./STORY-SEC-ZK-001.md) pour la clé de fichier.

## Definition of Done

- Le chapitre format fixe l’ordre et la taille des champs.
- Aucun code applicatif n’a changé.
