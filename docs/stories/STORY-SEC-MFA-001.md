# STORY-SEC-MFA-001 — Empêcher l'émission prématurée du cookie Remember Me

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-MFA-001 |
| Epic | [EPIC-SEC-MFA](../epics/EPIC-SEC-MFA-REMEMBER-ME.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne (environ 0,5 à 1 jour, test inclus) |

## Histoire

En tant que système d'authentification,

je souhaite empêcher la création d'un cookie `REMEMBERME` valide lorsque le mot de passe est accepté mais que le code e-mail est encore requis,

afin qu'une authentification incomplète ne produise pas de session persistante.

## Description technique

`LoginFormAuthenticator::authenticate()` ajoute systématiquement `new RememberMeBadge()`. Ce badge est la condition pour que `RememberMeListener` (priorité -64 sur `LoginSuccessEvent`) appelle `RememberMeHandlerInterface::createRememberMeCookie()`.

`onAuthenticationSuccess()` s'exécute **avant** `LoginSuccessEvent` (`AuthenticatorManager::handleAuthenticationSuccess()`). Quand le MFA est requis, il a déjà écrit `auth.totp_pending_user_id` et `auth.totp_remember`, puis renvoyé la redirection vers `/login/totp`.

`RememberMeBadge::disable()` est l'API Symfony 8.1 prévue pour annuler une activation. `CheckRememberMeConditionsListener` active le badge à la priorité **-32** si `_remember_me` est un booléen vrai. Un subscriber applicatif à la priorité **-48** désactive le badge lorsque la session contient déjà un `auth.totp_pending_user_id` strictement positif, et que cet identifiant est celui de l'utilisateur du passport (`LoginSuccessEvent::getUser()`).

Conséquence, dans `RememberMeListener` : le badge est présent, donc le listener efface le cookie, puis `isEnabled()` est faux, donc il ne le recrée pas.

Ne pas retirer le badge du passport dans cette story. Le retirer ferait sortir `RememberMeListener` avant l'effacement (`hasBadge` faux). L'effacement défensif complémentaire est la story 003.

Ne pas appeler `clearRememberMeCookie()` dans `onAuthenticationSuccess()` : cet appel est écrasé ensuite par le listener -64.

Le subscriber écoute `LoginSuccessEvent`. `RegisterGlobalSecurityEventListenersPass` recopie cet événement vers `security.event_dispatcher.main`. Aucun tag `dispatcher` supplémentaire n'est nécessaire si le subscriber est un `EventSubscriberInterface` autoconfiguré sur le dispatcher global. Le test de la story 006 le confirme sur une vraie requête.

Cas où le subscriber ne désactive pas le badge :

- `auth.totp_pending_user_id` absent ou à 0 (MFA non requis : `isTotpEnabled()` faux, ou appareil de confiance) ;
- l'utilisateur du passport n'est pas celui du drapeau ;
- l'événement ne porte pas de `RememberMeBadge` (succès de `RememberMeAuthenticator`, dont le passport est un `SelfValidatingPassport` sans ce badge).

`RememberMeAuthenticator` renouvelle déjà le cookie dans `SignatureRememberMeHandler::processRememberMe()` pendant `consumeRememberMeCookie()`. Ce renouvellement a lieu avant `LoginSuccessEvent` et ne doit pas être annulé ici : il concerne un cookie déjà légitime. La story 003 ne s'applique que si le drapeau MFA est présent, ce qui n'est pas le cas d'une restauration Remember Me.

## Fichiers et composants

| Fichier | Rôle dans cette story |
|---|---|
| `src/Security/LoginFormAuthenticator.php` | Aucun retrait du `RememberMeBadge`. Le drapeau de session reste posé dans `onAuthenticationSuccess()` / `SecurityUiController::startTotpStep()`. |
| Nouveau subscriber, par exemple `src/EventSubscriber/PendingMfaRememberMeSubscriber.php` | Priorité -48, `RememberMeBadge::disable()`. |
| `vendor/symfony/security-http/EventListener/CheckRememberMeConditionsListener.php` | Priorité -32. Ne pas modifier. |
| `vendor/symfony/security-http/EventListener/RememberMeListener.php` | Priorité -64. Ne pas modifier. |
| `vendor/symfony/security-http/Authenticator/Passport/Badge/RememberMeBadge.php` | Méthodes `enable()`, `disable()`, `isEnabled()`. |

`config/packages/security.yaml` ne change pas dans cette story.

## Critères d'acceptation

**Given** un utilisateur actif avec `isTotpEnabled() === true`, sans appareil de confiance pour la requête,  
**When** il envoie `POST /login/check` avec un mot de passe correct, `_remember_me=1` et un jeton CSRF `authenticate` valide,  
**Then** la réponse redirige vers `/login/totp`, la session contient `auth.totp_pending_user_id`, et le cookie `REMEMBERME` de la réponse est absent ou est un cookie d'effacement (valeur vide, date d'expiration passée). Aucune valeur de cookie ne permet à `RememberMeAuthenticator` d'ouvrir une session.

**Given** le même utilisateur,  
**When** le POST est envoyé sans `_remember_me`,  
**Then** la redirection vers `/login/totp` a lieu et la réponse ne contient pas de cookie `REMEMBERME` valide.

**Given** un utilisateur avec `isTotpEnabled() === false` et `_remember_me=1`,  
**When** le mot de passe est correct,  
**Then** il n'est pas envoyé vers `/login/totp` et la réponse contient un cookie `REMEMBERME` valide. Ce cas est détaillé dans la story 005 ; cette story ne doit pas le casser.

**Given** un `LoginSuccessEvent` dont le passport n'a pas de `RememberMeBadge`,  
**When** le subscriber s'exécute,  
**Then** il ne lève pas d'erreur.

## Tests automatisés attendus

Test fonctionnel ciblé (peut vivre d'abord dans la classe prévue par la story 006) :

- login MFA + case cochée → cookie de la réponse de `/login/check` inutilisable ;
- login MFA sans case → pas de cookie valide ;
- le subscriber ne s'applique pas quand `startTotpStep()` n'a pas été appelé.

Le code e-mail n'a pas besoin d'être lu dans cette story.

## Cas limites

- Mot de passe faux : `LoginFailureEvent` déclenche déjà `RememberMeListener::clearCookie()`. Ne pas ajouter un second effacement applicatif sur l'échec.
- Compte inactif ou mode maintenance : l'authentification échoue dans le `UserBadge`, il n'y a pas de `LoginSuccessEvent`.
- `_remember_me=0` : `FILTER_VALIDATE_BOOL` est faux, le badge n'est pas activé par Symfony. Le subscriber peut quand même le désactiver : `disable()` sur un badge déjà inactif est sans effet.
- Plusieurs listeners à la priorité -48 : interdit. Cette priorité est réservée à ce subscriber.

## Dépendances

Aucune story préalable. La story 003 s'ajoute après, sur le même drapeau. La story 002 dépend de celle-ci.

## Definition of Done

- Le subscriber -48 est en place et couvert par un test fonctionnel du parcours MFA + case cochée.
- `LoginFormAuthenticator` garde son `RememberMeBadge`.
- `vendor/` n'est pas modifié.
- Les comptes sans drapeau `auth.totp_pending_user_id` continuent d'obtenir un cookie si la case est cochée.
