# STORY-SEC-MFA-002 — Émettre Remember Me après validation du code e-mail

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-MFA-002 |
| Epic | [EPIC-SEC-MFA](../epics/EPIC-SEC-MFA-REMEMBER-ME.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne (environ 1 jour, test inclus) |

## Histoire

En tant qu'utilisateur qui a coché « Se souvenir de moi » et qui saisit le bon code e-mail,

je souhaite recevoir le cookie persistant seulement à ce moment-là,

afin de retrouver ma session plus tard sans que ce cookie ait existé avant la fin du second facteur.

## Description technique

Aujourd'hui, `SecurityUiController::loginTotpSubmit()` après `TotpChallengeService::validateLoginChallenge()` :

1. si `auth.totp_remember` est vrai, appelle `TrustedDeviceService::trustDevice()` ;
2. retire `auth.totp_pending_user_id` et `auth.totp_remember` ;
3. écrit `auth.session_version` ;
4. redirige vers `/`.

Il ne crée pas le cookie. Après la story 001, plus rien ne le crée pour un compte MFA.

`RememberMeHandlerInterface` est aliasé dans `vendor/symfony/security-bundle/Resources/config/security_authenticator_remember_me.php` vers `security.authenticator.firewall_aware_remember_me_handler` (`FirewallAwareRememberMeHandler`). L'injection du type `RememberMeHandlerInterface` dans `SecurityUiController` résout donc le handler du firewall de la requête courante, ici `main`, c'est-à-dire le `SignatureRememberMeHandler` configuré par `security.yaml`.

`createRememberMeCookie(UserInterface $user): void` n'écrit pas la réponse elle-même. Il pose un `Cookie` dans l'attribut `ResponseListener::COOKIE_ATTR_NAME`. `ResponseListener::onKernelResponse()` le copie sur la réponse, y compris une `RedirectResponse`. L'appel doit avoir lieu pendant la requête principale, avant le retour du contrôleur, tant que le drapeau « l'utilisateur l'a demandé » est encore en session.

Ordre imposé dans `loginTotpSubmit()`, uniquement après un code accepté :

1. Lire le souhait Remember Me **avant** de retirer les attributs de session.
2. Enregistrer l'appareil de confiance si ce souhait est vrai (comportement actuel, story 005).
3. Si ce souhait est vrai, appeler `createRememberMeCookie($user)`.
4. Retirer `auth.totp_pending_user_id` et `auth.totp_remember`.
5. Écrire `auth.session_version`.
6. Rediriger vers `/`.

Le souhait doit suivre la même règle que `CheckRememberMeConditionsListener` : `filter_var($value, FILTER_VALIDATE_BOOL)`. Aujourd'hui `startTotpStep()` enregistre `auth.totp_remember` avec `(string) $_remember_me !== ''`, ce qui traite la chaîne `0` comme vrai, alors que Symfony ne l'active pas. Aligner `startTotpStep()` sur `FILTER_VALIDATE_BOOL`. Le formulaire envoie `1` ou n'envoie pas le champ (`templates/security/login.html.twig`).

Ne pas réintroduire un `RememberMeBadge` ni un second `LoginSuccessEvent` pour cette émission. Le contrôleur a déjà l'utilisateur authentifié. `createRememberMeCookie()` est le mécanisme public du handler installé.

Ne pas appeler `trustDevice()` depuis le handler, ni créer de ligne `trusted_device` à partir du cookie.

Durée, chemin, `httponly`, `samesite` et `secure` viennent des options du handler (`lifetime: 2592000`, `path: /`, défauts Symfony pour le reste, `secure` recopié depuis `framework.session.cookie_secure` quand cette clé est présente). Cette story ne les redéfinit pas. `RememberMePolicyService` n'est pas utilisé par le firewall : ne pas l'appeler ici.

## Fichiers et composants

| Fichier | Rôle |
|---|---|
| `src/Controller/SecurityUiController.php` | `loginTotpSubmit()` appelle le handler. `startTotpStep()` aligne le booléen. |
| `Symfony\Component\Security\Http\RememberMe\RememberMeHandlerInterface` | `createRememberMeCookie()`. |
| `Symfony\Bundle\SecurityBundle\RememberMe\FirewallAwareRememberMeHandler` | Alias autowiré. Ne pas l'instancier à la main. |
| `Symfony\Component\Security\Http\RememberMe\ResponseListener` | Copie le cookie sur la redirection. Ne pas le réimplémenter. |
| `src/Service/Auth/TrustedDeviceService.php` | Appel existant conservé, à côté, pas à l'intérieur du handler. |

## Critères d'acceptation

**Given** un MFA en attente, `auth.totp_remember` vrai, et le code e-mail en cours de validité,  
**When** `POST /login/totp` envoie ce code,  
**Then** la réponse est une redirection vers `/`, le drapeau `auth.totp_pending_user_id` a disparu, `auth.session_version` est posé, et la réponse contient un cookie `REMEMBERME` non vide.

**Given** ce cookie seul (cookie de session retiré),  
**When** le client demande `GET /files`,  
**Then** la requête est authentifiée et n'est pas renvoyée vers `/login/totp`.

**Given** un MFA en attente et `auth.totp_remember` faux,  
**When** le code est accepté,  
**Then** la redirection vers `/` a lieu, aucun cookie `REMEMBERME` valide n'est posé, et `trustDevice()` n'est pas appelé.

**Given** un code e-mail refusé,  
**When** `POST /login/totp` est traité,  
**Then** la redirection reste sur `/login/totp` avec l'erreur existante, `auth.totp_pending_user_id` reste en session, et aucun cookie `REMEMBERME` valide n'est posé.

**Given** un `POST /login/totp` sans session d'attente,  
**When** il est traité,  
**Then** la redirection vers `/login` actuelle est conservée et `createRememberMeCookie()` n'est pas appelé.

## Tests automatisés attendus

- Parcours complet case cochée : mot de passe, lecture du code dans le mail capturé, POST du code, assertion sur `Set-Cookie`, puis requête `/files` avec uniquement `REMEMBERME`.
- Parcours case non cochée : pas de `Set-Cookie` `REMEMBERME` exploitable après le code, et pas de nouvelle ligne `trusted_device`.
- Code invalide : drapeau d'attente conservé, pas de cookie.

Le code en clair est le contexte `totpCode` du `TemplatedEmail` envoyé par `TotpEmailNotificationService::sendTotpCode()`. `getMessages()` ne survit pas au reboot du kernel entre deux requêtes : lire le mail de la requête qui a appelé `startTotpStep()`.

## Cas limites

- Double soumission du bon code : la première consomme le challenge (`TotpChallengeService::validateLoginChallenge()`). La seconde est refusée. Un cookie déjà émis par la première réponse reste celui du handler ; la seconde ne doit pas en émettre un nouveau si le drapeau a été retiré.
- `createRememberMeCookie()` lève `LogicException` s'il n'y a pas de requête principale (`AbstractRememberMeHandler`). Le contrôleur HTTP a cette requête. Ne pas appeler le handler depuis une commande.
- L'utilisateur de la session d'attente et `$this->security->getUser()` sont déjà comparés. Ne pas créer le cookie si cette comparaison échoue.

## Dépendances

Story 001. Sans elle, le cookie est déjà émis au mot de passe et cette story ne fait que le renouveler trop tard pour corriger la faille. La story 003 peut être déjà mergée : son effacement ne concerne que les requêtes où le drapeau d'attente est encore là. Au moment du `createRememberMeCookie()`, le drapeau est retiré dans la même requête, après la décision, et les subscribers de login ne repassent pas.

## Definition of Done

- Le cookie n'apparaît qu'après un code accepté, et seulement si le souhait booléen est vrai.
- `trustDevice()` reste un appel séparé, déclenché par le même souhait.
- Un test fonctionnel prouve qu'un cookie émis ainsi ouvre `/files` sans cookie de session.
- `vendor/` et `security.yaml` ne changent pas.
