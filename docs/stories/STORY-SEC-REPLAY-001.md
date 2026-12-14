# STORY-SEC-REPLAY-001 — Un secret déjà consommé ne se rejoue pas

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-REPLAY-001 |
| Epic | [EPIC-SEC-REPLAY](../epics/EPIC-SEC-REPLAY.md) |
| Statut | **Implémenté** |
| Complexité | Faible (environ 0,5 jour, tests inclus) |

## Histoire

En tant que plateforme qui a déjà accepté un code ou un jeton,

je souhaite qu’un second envoi du même secret échoue,

afin qu’une copie faite après le succès ne rouvre pas l’action.

## Description technique

Le comportement visé est déjà celui du code pour les cas ci-dessous. Cette story le fige par des tests. Si un cas accepte encore un second succès, le correctif se fait dans la méthode qui devrait déjà consommer, pas dans un nouveau service.

| Cas | Attendu |
|---|---|
| `TotpChallengeService::validateLoginChallenge()` une deuxième fois avec le même code | `false`, ligne `consumedAt` non nulle |
| Code de login d’avant `resendLoginChallenge()` | `false` ; seul le nouveau code passe |
| `PasswordResetRequest` déjà `consume()` | la fin de reset refuse |
| `UserInvitationToken` déjà `consume()` | l’activation refuse |
| `PublicDownloadChallenge::verify()` puis un second `verify()` avec le même code | `false` |
| `preAuthToken` alors que le défi est `verified` | `verifySharePassword()` répond `download.share_password.preauth_invalid` |

Le renvoi de login remplace le hash sur la même entité. Le test ne doit pas exiger une nouvelle ligne.

## Fichiers

| Fichier | Rôle |
|---|---|
| `src/Service/Auth/TotpChallengeService.php` | Seulement si le second succès passe encore |
| `src/Controller/PublicDownloadController.php` | Seulement si le pré-auth passe encore sur un défi vérifié |
| `tests/Unit/Service/Auth/` ou le test fonctionnel le plus proche déjà présent | Filet des cinq cas |

## Critères d'acceptation

**Given** un code de login accepté,  
**When** le même code est renvoyé,  
**Then** la validation échoue.

**Given** un renvoi de code de login,  
**When** l’ancien code est envoyé,  
**Then** il échoue et le nouveau réussit une seule fois.

**Given** un reset, une invitation, un code public ou un pré-auth déjà utilisés,  
**When** on les présente à nouveau,  
**Then** l’action est refusée.

## Cas limites

- Défi expiré : déjà refusé, le test n’a pas à le réécrire.
- Mauvais code : ne consomme pas le défi de login. C’est la story login 002 qui ajoute ce plafond.

## Dépendances

Aucune. Ne pas modifier `rate_limiter.yaml`.

## Definition of Done

- Les cas du tableau sont verts.
- Aucun limiteur d’essais n’est ajouté dans cette story.
