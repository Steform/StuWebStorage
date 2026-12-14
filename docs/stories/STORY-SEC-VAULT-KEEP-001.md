# STORY-SEC-VAULT-KEEP-001 — La case et la phrase

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-VAULT-KEEP-001 |
| Epic | [EPIC-SEC-VAULT-KEEP](../epics/EPIC-SEC-VAULT-KEEP.md) |
| Statut | **Implémenté** |
| Complexité | Faible |

## Histoire

En tant que personne qui ouvre son coffre,

je veux voir une case décochée et une phrase courte,

afin de savoir que retenir le coffre sur cet appareil laisse quelqu’un d’autre le lire sans le secret.

## Description technique

Case `data-zk-keep` dans `#zk-vault-modal`, décochée à chaque affichage.

- Étape 1 de la création, sous les deux champs.
- Écran d’ouverture, sous le champ secret.

Texte de la case : **Retenir sur cet appareil**.

Phrase visible sans avoir à ouvrir l’aide : « Sur cet appareil, le coffre s'ouvrira tout seul tant que tu es connecté. Quelqu'un qui utilise ce navigateur pourra lire tes fichiers protégés sans le secret. »

Cocher n’envoie rien. Cette story ne touche pas `localStorage`. Godview n’a pas la modale, donc pas la case.

Traductions `messages.fr.yaml`, `en`, `de`, `lt`, `no`.

## Fichiers

| Fichier | Rôle |
|---|---|
| `templates/files/index.html.twig` | Case et phrase |
| `translations/messages.*.yaml` | Textes |

## Critères d'acceptation

**Given** l’étape 1 ou l’écran d’ouverture,  
**When** la modale s’affiche,  
**Then** la case est décochée et la phrase est lisible.

**Given** la case cochée,  
**When** on regarde les requêtes,  
**Then** aucun champ nouveau n’est posté.

## Cas limites

- Rouvrir la modale la remet décochée. L’état gardé est l’affaire de la story 002.
- Godview : pas de case.

## Dépendances

Aucune. L’écran d’ouverture de [STORY-SEC-VAULT-UX-003](./STORY-SEC-VAULT-UX-003.md) peut encore être l’écran actuel : la case se pose dessus.

## Definition of Done

- La phrase est dans la modale, pas seulement dans une page d’aide.
- La case ne garde encore rien.
