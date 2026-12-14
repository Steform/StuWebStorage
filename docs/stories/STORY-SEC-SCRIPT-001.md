# STORY-SEC-SCRIPT-001 — Le navigateur hash les scripts reçus

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-SCRIPT-001 |
| Epic | [EPIC-SEC-SCRIPT](../epics/EPIC-SEC-SCRIPT.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne |

## Histoire

En tant que personne qui va saisir le secret du coffre,

je souhaite voir l’empreinte des scripts que cet onglet a réellement chargés,

afin de ne pas comparer un hash calculé par le serveur qui me les envoie.

## Description technique

Retirer `ZkVaultController::scriptFingerprint()` et le champ `scriptSha256` de `GET /account/zk-vault`.

Dans `public/js/zk-vault.js`, avant d’activer les champs : `fetch` des trois URLs, dans cet ordre, mêmes octets que le navigateur exécute :

1. `js/vendor/hash-wasm-argon2-4.12.0.js`
2. `js/zk01.js`
3. `js/zk-vault.js`

Concaténer les corps. SHA-256 hexadécimal via WebCrypto (`crypto.subtle.digest`). Afficher ce hex dans `[data-zk-fingerprint]`.

Un `fetch` qui échoue, un corps vide, ou un digest qui n’aboutit pas : la zone d’empreinte reste vide et le message `zk.vault.fingerprint_missing` s’affiche. Ne pas retomber sur une valeur venue du JSON.

Le texte `zk.vault.fingerprint` dit que cette valeur est celle des scripts reçus, à comparer avec la release lue hors de ce site. Il ne dit pas que l’instance a calculé une preuve.

## Fichiers

| Fichier | Rôle |
|---|---|
| `src/Controller/ZkVaultController.php` | Plus de hash disque, plus de `scriptSha256` |
| `public/js/zk-vault.js` | Digest des trois réponses |
| `templates/files/index.html.twig` | Le nœud `[data-zk-fingerprint]` ne reçoit pas de hash serveur |
| `translations/messages.*.yaml` | Libellé : empreinte des scripts reçus |

## Critères d'acceptation

**Given** les trois scripts se chargent,  
**When** la modale s’ouvre,  
**Then** le hex affiché est le SHA-256 de leur concaténation, calculé dans l’onglet, et le JSON du coffre ne contient pas `scriptSha256`.

**Given** un des trois `fetch` échoue,  
**When** la modale s’ouvre,  
**Then** aucun hex n’est affiché et le secret reste désactivé.

## Cas limites

- Les query strings de cache (`?v=`) ne font pas partie du corps hashé. Seul le corps de la réponse compte.
- `zk-vault.js` se hash lui-même : le fetch relit l’URL servie, pas le source déjà évalué. Les deux doivent être le même fichier. Un écart est un échec de chargement, pas un hash partiel.

## Dépendances

Aucune. La story 003 branche la case sur cette valeur.

## Definition of Done

- `scriptFingerprint()` n’existe plus.
- Un test interdit `scriptSha256` dans la réponse JSON et dans le contrôleur.
