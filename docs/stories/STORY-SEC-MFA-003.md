# STORY-SEC-MFA-003 — Nettoyer les cookies Remember Me émis trop tôt

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-MFA-003 |
| Epic | [EPIC-SEC-MFA](../epics/EPIC-SEC-MFA-REMEMBER-ME.md) |
| Statut | **Implémenté** |
| Complexité | Faible (environ 0,5 jour) |

## Histoire

En tant que système d'authentification,

je souhaite effacer, sur la réponse qui ouvre le parcours du code e-mail, tout cookie `REMEMBERME` que le listener Symfony aurait encore écrit,

afin qu'un oubli d'activation du badge ne laisse pas un cookie valide dans cette réponse.

## Description technique

La story 001 désactive le badge à la priorité -48. `RememberMeListener` (-64) efface puis ne recrée pas. Cette story ajoute un second verrou, après ce listener.

`clearRememberMeCookie()` écrit un cookie d'effacement dans l'attribut `_security_remember_me_cookie`. `ResponseListener` envoie **cet** attribut, pas l'historique des valeurs. Le dernier écrit gagne. Un appel dans `onAuthenticationSuccess()` est trop tôt : le listener -64 réécrit l'attribut ensuite.

Subscriber sur `LoginSuccessEvent`, priorité **-80** (après -64, avant la copie du cookie sur la réponse au `kernel.response`) :

- même condition que la story 001 : `auth.totp_pending_user_id` > 0 et égal à l'identifiant de `LoginSuccessEvent::getUser()` lorsqu'il s'agit d'un `App\Entity\User` ;
- alors `RememberMeHandlerInterface::clearRememberMeCookie()`.

Ce second appel est volontaire même si -48 a déjà fonctionné. Il rend la réponse indépendante d'un badge resté activé.

Ce n'est pas une révocation serveur. `SignatureRememberMeHandler` ne stocke pas le jeton. Une copie du cookie déjà partie dans une réponse antérieure (login complet précédent, ou exploitation d'avant le déploiement) reste valide jusqu'à expiration ou changement de la propriété signée `password`. Cette story garantit seulement le contenu de la réponse du mot de passe en cours.

Ne pas effacer la session PHP. Ne pas se contenter de retirer `auth.totp_remember`. Ne pas appeler `clearRememberMeCookie()` sur `LoginFailureEvent` : `RememberMeListener::clearCookie()` le fait déjà.

Effet de bord assumé, identique au listener Symfony actuel dès que le badge est présent : le navigateur qui vient de réussir le mot de passe reçoit un `Set-Cookie` d'effacement. Un ancien `REMEMBERME` légitime est retiré de **ce** navigateur jusqu'à ce que la story 002 le recrée après le code, si la case était cochée. Une copie hors navigateur de cet ancien cookie n'est pas tuée.

## Fichiers et composants

| Fichier | Rôle |
|---|---|
| Le subscriber de la story 001, ou un second subscriber dédié | Priorité -80 uniquement pour l'effacement. Ne pas fusionner -48 et -80 dans une seule priorité. |
| `RememberMeHandlerInterface::clearRememberMeCookie()` | Effacement navigateur via l'attribut de requête. |
| `RememberMeListener` | Reste à -64. Ne pas le copier. |

Séparer les deux priorités dans deux méthodes (ou deux subscribers) pour que l'ordre reste lisible : `disable()` à -48, `clearRememberMeCookie()` à -80.

## Critères d'acceptation

**Given** un login MFA avec `_remember_me=1` et la story 001 active,  
**When** la réponse de `POST /login/check` est produite,  
**Then** l'attribut final aboutit à un cookie d'effacement ou à l'absence de valeur signée, jamais à un `REMEMBERME` accepté par `RememberMeDetails::fromRawCookie()` puis par `SignatureRememberMeHandler::consumeRememberMeCookie()`.

**Given** un test qui force le badge à rester activé à la priorité -64 (simulation d'une régression de la story 001, par un listener de test à -60 qui rappelle `enable()`),  
**When** le MFA est en attente,  
**Then** la priorité -80 remplace quand même le cookie par un effacement. Ce test peut être unitaire sur le subscriber si le fonctionnel est trop lourd ; il doit exister sous une forme automatisée.

**Given** un succès de `RememberMeAuthenticator` sans drapeau MFA,  
**When** `LoginSuccessEvent` est émis,  
**Then** la priorité -80 n'appelle pas `clearRememberMeCookie()` et le renouvellement fait dans `processRememberMe()` reste sur la réponse.

**Given** un échec de mot de passe,  
**When** `LoginFailureEvent` est émis,  
**Then** seul le `clearCookie()` déjà enregistré par Symfony s'applique. Pas de double logique applicative.

## Tests automatisés attendus

- Assertion fonctionnelle : la réponse `/login/check` du parcours MFA ne permet pas de rejouer `REMEMBERME`.
- Test du filet -80 avec badge réactivé entre -48 et -64.
- Non-régression : restauration Remember Me d'un cookie émis après un MFA complet (story 002) ne déclenche pas l'effacement.

## Cas limites

- `clearRememberMeCookie()` exige une requête principale. Sur `LoginSuccessEvent` HTTP, elle existe. Si `getMainRequest()` est nul, laisser l'exception : ce chemin n'est pas un login web.
- Priorité -80 occupée plus tard par un autre listener qui rappellerait `createRememberMeCookie()` : interdit tant que cette story est le dernier écrivain applicatif sur cet attribut.

## Dépendances

Le drapeau `auth.totp_pending_user_id` est déjà écrit par le code actuel, avant `LoginSuccessEvent`. La story 001 est le correctif nominal ; celle-ci en est le filet. Les développer ensemble. La story 002 ne doit pas laisser le drapeau en place au moment où un `LoginSuccessEvent` pourrait rejouer : elle ne déclenche pas cet événement.

## Definition of Done

- La priorité -80 efface le cookie dès que le MFA est en attente.
- Un test prouve que l'effacement gagne même si le badge est encore activé au moment du listener Symfony.
- Aucune session n'est invalidée à la place du cookie.
- `vendor/` n'est pas modifié.
