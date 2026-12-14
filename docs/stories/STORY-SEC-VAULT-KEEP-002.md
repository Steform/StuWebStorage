# STORY-SEC-VAULT-KEEP-002 — Garder la clé ouverte

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-VAULT-KEEP-002 |
| Epic | [EPIC-SEC-VAULT-KEEP](../epics/EPIC-SEC-VAULT-KEEP.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne |

## Histoire

En tant que personne qui a coché **Retenir sur cet appareil**,

je veux fermer le navigateur et le rouvrir sans retaper le secret du coffre,

afin de ne le saisir qu’une fois sur cet appareil.

## Description technique

Après un déverrouillage réussi, ou après **Terminer** d’une création, si `data-zk-keep` est cochée : écrire dans `localStorage` la clé déjà ouverte, 32 octets, encodée comme la clé de secours (`base64url`). Clé de stockage liée à l’identifiant du compte affiché sur la page Fichiers (`data-files-admin-session-user-id` ou un attribut équivalent déjà rendu pour l’utilisateur connecté).

Le secret tapé dans les champs n’est pas écrit. L’empreinte des scripts non plus. L’enveloppe reste lue par `GET /account/zk-vault`.

Au chargement de la page Fichiers, avant d’ouvrir la modale : si la valeur de ce compte fait 32 octets, `setVaultKey` puis `openIdentity` avec l’enveloppe reçue, et la modale reste fermée. Valeur absente, trop courte, ou d’un autre compte : on l’ignore et la modale s’ouvre comme aujourd’hui.

Case décochée au moment où le coffre s’ouvre : `removeItem` pour ce compte. **Annuler** sur l’étape 2 retire aussi la valeur, le coffre venant d’être abandonné.

`tests/Functional/Security/ZkVaultScriptFingerprintContractTest.php` interdit aujourd’hui tout `localStorage` dans `zk-vault.js`. Le resserrer : `localStorage` est permis pour cette clé de coffre, et le test échoue si le script écrit la valeur d’un champ secret (`data-zk-secret`, `data-zk-secret-new`) dans `localStorage`. `remember-proof.js` et sa clé `rm-proof` ne changent pas.

Godview : le script ne restaure pas la clé.

## Fichiers

| Fichier | Rôle |
|---|---|
| `public/js/zk-vault.js` | Écrire, relire, ignorer une mauvaise valeur |
| `templates/files/index.html.twig` | Identifiant du compte lisible par le script, s’il ne l’est pas déjà |
| `tests/Functional/Security/ZkVaultScriptFingerprintContractTest.php` | Filet resserré |

## Critères d'acceptation

**Given** la case cochée et un coffre ouvert,  
**When** on recharge la page Fichiers du même compte,  
**Then** la modale ne s’ouvre pas et les fichiers protégés se déchiffrent.

**Given** la case décochée,  
**When** on recharge,  
**Then** la modale redemande le secret et `localStorage` n’a plus la clé de ce compte.

**Given** la clé du compte A,  
**When** le compte B ouvre la page Fichiers sur le même navigateur,  
**Then** la modale de B s’ouvre et la clé de A n’est pas posée en mémoire.

## Cas limites

- Valeur illisible ou pas 32 octets : modale, pas d’erreur bloquante ailleurs.
- **Annuler** après une création : pas de clé gardée.
- Compte non connecté : la clé seule n’affiche pas les fichiers. Cette story ne restaure rien hors de la page Fichiers authentifiée.
- Godview : pas de reprise.

## Dépendances

[STORY-SEC-VAULT-KEEP-001](./STORY-SEC-VAULT-KEEP-001.md).

## Definition of Done

- Fermer puis rouvrir le navigateur, compte toujours connecté, ne redemande pas le secret.
- Le secret tapé n’est pas dans `localStorage`.
