# STORY-SEC-CLIENT-003 — Ouvrir ou non le point 13

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-CLIENT-003 |
| Epic | [EPIC-SEC-CLIENT](../epics/EPIC-SEC-CLIENT.md) |
| Statut | **Implémenté** |
| Complexité | Faible (conclusion écrite, pas de code) |

## Histoire

En tant que responsable du produit,

je souhaite une conclusion unique après l’inventaire et l’intégrité du code,

afin de savoir si l’on implémente l’architecture déjà écrite au point 13 ou si l’on s’arrête au chiffrement serveur.

## Description technique

Écrire la dernière partie de [`docs/etudes/ETUDE-SEC-CLIENT.md`](../etudes/ETUDE-SEC-CLIENT.md). Une phrase tranche : le point 13 s’ouvre, ou il ne s’ouvre pas.

Si le point 13 s’ouvre, la conclusion renvoie à [EPIC-SEC-ZK](../epics/EPIC-SEC-ZK.md) et dit quelles lignes de l’inventaire contredisent cette conception, s’il y en a. Elle ne rouvre pas la clé, le format, le partage ni la reprise.

Si le point 13 ne s’ouvre pas, la conclusion dit que l’hébergeur peut continuer à lire les fichiers, que le GCM serveur déjà en place est l’état final, et que l’epic de conception n’est pas implémentée.

## Fichiers

| Fichier | Rôle |
|---|---|
| `docs/etudes/ETUDE-SEC-CLIENT.md` | Partie conclusion |
| `docs/todo.md` | Le point 12 passe à Fait seulement quand cette conclusion est écrite. Le point 13 ne change pas dans cette story |

## Critères d'acceptation

**Given** le document d’étude complet,  
**When** on lit la conclusion,  
**Then** elle dit soit « le point 13 s’ouvre », soit « le point 13 ne s’ouvre pas ».

**Given** une ouverture du point 13,  
**When** on lit la conclusion,  
**Then** elle pointe vers EPIC-SEC-ZK et elle ne propose pas un autre format, un autre KDF ni un autre partage.

**Given** un refus d’ouvrir le point 13,  
**When** on lit la conclusion,  
**Then** elle dit que le chiffrement serveur actuel reste l’état final.

## Cas limites

- Une conclusion conditionnelle (« on verra ») ne compte pas. La phrase tranche.
- Marquer l’epic **Implémenté** attend cette conclusion, pas seulement l’inventaire.

## Dépendances

[STORY-SEC-CLIENT-001](./STORY-SEC-CLIENT-001.md) et [STORY-SEC-CLIENT-002](./STORY-SEC-CLIENT-002.md).

## Definition of Done

- La conclusion est dans le document d’étude.
- Le point 12 peut être marqué fait. Le point 13 reste spécifié dans EPIC-SEC-ZK, implémenté seulement si la conclusion l’ouvre.
