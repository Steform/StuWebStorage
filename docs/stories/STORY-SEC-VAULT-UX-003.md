# STORY-SEC-VAULT-UX-003 — Ouvrir un coffre déjà créé

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-VAULT-UX-003 |
| Epic | [EPIC-SEC-VAULT-UX](../epics/EPIC-SEC-VAULT-UX.md) |
| Statut | **Proposé** |
| Complexité | Faible |

## Histoire

En tant que personne qui a déjà un coffre,

je veux taper mon secret, ou ma clé de secours si je l’ai perdu,

afin d’ouvrir sans repasser par l’empreinte des scripts.

## Description technique

Même modale, autre écran. Pas d’étape 2 : la clé de secours n’est pas régénérée.

- Titre : tape ton secret.
- Un champ. Bouton **Ouvrir**, inactif si le champ est vide.
- Lien **Je l’ai perdu** : affiche le champ de la clé de secours à la place du secret. Bouton **Ouvrir** sur cette clé.
- Lien pour revenir au secret.
- **Plus tard** ferme. Rouvrir réaffiche cet écran, champ vide.
- Pas d’empreinte sur cet écran.
- Mauvais secret : le message d’erreur existant, la modale reste ouverte.

## Fichiers

| Fichier | Rôle |
|---|---|
| `templates/files/index.html.twig` | Écran d’ouverture |
| `public/js/zk-vault.js` | Secret ou clé de secours |
| `translations/messages.*.yaml` | Textes |

## Critères d'acceptation

**Given** un coffre déjà créé,  
**When** la modale s’ouvre,  
**Then** un seul champ secret est visible, sans empreinte.

**Given** **Je l’ai perdu**,  
**When** on clique,  
**Then** le champ de la clé de secours remplace le secret.

**Given** un secret correct,  
**When** on clique **Ouvrir**,  
**Then** la modale se ferme et le coffre est ouvert.

**Given** un secret incorrect,  
**When** on clique **Ouvrir**,  
**Then** la modale reste et un message d’erreur s’affiche.

## Cas limites

- Champ vide : **Ouvrir** inactif.
- **Plus tard** ne détruit pas le coffre.

## Dépendances

Aucune sur 001. Le même fichier JS que 001 et 002.

## Definition of Done

- Ouvrir ne dépend pas de la case d’empreinte.
- La clé de secours n’apparaît que via **Je l’ai perdu**.
