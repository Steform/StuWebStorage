# STORY-SEC-REPLAY-002 — Le code public n’est plus stocké en clair

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-REPLAY-002 |
| Epic | [EPIC-SEC-REPLAY](../epics/EPIC-SEC-REPLAY.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne (environ 1 jour, migration incluse) |

## Histoire

En tant que plateforme qui envoie un code de téléchargement public,

je souhaite que la colonne ne contienne pas ce code en clair,

afin qu’une copie de la ligne ne suffise pas à le rejouer.

## Description technique

`PublicDownloadChallenge::$totpCode` est une chaîne d’au plus 16 caractères, comparée par `hash_equals` dans `verify()` et `verifyTotpCodeOnly()`. `resend()` remplace cette chaîne.

Les nouveaux enregistrements et les renvois stockent `password_hash($code, PASSWORD_DEFAULT)`. La comparaison de ces lignes passe par `password_verify`. Une ligne dont la valeur ne ressemble pas à un hash PHP (`$2y$`, `$2a$`, `$2b$`, `$argon2`) reste comparée par `hash_equals`, jusqu’à expiration. Pas de mise à jour de masse.

La colonne passe à une longueur suffisante pour un hash (255). Migration Doctrine. Les défis en clair déjà expirés peuvent rester tels quels.

`attemptCount` ne change pas de règle dans cette story. Le plafond est [STORY-SEC-LOGIN-004](./STORY-SEC-LOGIN-004.md).

## Fichiers

| Fichier | Rôle |
|---|---|
| `src/Entity/PublicDownloadChallenge.php` | Hash à l’écriture, `password_verify` ou `hash_equals` à la lecture |
| `migrations/` | Élargir `totp_code` |
| Test unitaire du défi | Clair historique accepté, nouveau hash accepté, clair absent de la colonne après création |

## Critères d'acceptation

**Given** un défi créé après la story,  
**When** on lit la colonne,  
**Then** elle ne contient pas les 6 chiffres, et le bon code vérifie encore.

**Given** une ligne ancienne qui contient encore les 6 chiffres et qui n’est pas expirée,  
**When** le bon code est envoyé,  
**Then** la vérification réussit.

**Given** un hash,  
**When** le code est faux,  
**Then** la vérification échoue.

## Cas limites

- `resend()` réécrit un hash, pas le nouveau clair.
- Le hash ne tient pas dans 16 caractères : la migration est livrée avec le code.

## Dépendances

Story 001 pour le second `verify()` déjà faux. Ne pas porter le plafond d’essais ici.

## Definition of Done

- Les nouveaux codes publics sont des hash.
- Un défi en clair non expiré se lit encore.
- Aucun plafond d’essais n’est ajouté dans cette story.
