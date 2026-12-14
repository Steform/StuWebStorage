# STORY-SEC-PLAIN-002 — Périmètre de sauvegarde

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-PLAIN-002 |
| Epic | [EPIC-SEC-PLAIN](../epics/EPIC-SEC-PLAIN.md) |
| Statut | **Implémenté** |
| Complexité | Faible (environ 0,5 jour) |

## Histoire

En tant que personne qui copie le stockage,

je souhaite que la doc dise quoi copier avec les fichiers chiffrés,

afin qu’une sauvegarde de `var/shared` n’emporte ni la clé ni le clair.

## Description technique

Le dépôt n’a pas de script de sauvegarde. Cette story ajoute un paragraphe au README, pas une commande.

Le paragraphe dit :

- copier `var/shared` suffit pour les fichiers chiffrés ;
- ne pas y joindre `.env` ;
- ne pas y joindre `var/plain` ;
- ne pas y joindre `var/tasks`, qui peut contenir le clair d’un chiffrement à réessayer pendant 24 heures.

Pas de cron. Pas de changement du délai de `var/tasks`.

## Fichiers

| Fichier | Rôle |
|---|---|
| `README.md` | Paragraphe de sauvegarde |

## Critères d'acceptation

**Given** le README,  
**When** on cherche la sauvegarde du stockage,  
**Then** il cite `var/shared`, et il écarte `.env`, `var/plain` et `var/tasks`.

## Cas limites

- Une sauvegarde de tout `var/` resterait trop large. Le paragraphe le dit, pour que « copier var » ne soit pas lu comme la consigne.

## Dépendances

Story 001 pour le nom `var/plain`. Le paragraphe peut être écrit dans le même changement.

## Definition of Done

- Le README porte ces quatre chemins.
- Aucune commande de sauvegarde n’est ajoutée.
