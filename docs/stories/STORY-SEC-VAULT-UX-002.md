# STORY-SEC-VAULT-UX-002 — Ranger la clé de secours

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-VAULT-UX-002 |
| Epic | [EPIC-SEC-VAULT-UX](../epics/EPIC-SEC-VAULT-UX.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne |

## Histoire

En tant que personne qui vient de choisir un secret,

je veux voir la clé de secours et confirmer que je l’ai rangée,

afin de ne pas finir la création sans l’avoir eue sous les yeux.

## Description technique

Étape 2, après **Continuer** de la story 001. La création (`POST /account/zk-vault`) a lieu au moment où la clé est prête à être montrée, ou juste avant l’affichage : le secret en clair ne part toujours pas. Si l’appel échoue, on reste sur l’étape 2 avec le message d’erreur déjà prévu, et **Terminer** ne ferme pas.

Textes :

- Titre : note cette clé. Tu n’en auras qu’une seule.
- La clé en clair, bouton **Copier**.
- Une phrase : sans le secret et sans cette clé, les fichiers protégés sont perdus. Même pour l’administrateur.
- Case décochée : « Je l’ai copiée et rangée en lieu sûr. »
- **Terminer** inactif tant que la case est décochée.
- Pas de **Plus tard**.
- **Annuler** supprime le coffre qui vient d’être créé s’il l’a été, et ferme. On ne laisse pas un coffre dont la personne n’a pas confirmé avoir vu la clé.
- Lien **Aide**, `target="_blank"` : la ranger sur papier ou dans un gestionnaire de mots de passe, pas dans un e-mail.

La case n’est pas enregistrée. Fermer la modale autrement qu’avec **Terminer** ou **Annuler** n’est pas possible (`backdrop` statique, pas de Échap).

## Fichiers

| Fichier | Rôle |
|---|---|
| `templates/files/index.html.twig` | Étape 2, déjà amorcée par `data-zk-recovery-box` |
| `public/js/zk-vault.js` | Copier, case, Terminer, Annuler |
| `translations/messages.*.yaml` | Textes |
| Page d’aide | Lien **Aide** |

## Critères d'acceptation

**Given** l’étape 2 avec la clé affichée et la case décochée,  
**When** on regarde le pied de modale,  
**Then** **Terminer** est inactif et **Plus tard** est absent.

**Given** la case cochée,  
**When** on clique **Terminer**,  
**Then** la modale se ferme et le coffre est en place.

**Given** **Annuler**,  
**When** on clique,  
**Then** aucun coffre utilisable ne reste pour ce compte.

## Cas limites

- Échec du `POST` : la clé n’est pas montrée comme définitive, ou l’erreur s’affiche et **Terminer** ne ferme pas.
- La clé n’est pas réaffichée à la visite suivante.

## Dépendances

[STORY-SEC-VAULT-UX-001](./STORY-SEC-VAULT-UX-001.md).

## Definition of Done

- On ne termine pas sans avoir coché.
- Annuler ne laisse pas un coffre orphelin.
