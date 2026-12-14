# STORY-SEC-VAULT-UX-004 — Vérification optionnelle et filet

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-VAULT-UX-004 |
| Epic | [EPIC-SEC-VAULT-UX](../epics/EPIC-SEC-VAULT-UX.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne |

## Histoire

En tant que personne qui veut seulement créer ou ouvrir son coffre,

je ne veux pas être bloqué par l’empreinte des scripts,

afin que cette vérification reste un choix, pas une étape.

## Description technique

Retirer de l’écran principal de `#zk-vault-modal` le paragraphe d’empreinte, le `<code data-zk-fingerprint>` et la case `data-zk-fingerprint-compared`.

`zk-vault.js` ne désactive plus le secret, la clé de secours ni le bouton parce que la case est décochée ou parce que l’empreinte est vide. `comparisonReady()` ne garde plus le chemin principal.

Un lien en bas de la modale : **Vérifier cette page (optionnel)**. Il ouvre une seconde modale :

- l’empreinte calculée comme aujourd’hui (SHA-256 des trois scripts reçus) ;
- une phrase : compare ce code avec la ligne de ta version, lue ailleurs que sur ce site ;
- un lien **Aide**, `target="_blank"`.

Cette seconde modale ne coche rien, n’enregistre rien, et ne débloque rien : le chemin principal n’est pas verrouillé.

Les pages d’aide des stories 001 et 002 sont livrées ici si elles ne le sont pas encore : secret, clé de secours, vérification optionnelle. Textes courts. Traductions `messages.fr.yaml`, `en`, `de`, `lt`, `no`.

Le filet `tests/Unit/Security/ZkVaultScriptFingerprintFiletTest.php` (S3) qui exige la case avant le secret est réécrit : la case n’est plus sur l’écran principal ; le secret de l’étape 1 n’est pas désactivé par l’empreinte. S1, S2 et S4 de [EPIC-SEC-SCRIPT](../epics/EPIC-SEC-SCRIPT.md) restent : PHP ne publie pas `scriptSha256`, l’empreinte affichée dans la seconde modale est celle des octets reçus, la commande de release ne change pas.

Le trou `docs/todo.md` « Modale coffre trop technique » passe à **Fait** seulement quand ce code et les stories 001 à 003 sont là.

## Fichiers

| Fichier | Rôle |
|---|---|
| `templates/files/index.html.twig` | Lien et seconde modale |
| `public/js/zk-vault.js` | Plus de garde obligatoire |
| `translations/messages.*.yaml` | Lien et aide |
| `tests/Unit/Security/ZkVaultScriptFingerprintFiletTest.php` | S3 réécrit |

## Critères d'acceptation

**Given** l’étape 1 ou l’écran d’ouverture,  
**When** on lit la modale,  
**Then** l’empreinte et la case de comparaison n’y sont pas.

**Given** le lien optionnel,  
**When** on clique,  
**Then** une seconde modale montre l’empreinte reçue, et la première reste utilisable sans la fermer.

**Given** le filet S3,  
**When** PHPUnit,  
**Then** il échoue si le secret principal redevient désactivé tant que la case d’empreinte n’est pas cochée.

## Cas limites

- Empreinte impossible à calculer : la seconde modale le dit. L’étape 1 continue.
- Godview : pas de lien, pas de seconde modale.

## Dépendances

[STORY-SEC-VAULT-UX-001](./STORY-SEC-VAULT-UX-001.md), [002](./STORY-SEC-VAULT-UX-002.md) et [003](./STORY-SEC-VAULT-UX-003.md). Le calcul d’empreinte de [STORY-SEC-SCRIPT-001](./STORY-SEC-SCRIPT-001.md) est réutilisé, pas refait.

## Definition of Done

- Le public finit le coffre sans ouvrir la seconde modale.
- Le filet S3 décrit ce nouveau contrat.
- Le trou de `docs/todo.md` est **Fait** après le code, pas avant.
