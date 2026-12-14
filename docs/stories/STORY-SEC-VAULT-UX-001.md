# STORY-SEC-VAULT-UX-001 — Choisir le secret

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-VAULT-UX-001 |
| Epic | [EPIC-SEC-VAULT-UX](../epics/EPIC-SEC-VAULT-UX.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne |

## Histoire

En tant que personne qui n’a pas encore de coffre,

je veux choisir un secret et le retaper, avec une consigne courte,

afin de créer le coffre sans comprendre ce qu’est une empreinte.

## Description technique

Étape 1 de `#zk-vault-modal` quand aucun coffre n’existe. L’empreinte et sa case ne sont pas sur cet écran (story 004). Le secret n’est pas désactivé à cause d’elles.

Textes, niveau débutant :

- Titre : choisir un secret pour les fichiers protégés.
- Une phrase : ce n’est pas le mot de passe du compte. Ne le dis à personne.
- Consigne : au moins 12 caractères. Mieux avec des lettres, des chiffres et un signe.
- Deux champs mot de passe : le secret, puis « retape-le ».
- **Continuer** inactif si moins de 12 caractères ou si les deux champs diffèrent.
- **Plus tard** ferme sans créer.
- Lien **Aide**, `target="_blank"`, vers une page du site qui répète ces trois idées, pas plus.

Rien n’est envoyé tant que **Continuer** n’a pas été cliqué. Le clic ne fait pas encore le `POST` : il passe à l’étape 2 (story 002).

## Fichiers

| Fichier | Rôle |
|---|---|
| `templates/files/index.html.twig` | Étape 1 |
| `public/js/zk-vault.js` | Longueur, égalité, pas de garde d’empreinte sur cet écran |
| `translations/messages.*.yaml` | Textes |
| Page d’aide (Twig + route) | Lien **Aide** |

## Critères d'acceptation

**Given** deux secrets différents ou un secret de 11 caractères,  
**When** l’étape 1 est affichée,  
**Then** **Continuer** est inactif.

**Given** le même secret de 12 caractères dans les deux champs,  
**When** on clique **Continuer**,  
**Then** l’étape 2 s’affiche et aucun coffre n’est encore enregistré.

**Given** **Plus tard**,  
**When** on clique,  
**Then** la modale se ferme et le coffre n’existe pas.

## Cas limites

- Godview : pas de modale.
- Coller le même secret dans les deux champs est accepté.

## Dépendances

Aucune. L’étape 2 est la story 002.

## Definition of Done

- Le public peut passer l’étape 1 sans voir l’empreinte.
- **Continuer** refuse un secret trop court ou mal recopié.
