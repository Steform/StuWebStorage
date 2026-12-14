# STORY-SEC-SESSION-003 — Incrémenter la version sur chaque écriture de mot de passe

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-SESSION-003 |
| Epic | [EPIC-SEC-SESSION](../epics/EPIC-SEC-SESSION-PASSWORD.md) |
| Statut | **Implémenté** |
| Complexité | Faible à moyenne |

## Histoire

En tant que propriétaire d'un compte,

je veux que chaque parcours qui modifie réellement mon mot de passe révoque les authentifications antérieures,

afin qu'un chemin secondaire ne conserve pas une session ou un cookie.

## Description technique

Les écritures de hash trouvées dans `src/` :

| Méthode | Aujourd'hui |
|---|---|
| `ProfileUpdateService::confirmPasswordChange()` | `setPassword()` puis `bumpSessionVersion()`, une fois, après contrôle du mot de passe courant et du TOTP, dans le même `flush`. Révoque les appareils de confiance. |
| `UserPasswordResetService::completePasswordReset()` | Idem, après jeton actif et compte actif. Consomme le jeton, révoque les appareils, remet `passwordResetRequired` à faux. |
| `UserInvitationService::activateInvitation()` | `setPassword()` sans `bumpSessionVersion()`. |
| `UserInvitationService::inviteUser()` | `setPassword()` d'un aléa à la création. Version initiale `1`. |
| `SetupController` (POST) | `setPassword()` sans incrément, pour un admin nouveau ou un admin existant non confirmé. |
| `UserManagementService::forcePasswordReset()` | Ne change pas le hash. Le changement ultérieur passe par `completePasswordReset()`. |

Ajouter sur `User` une méthode, par exemple `replacePasswordHash(string $hash): void`, qui affecte le hash puis incrémente `sessionVersion` d'un. Les parcours qui remplacent un mot de passe déjà associé au compte l'appellent et ne rappellent pas `bumpSessionVersion()`.

Pas de listener Doctrine `preUpdate` sur le mot de passe : il s'ajouterait à l'incrément explicite et se déclencherait aussi à la création.

Règles par parcours :

- `confirmPasswordChange()` : `replacePasswordHash()` seulement après les contrôles existants. Conserver `revokeAll()` et un seul `flush`. Une clé d'erreur retourne avant toute écriture.
- `completePasswordReset()` : `replacePasswordHash()` seulement quand le jeton actif et le compte actif sont établis. Conserver consommation, `revokeAll()`, drapeau et un seul `flush`. Jeton vide, expiré, consommé ou compte inactif : retour `null`, version inchangée.
- `activateInvitation()` : `replacePasswordHash()` sur succès, à la place de `setPassword()`. Jeton invalide : aucun écrit. Révoquer les appareils de confiance de cet utilisateur par le même `TrustedDeviceAdminService::revokeAll()` que les deux autres parcours, pour qu'une activation ne laisse pas un saut de second facteur.
- `inviteUser()` : garder `setPassword()`. Aucun incrément. Le compte n'a pas encore de session.
- `SetupController` : compte nouveau, `setPassword()`. Compte déjà en base dont le hash est remplacé, `replacePasswordHash()`.
- `forcePasswordReset()`, `invalidateActiveSessions()`, `softDeleteUser()` : ne pas les faire passer par `replacePasswordHash()`.

CSRF, limiteurs, durée de vie des jetons et textes d'erreur existants restent dans les contrôleurs.

## Fichiers et composants

| Fichier | Rôle |
|---|---|
| `src/Entity/User.php` | `replacePasswordHash()`. |
| `src/Service/Profile/ProfileUpdateService.php` | Un incrément sur succès. |
| `src/Service/Auth/UserPasswordResetService.php` | Un incrément sur succès. |
| `src/Service/Auth/UserInvitationService.php` | Incrément à l'activation, pas à la création. |
| `src/Controller/SetupController.php` | Incrément seulement si l'utilisateur existait déjà. |
| `src/Service/Admin/UserManagementService.php` | Lecture seule pour cette story. |

## Critères d'acceptation

**Given** un utilisateur connecté qui confirme un changement avec mot de passe courant et TOTP valides,  
**When** `confirmPasswordChange()` retourne `null`,  
**Then** le hash est le nouveau mot de passe et `sessionVersion` a augmenté de 1 exactement.

**Given** un jeton de réinitialisation actif,  
**When** `completePasswordReset()` réussit,  
**Then** `sessionVersion` a augmenté de 1, le jeton est consommé, et un second appel avec le même jeton ne modifie plus le hash ni la version.

**Given** un jeton d'activation actif,  
**When** `activateInvitation()` réussit,  
**Then** `sessionVersion` a augmenté de 1.

**Given** une invitation en cours de création,  
**When** `inviteUser()` persiste le compte,  
**Then** `sessionVersion` reste la valeur initiale.

**Given** un TOTP faux, un mot de passe courant faux, un jeton expiré ou un mot de passe vide,  
**When** l'opération retourne une erreur,  
**Then** le hash et `sessionVersion` sont inchangés.

**Given** un succès,  
**When** on relit la version après le `flush`,  
**Then** elle n'a pas été incrémentée deux fois par la même opération.

## Tests automatisés attendus

La story 005 couvre le succès et l'échec sur le changement connecté et sur la réinitialisation. Un test unitaire ou fonctionnel ciblé couvre l'activation (incrément) et la création d'invitation (pas d'incrément). Les jetons gardent leurs règles d'usage : un jeton consommé ou expiré ne réinitialise pas.
