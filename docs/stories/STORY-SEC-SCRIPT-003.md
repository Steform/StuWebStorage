# STORY-SEC-SCRIPT-003 — Pas de secret sans comparaison

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-SCRIPT-003 |
| Epic | [EPIC-SEC-SCRIPT](../epics/EPIC-SEC-SCRIPT.md) |
| Statut | **Implémenté** |
| Complexité | Faible |

## Histoire

En tant que personne devant le coffre,

je ne veux pas pouvoir saisir le secret tant que l’empreinte des scripts reçus n’est pas affichée et que je n’ai pas confirmé l’avoir comparée à la release,

afin qu’un hash absent ou non lu ne débloque pas le coffre.

## Description technique

Dans la modale `#zk-vault-modal` :

- Une case, décochée, libellé du type : l’empreinte affichée est la même que celle de la release lue hors de ce site.
- Secret, code de récupération et bouton créer / ouvrir : désactivés tant que le hex de la story 001 est vide **ou** que la case est décochée.
- Décocher désactive à nouveau. Fermer la modale décoche. Rien n’est écrit en `localStorage`, cookie ou session pour sauter cette étape.
- `POST /account/zk-vault` ne change pas : il refuse toujours le secret en clair. Le blocage est dans la page, avant l’envoi de l’enveloppe.

Le flux « Plus tard » reste : on peut fermer sans créer le coffre. Rouvrir redemande la comparaison.

## Fichiers

| Fichier | Rôle |
|---|---|
| `templates/files/index.html.twig` | Case et libellé |
| `public/js/zk-vault.js` | Garde sur le secret et le submit |
| `translations/messages.*.yaml` | `zk.vault.fingerprint_compared` |

## Critères d'acceptation

**Given** une empreinte affichée et la case décochée,  
**When** on tente de créer ou d’ouvrir le coffre,  
**Then** aucun `POST /account/zk-vault` de création ne part, et le secret n’est pas dérivé.

**Given** la case cochée puis la modale fermée,  
**When** on la rouvre,  
**Then** la case est décochée et le secret est de nouveau désactivé.

**Given** l’empreinte vide,  
**When** on coche la case,  
**Then** le secret reste désactivé.

## Cas limites

- Godview : pas de modale coffre (`adminContext`). Cette story ne l’ajoute pas.
- Page publique : pas de saisie du secret de coffre. La case n’y est pas requise.

## Dépendances

[STORY-SEC-SCRIPT-001](./STORY-SEC-SCRIPT-001.md) et [STORY-SEC-SCRIPT-002](./STORY-SEC-SCRIPT-002.md).

## Definition of Done

- Les trois champs restent inactifs sans hex et sans case.
- Aucune persistance de la confirmation.
