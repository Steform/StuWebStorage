# STORY-SEC-VAULT-KEEP-003 — Effacer à la déconnexion

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-VAULT-KEEP-003 |
| Epic | [EPIC-SEC-VAULT-KEEP](../epics/EPIC-SEC-VAULT-KEEP.md) |
| Statut | **Implémenté** |
| Complexité | Faible |

## Histoire

En tant que personne qui se déconnecte,

je veux que ce navigateur oublie la clé du coffre,

afin que la prochaine visite redemande le secret.

## Description technique

La déconnexion pose déjà le cookie `RMCLEAR`. `public/js/remember-proof.js` le voit et retire `rm-proof`. Au même endroit, retirer la clé de coffre écrite par la story 002, pour l’identifiant concerné ou toute valeur de coffre de cette origine s’il n’y a qu’une entrée.

Ne pas retirer la clé sur une page anonyme qui n’a pas `RMCLEAR`. Le remember-me du compte charge d’abord une page sans session, puis la restaure. Effacer à ce moment-là ferait retaper le secret à chaque réouverture du navigateur.

Un changement de mot de passe du compte ne passe pas par ce cookie. Il n’efface pas la clé. La prochaine déconnexion l’efface.

## Fichiers

| Fichier | Rôle |
|---|---|
| `public/js/remember-proof.js` | Retirer la clé du coffre quand `RMCLEAR` est présent |

## Critères d'acceptation

**Given** une clé retenue et une déconnexion,  
**When** la personne se reconnecte au même compte,  
**Then** la modale redemande le secret.

**Given** une clé retenue, le remember-me du compte, et le navigateur fermé puis rouvert,  
**When** la session revient sans `RMCLEAR`,  
**Then** la clé est encore là et la modale ne s’ouvre pas.

## Cas limites

- `RMCLEAR` sans clé de coffre : la déconnexion du compte se comporte comme aujourd’hui.
- Deux comptes : la déconnexion retire la clé retenue, pas seulement celle du dernier identifiant si une seule entrée est prévue par la story 002.

## Dépendances

[STORY-SEC-VAULT-KEEP-002](./STORY-SEC-VAULT-KEEP-002.md).

## Definition of Done

- Se déconnecter redemande le secret du coffre.
- Rouvrir le navigateur sans se déconnecter ne le redemande pas.
