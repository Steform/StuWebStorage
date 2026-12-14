# STORY-SEC-SESSION-002 — Révoquer les cookies remember-me

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-SESSION-002 |
| Epic | [EPIC-SEC-SESSION](../epics/EPIC-SEC-SESSION-PASSWORD.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne |

## Histoire

En tant que propriétaire d'un compte,

je veux que mes anciens cookies remember-me ne puissent plus me reconnecter après un changement ou une réinitialisation de mot de passe,

afin que la révocation couvre aussi une copie du cookie conservée hors du navigateur.

## Description technique

Le firewall `main` utilise `SignatureRememberMeHandler` (pas de `service`, pas de `token_provider` dans `config/packages/security.yaml`). La propriété signée par défaut est `password` (`RememberMeFactory`, défaut `['password']`). `User::getPassword()` renvoie le hash. `tests/Functional/Security/MfaRememberMeTest::testT9PasswordChangeRejectsPreviousRememberMeCookie` montre qu'un changement de hash rejette déjà un cookie rejoué seul.

`sessionVersion` ne fait pas partie de la signature. `testRememberMeSurvivesSessionVersionBumpUntilPasswordChanges` montre qu'un `bumpSessionVersion()` sans changement de hash laisse le cookie ouvrir une session. La story 001 refuserait ensuite cette session faute d'attribut, puis le cookie, toujours valide, en ouvrirait une autre à la requête suivante. Le rejet serveur du cookie lui-même est donc requis.

Décision d'epic, section 4.3 : déclarer sur le firewall `main`

```yaml
signature_properties:
    - password
    - sessionVersion
```

`SignatureHasher` lit `sessionVersion` par `PropertyAccessor`, qui appelle `User::getSessionVersion()`. L'entier est une valeur signable. Conserver `password`. Ne pas introduire `PersistentRememberMeHandler` ni de migration. Ne pas modifier `vendor/`.

Conséquence de déploiement, à accepter avec l'epic : tout cookie émis avant l'ajout de `sessionVersion` échoue à `verifySignatureHash()`, pour chaque compte. Les sessions PHP qui portent déjà la bonne `auth.session_version` restent valides. La durée `2592000` et le chemin `/` ne changent pas. `config/packages/dev/security.yaml` ne redéfinit pas cette liste.

`clearRememberMeCookie()` écrit un cookie d'effacement (valeur nulle, expiration `1`) avec le nom, le chemin, le domaine, `secure`, `httponly` et `samesite` du handler (`AbstractRememberMeHandler::createCookie()`). L'appeler sur la réponse de succès d'un changement, d'une réinitialisation ou d'une activation qui a écrit le mot de passe.

Ne l'appeler que si l'utilisateur authentifié de la requête est le compte modifié, ou si le cookie `REMEMBERME` présenté se décode en `RememberMeDetails` dont l'identifiant est l'e-mail de ce compte. Un cookie d'un autre compte n'est pas effacé. Une valeur illisible n'est pas écrite dans les logs.

Cet effacement ne révoque pas une copie. La révocation de la copie est la signature (`password` et `sessionVersion`).

Ne pas émettre de nouveau cookie sur ces réponses. L'émission après authentification complète reste celle d'EPIC-SEC-MFA : `SecurityUiController::loginTotpSubmit()` après le code, ou le listener Symfony au succès du mot de passe quand le second facteur n'est pas en attente. `PendingMfaRememberMeSubscriber` reste en place.

`RememberMePolicyService` n'est pas branché.

## Fichiers et composants

| Fichier | Rôle |
|---|---|
| `config/packages/security.yaml` | `signature_properties: [password, sessionVersion]` sur `main`. |
| `RememberMeHandlerInterface` (alias firewall déjà injecté, voir `SecurityUiController`) | `clearRememberMeCookie()` sur la réponse de succès. |
| `src/Controller/ProfileController.php`, `PasswordResetController.php`, `InvitationActivationController.php` | Appel de l'effacement, coordonné avec la story 004. |
| `src/EventSubscriber/PendingMfaRememberMeSubscriber.php` | Inchangé. |

## Critères d'acceptation

**Given** un cookie `REMEMBERME` capturé après une connexion complète,  
**When** le mot de passe de ce compte est changé puis que ce cookie seul est renvoyé vers une route `ROLE_USER`,  
**Then** la route n'est pas accessible et le corps ne contient pas le listing des fichiers.

**Given** le même cookie capturé,  
**When** le mot de passe est réinitialisé par le jeton puis que le cookie seul est renvoyé,  
**Then** la route protégée est refusée de la même façon.

**Given** la réponse HTTP qui confirme le changement depuis le compte connecté,  
**When** le navigateur présentait le cookie de ce compte,  
**Then** la réponse contient un `Set-Cookie` d'effacement de `REMEMBERME` (valeur vide, expiration passée), avec le chemin `/`.

**Given** un compte dont le second facteur est actif,  
**When** une nouvelle connexion coche « Se souvenir de moi »,  
**Then** aucun cookie utilisable n'est émis avant la validation du code e-mail, conformément à EPIC-SEC-MFA.

**Given** un cookie émis après cette epic, avant tout changement de mot de passe ni incrément de version,  
**When** il est rejoué seul,  
**Then** il authentifie encore, et la session reçoit `auth.session_version` (story 001).

**Given** un changement de mot de passe du compte A,  
**When** le compte B possède sa propre session et son propre cookie,  
**Then** la session et le cookie de B restent utilisables.

## Tests automatisés attendus

Le rejeu se fait avec un client de test qui n'envoie que la valeur capturée avant l'opération, pas avec l'absence du cookie dans le navigateur qui a changé le mot de passe. La story 005 porte ces cas. T9 reste vert. T10 change de résultat attendu : le cookie rejoué après `bumpSessionVersion()` est refusé.
