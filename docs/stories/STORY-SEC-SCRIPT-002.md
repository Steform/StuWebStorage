# STORY-SEC-SCRIPT-002 — Publier l’empreinte avec la release

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-SCRIPT-002 |
| Epic | [EPIC-SEC-SCRIPT](../epics/EPIC-SEC-SCRIPT.md) |
| Statut | **Implémenté** |
| Complexité | Faible |

## Histoire

En tant que personne qui compare l’empreinte affichée dans l’onglet,

je souhaite une valeur de référence publiée avec la release du dépôt, ailleurs que sur l’instance,

afin d’avoir quelque chose à comparer qui ne suit pas un script remplacé.

## Description technique

Même lot, même ordre, même SHA-256 que la story 001 :

1. `public/js/vendor/hash-wasm-argon2-4.12.0.js`
2. `public/js/zk01.js`
3. `public/js/zk-vault.js`

Une commande du dépôt, lancée au moment de la release et pas par l’application en ligne, écrit une ligne `zk-scripts.sha256` : le hex, une espace, le nom du lot. Cette ligne va dans la description de la release (forge), pas dans `public/`, pas dans un template, pas dans une réponse HTTP de l’instance.

Le README sécurité dit où lire cette ligne (la release du tag déployé) et que l’ouvrir sur l’instance ne compte pas.

La page du coffre nomme cette source (« la release du dépôt, lue hors de ce site »). Elle n’embarque pas le hex attendu. Elle ne le télécharge pas.

## Fichiers

| Fichier | Rôle |
|---|---|
| Commande ou script de release | Produit `zk-scripts.sha256` hors runtime |
| `README.md` | Où lire l’empreinte, et où ne pas la lire |

## Critères d'acceptation

**Given** les trois fichiers d’une release,  
**When** on lance la commande sur cet arbre,  
**Then** le hex est celui que le navigateur de la story 001 affiche pour les mêmes octets.

**Given** l’instance qui tourne,  
**When** on cherche le hex de référence dans ses réponses et dans `public/`,  
**Then** il n’y est pas.

## Cas limites

- Un fichier du lot modifié après le tag : l’empreinte de release et l’empreinte de l’onglet divergent. C’est le signal attendu. On ne « resynchronise » pas l’affichage sur le disque de l’instance.
- Deux tags : chaque release a la sienne. L’onglet ne choisit pas le tag. La personne ouvre la release qu’elle a décidé d’installer.

## Dépendances

[STORY-SEC-SCRIPT-001](./STORY-SEC-SCRIPT-001.md) pour l’ordre et l’algorithme. La commande peut être écrite en parallèle si elle reprend le tableau de l’épic.

## Definition of Done

- La commande est reproductible sur un arbre propre.
- Le README dit que la source de vérité est la release, pas l’instance.
