# STORY-SEC-SCRIPT-004 — Filet de tests et clôture checklist

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-SCRIPT-004 |
| Epic | [EPIC-SEC-SCRIPT](../epics/EPIC-SEC-SCRIPT.md) |
| Statut | **Implémenté** |
| Complexité | Faible |

## Histoire

En tant qu’équipe,

je souhaite des tests qui interdisent le retour du hash calculé par l’instance,

afin que le trou critique de `docs/todo.md` ne se rouvre pas en silence.

## Description technique

Tests, sans navigateur :

| Id | Cas |
|---|---|
| S1 | `ZkVaultController` ne contient plus `scriptSha256` ni un hash des fichiers `public/js` |
| S2 | Le template de la modale n’imprime pas un hash serveur dans `[data-zk-fingerprint]` |
| S3 | `zk-vault.js` calcule un digest (`crypto.subtle.digest`) et refuse d’activer le secret sans la case |
| S4 | La commande de la story 002, sur les trois fichiers du dépôt, produit 64 hex |

Suite : `tests/Unit/Security/ZkVaultScriptFingerprintFiletTest.php`.

À la fin du code, pas à la fin de cette story écrite :

- `docs/epics/EPIC-SEC-SCRIPT.md` passe à **Implémenté**
- `docs/epics/README.md`, ligne SEC-SCRIPT
- `docs/todo.md`, trou « Empreinte des scripts », **Fait**, avec la date du code

## Critères d'acceptation

**Given** la suite ciblée S1–S4,  
**When** PHPUnit,  
**Then** elle est verte.

**Given** un patch qui remet `hash('sha256'` des scripts dans le contrôleur,  
**When** S1 tourne,  
**Then** il échoue.

## Hors périmètre

- Test navigateur de la case. La story 003 le décrit ; S3 fige le garde dans le source.
- Deuxième audit du score 49/100.

## Dépendances

Stories 001, 002 et 003.

## Definition of Done

- S1 à S4 existent et passent.
- La checklist ne dit **Fait** qu’après ce code.
