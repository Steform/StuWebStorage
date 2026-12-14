# EPIC SEC-SESSION — Invalidation des sessions après changement de mot de passe

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-SEC-SESSION |
| Statut | **Implémenté** |
| Auteur | Stephane H. |
| Date | 2026-12-07 |
| Projet | StuWebStorage (Symfony 8.1.0 verrouillé dans `composer.lock`, PHP ≥ 8.4, firewall `main`, sessions PHP) |
| S’appuie sur | `App\EventSubscriber\SessionVersionSubscriber`, `App\Entity\User::bumpSessionVersion()`, `config/packages/security.yaml` (`remember_me`), [EPIC-SEC-MFA](./EPIC-SEC-MFA-REMEMBER-ME.md) |
| Stories | [`STORY-SEC-SESSION-001`](../stories/STORY-SEC-SESSION-001.md) à [`STORY-SEC-SESSION-005`](../stories/STORY-SEC-SESSION-005.md) |
| Index | [`docs/epics/README.md`](./README.md) |

Aucune modification de code n’est portée par ce document. Les décisions de la section 4 sont le contrat proposé. Elles doivent être confirmées avant d’écrire le correctif.

Le correctif de double authentification ([EPIC-SEC-MFA](./EPIC-SEC-MFA-REMEMBER-ME.md)) est déjà en place. Cette epic ne réouvre pas l’émission d’un cookie `REMEMBERME` avant la fin du second facteur, et ne modifie pas `PendingMfaRememberMeSubscriber`.

---

## 0. Contexte

L’application authentifie par e-mail et mot de passe. Quand `User::isTotpEnabled()` est vrai et que l’appareil n’est pas de confiance, le succès du mot de passe ouvre `/login/totp`. Le cookie `REMEMBERME` n’est émis qu’après ce code, ou dès le mot de passe si le second facteur n’est pas exigé pour cette requête. Durée configurée : `2592000` secondes (30 jours) dans `config/packages/security.yaml`. La même valeur est déclarée `app.remember_me_lifetime` dans `config/services.yaml` ; le firewall lit `security.yaml`, pas ce paramètre.

La colonne `app_user.session_version` (défaut `1`) est incrémentée par `User::bumpSessionVersion()`. L’attribut de session `auth.session_version` est écrit au succès complet du formulaire (`LoginFormAuthenticator::onAuthenticationSuccess()`) et après un code e-mail accepté (`SecurityUiController::loginTotpSubmit()`). `SessionVersionSubscriber` compare cet attribut à `User::getSessionVersion()` sur chaque requête principale.

L’audit demandait de traiter une session sans `auth.session_version` comme invalide, et de révoquer les cookies remember-me déjà émis quand le mot de passe change. Les chemins ont été relus dans le dépôt le 2026-12-07. Le défaut de version est confirmé. La cause attribuée au cookie l’est en partie : un changement de hash invalide déjà la signature du cookie. Le trou qui laisse une authentification survivre est la session PHP restaurée par ce cookie, parce qu’elle n’a jamais reçu `auth.session_version`.

---

## 1. Constat vérifié

### 1.1 Session

`SessionVersionSubscriber::onKernelRequest()` (priorité par défaut `0` sur `kernel.request`) sort tout de suite si la requête n’est pas principale, s’il n’y a pas de session, ou si l’utilisateur du token n’est pas un `User`. Le cas anonyme ne lève donc pas d’erreur.

Quand un `User` est présent :

```php
$sessionVersion = (int) $request->getSession()->get('auth.session_version', $user->getSessionVersion());
```

La valeur par défaut est la version courante du compte. Une session authentifiée sans attribut est donc tenue pour valide. En cas d’écart seulement, la session est invalidée et la réponse devient une redirection vers `/login`. Cet écart ne passe pas par le logout Symfony : le listener `RememberMeListener` sur `LogoutEvent` n’efface pas le cookie.

Le firewall `main` est un listener `kernel.request` de priorité supérieure (8). Il restaure le token de session, ou consomme `REMEMBERME`, avant le subscriber.

`RememberMeAuthenticator` n’appelle pas `LoginFormAuthenticator::onAuthenticationSuccess()`. Une session ouverte par le cookie contient le token de sécurité et ne contient pas `auth.session_version`.

Conséquence, y compris après un `bumpSessionVersion()` fait dans un autre navigateur : la requête suivante de cette session voit un attribut absent, lui substitue la version déjà incrémentée, et laisse le token en place. Le mot de passe a beau avoir changé, cette session PHP reste utilisable tant que son cookie de session est présenté. C’est le défaut à fermer.

`(int)` sur une chaîne non numérique vaut `0`. La version stockée part de `1`, donc une valeur vraiment illisible tombe déjà dans l’écart. Une chaîne du type `1abc` vaut `1` après cast : la comparaison stricte demandée en story 001 doit refuser ce cas.

### 1.2 Remember-me

Le firewall `main` déclare `remember_me` avec `secret`, `lifetime: 2592000` et `path: /`. Il n’y a ni `service`, ni `token_provider`, ni `signature_properties`. `RememberMeFactory` instancie donc `SignatureRememberMeHandler`. Le défaut de `signature_properties` est `['password']` (`RememberMeFactory`, Symfony 8.1.0). `SignatureHasher` lit chaque propriété via `PropertyAccessor` : `password` correspond à `User::getPassword()` (le hash), `sessionVersion` correspondrait à `User::getSessionVersion()` (entier, donc accepté par le hasher).

`SignatureRememberMeHandler` ne stocke aucun jeton. Sa documentation de classe indique qu’il ne révoque pas un cookie précis : changer une propriété signée invalide tous les cookies de cet utilisateur. `clearRememberMeCookie()` pose sur la requête un `Cookie` de valeur nulle et d’expiration `1`, avec le même nom (`REMEMBERME`), chemin, domaine, `secure`, `httponly` et `samesite` que l’émission. `ResponseListener` copie cet attribut sur la réponse. L’effacement navigateur ne retire pas une copie déjà extraite du cookie.

Deux tests fonctionnels décrivent l’état actuel (`tests/Functional/Security/MfaRememberMeTest.php`) :

| Test | Constat |
|---|---|
| `testT9PasswordChangeRejectsPreviousRememberMeCookie` | Après `ProfileUpdateService::confirmPasswordChange()`, rejouer le seul cookie `REMEMBERME` ne rouvre pas `/files`. La signature porte le hash. |
| `testRememberMeSurvivesSessionVersionBumpUntilPasswordChanges` (T10 de [STORY-SEC-MFA-006](../stories/STORY-SEC-MFA-006.md)) | `bumpSessionVersion()` seul, mot de passe inchangé, laisse le cookie accepter une nouvelle session. Le subscriber ne la coupe pas, à cause du défaut décrit en 1.1. |

Un changement de mot de passe rejette donc déjà un cookie copié. Un simple incrément de version ne le rejette pas. L’audit qui attribue la survie du cookie au défaut de `auth.session_version` décrit en réalité la survie de la session PHP. Les deux doivent être fermés : sinon, après invalidation de la session, le navigateur renvoie le cookie et `RememberMeAuthenticator` ouvre une session neuve.

`config/packages/dev/security.yaml` force `remember_me.secure: false`. `config/packages/test/security.yaml` ne redéclare pas `remember_me`.

### 1.3 Où le mot de passe est écrit

| Emplacement | Écrit un mot de passe | `bumpSessionVersion()` | Autres effets déjà en place |
|---|---|---|---|
| `ProfileUpdateService::confirmPasswordChange()` | Oui, après mot de passe courant et code TOTP | Une fois, dans le même `flush` | `TrustedDeviceAdminService::revokeAll()` |
| `UserPasswordResetService::completePasswordReset()` | Oui, jeton actif, compte actif | Une fois, dans le même `flush` | Jeton consommé, appareils de confiance révoqués, `passwordResetRequired` remis à faux |
| `UserInvitationService::activateInvitation()` | Oui, remplace le mot de passe aléatoire de l’invitation | Non | Jeton d’invitation consommé |
| `UserInvitationService::inviteUser()` | Oui, mot de passe aléatoire à la création du compte | Non | Aucune session préalable : le compte vient d’être persisté, version `1` |
| `SetupController` (POST setup) | Oui, premier admin ou admin déjà présent mais non confirmé | Non | Envoi du code e-mail de setup |
| `UserManagementService::forcePasswordReset()` | Non | Non | Pose `passwordResetRequired` et crée un `PasswordResetRequest`. Le hash change plus tard, dans `completePasswordReset()` |
| `UserManagementService::invalidateActiveSessions()` | Non | Oui | Révoque les appareils de confiance. Hors parcours mot de passe |
| `UserManagementService::softDeleteUser()` | Non | Oui | Désactive le compte |

Les validations en échec (`confirmPasswordChange()` retourne une clé de traduction, `completePasswordReset()` retourne `null`) sortent avant `setPassword()` et avant l’incrément. CSRF, limiteur et expiration du jeton de réinitialisation restent dans `PasswordResetController`.

### 1.4 Session qui vient d’effectuer le changement

`ProfileController::confirmPasswordChange()` reste sur `/profile` et ajoute le flash `profile.success.password_updated`. La session courante garde l’ancien `auth.session_version` et le cookie `REMEMBERME`. La requête suivante peut être coupée par le subscriber, ce qui détruit le flash en même temps que la session. Aucun message de reconnexion n’est alors visible.

`PasswordResetController::resetSubmit()` redirige déjà vers `app_login` avec le flash `password_reset.completed` (« Mot de passe mis à jour. Vous pouvez vous connecter. »). Cette requête ne déconnecte pas une session du même compte qui serait encore ouverte dans ce navigateur, et n’efface pas `REMEMBERME`.

`InvitationActivationController` confirme l’activation et invite à se connecter, sans incrément de version.

### 1.5 Stockage des sessions

`config/packages/framework.yaml` active la session PHP sans `handler_id`. Le stockage est celui de PHP (fichiers locaux), `cookie_lifetime` et `gc_maxlifetime` à `604800` (7 jours). Aucun Redis ni handler partagé n’est déclaré dans le dépôt.

`session_version` est une colonne Doctrine. Chaque nœud qui lit le même `app_user` voit l’incrément au prochain chargement de l’utilisateur. L’invalidation ne dépend pas d’un fichier de session partagé. Un nœud qui garderait une entité `User` en identité Doctrine au-delà de la requête verrait une version périmée : le modèle actuel recharge l’utilisateur via le provider à l’authentification, et le subscriber lit le token déjà chargé. Ce point est une limite à laisser écrite, pas un chantier de cache.

---

## 2. Objectif

Quand un mot de passe est changé ou réinitialisé pour un compte, toute authentification antérieure de ce compte devient inutilisable :

- session web déjà ouverte sur un autre navigateur ou appareil ;
- cookie `REMEMBERME` déjà émis, y compris une copie conservée hors du navigateur ;
- réauthentification automatique fondée sur cet ancien état.

L’utilisateur se reconnecte avec le nouveau mot de passe. Si le compte exige le second facteur, le parcours actuel le redemande (`LoginFormAuthenticator`, appareil de confiance révoqué par les services qui le font déjà).

Le même incrément de version accompagne chaque écriture réelle de mot de passe. Une validation en échec ne modifie ni le hash, ni la version.

---

## 3. Hors périmètre

- Refonte du firewall, du provider ou du stockage de sessions.
- Changement d’algorithme de hash.
- Changement de la durée des sessions (7 jours) ou du remember-me (30 jours).
- Refonte du second facteur ou des appareils de confiance. Les `revokeAll()` déjà appelés au changement et à la réinitialisation restent.
- Déconnexion de tous les comptes. Seul le compte dont le mot de passe change est concerné.
- `PersistentRememberMeHandler`, table de jetons, migration.
- Rotation de `APP_SECRET`.
- Modification de `vendor/`.
- Brancher `RememberMePolicyService` (déclaré dans `services.yaml`, non appelé).
- Changer l’écran d’administration « invalider les sessions » ou la suppression logique. Ces chemins continuent d’appeler `bumpSessionVersion()` sans changer le mot de passe. La section 4 dit l’effet de bord accepté.
- `forcePasswordReset()` : il ne change pas le hash. L’invalidation a lieu dans `completePasswordReset()`.

---

## 4. Décisions proposées

Ces décisions sont celles qui ont été implémentées.

### 4.1 Version de session stricte, sans réparation

`SessionVersionSubscriber` n’utilise plus la version courante comme défaut.

L’attribut est valide seulement s’il est un entier, ou une chaîne décimale entière, et s’il est égal à `User::getSessionVersion()`. Absent, vide, non numérique ou différent : la session est invalidée par `Security::logout(false)`, et la réponse est une redirection vers `/login`. Le subscriber n’écrit pas la version courante dans la session pour la « réparer ».

Le cas anonyme (pas de `User`) reste un retour immédiat.

Exception nécessaire au second facteur déjà en place : tant que `auth.totp_pending_user_id` est celui de l’utilisateur authentifié, la version n’est pas encore écrite (`LoginFormAuthenticator` ne la pose qu’après le code, ou tout de suite si le code n’est pas exigé). Cette session reste confinée par `PendingTotpAccessSubscriber`. Le subscriber de version ne la coupe pas.

Cette règle, seule, casserait le remember-me légitime : la session neuve n’a pas l’attribut, et le subscriber tourne après le firewall sur la même requête. L’initialisation fait donc partie de la même story que le contrôle strict.

### 4.2 Initialiser la version au moment d’une authentification réussie

`auth.session_version` est écrit avec `User::getSessionVersion()` uniquement lorsqu’une authentification vient de réussir sur cette requête :

- succès du formulaire sans second facteur en attente (déjà fait dans `onAuthenticationSuccess()`) ;
- code e-mail accepté (déjà fait dans `loginTotpSubmit()`) ;
- succès de `RememberMeAuthenticator`, après validation de la signature par `SignatureRememberMeHandler`.

Le point d’écriture du troisième cas est un listener du succès d’authentification, exécuté dans le firewall (priorité 8), donc avant `SessionVersionSubscriber` (priorité 0). Il ne s’applique pas à une session déjà porteuse d’un token. Il ne pose pas `auth.totp_pending_user_id`, ne désactive pas `PendingMfaRememberMeSubscriber`, et n’appelle pas `createRememberMeCookie()` : le renouvellement du cookie reste celui de `processRememberMe()`, déjà exécuté pendant la consommation du cookie.

Un cookie dont la signature échoue n’atteint pas ce listener.

### 4.3 Remember-me lié à la version

Ajouter `sessionVersion` aux propriétés signées du firewall `main`, en conservant `password` :

```yaml
remember_me:
    secret: '%kernel.secret%'
    lifetime: 2592000
    path: /
    signature_properties:
        - password
        - sessionVersion
```

`PropertyAccessor` résout `sessionVersion` vers `getSessionVersion()`. Aucun `PersistentRememberMeHandler`.

Effet au déploiement : tout cookie `REMEMBERME` émis avant ce changement de configuration devient invalide, pour tous les comptes, parce que l’ensemble signé n’est plus le même. Les sessions PHP encore ouvertes et porteuses de la bonne `auth.session_version` continuent. Les navigateurs qui n’avaient plus que le cookie devront se reconnecter une fois. C’est le coût du mécanisme minimal. Il est limité aux cookies persistants, pas à une déconnexion de toutes les sessions.

Après déploiement, un `bumpSessionVersion()` invalide les cookies de ce compte. Un changement de hash les invalide aussi, comme aujourd’hui. Les autres comptes ne sont pas touchés par l’incrément.

`config/packages/dev/security.yaml` ne redéfinit pas `signature_properties`. L’héritage de la config de base suffit. Le fichier de test ne désactive pas `remember_me`.

### 4.4 Effacement du cookie sur le navigateur qui change le mot de passe

Sur la réponse qui confirme un changement, une réinitialisation ou une activation ayant réellement écrit le mot de passe, appeler `RememberMeHandlerInterface::clearRememberMeCookie()`. Le `Cookie` produit reprend les attributs du handler (nom `REMEMBERME`, chemin `/`, domaine `null`, `httponly`, `secure` selon la requête ou la config dev).

N’effacer que si le cookie présenté identifie le compte dont le mot de passe vient de changer, ou si l’utilisateur authentifié de cette requête est ce compte. Un cookie d’un autre compte, sur le même navigateur, reste en place. Une valeur illisible n’est pas journalisée et n’entraîne pas d’effacement au hasard.

L’effacement navigateur ne remplace pas le rejet serveur de la section 4.3. Les tests rejouent la valeur capturée avant l’effacement.

### 4.5 Un seul incrément, au même endroit que le hash

Introduire une méthode unique sur `User`, par exemple `replacePasswordHash(string $hash): void`, qui affecte le hash puis appelle `bumpSessionVersion()` une fois. Les appelants qui changent un mot de passe déjà en service passent par elle et ne rappellent pas `bumpSessionVersion()`.

Pas de listener Doctrine sur le changement de `password` : il doublerait l’incrément et se déclencherait à la création de compte.

| Chemin | Décision |
|---|---|
| `confirmPasswordChange()` | `replacePasswordHash()`, conserver `revokeAll()` et le `flush` unique. Incrément seulement après le mot de passe courant et le TOTP valides. |
| `completePasswordReset()` | `replacePasswordHash()`, conserver consommation du jeton, `revokeAll()`, drapeau et `flush` unique. Jeton invalide ou expiré : aucun écrit. |
| `activateInvitation()` | `replacePasswordHash()` sur succès. Le mot de passe aléatoire de création a pu fuir ; l’activation le remplace et révoque les sessions de ce compte. |
| `inviteUser()` | `setPassword()` seul. Création : version initiale `1`, aucune session à révoquer. |
| `SetupController` | Compte nouveau : `setPassword()` seul. Compte déjà persisté dont le mot de passe est remplacé : `replacePasswordHash()`. |
| `forcePasswordReset()`, `invalidateActiveSessions()`, `softDeleteUser()` | Inchangés. |

Une opération en échec n’appelle pas `replacePasswordHash()`.

### 4.6 La session qui change le mot de passe se termine

Choix retenu : déconnexion immédiate de cette session, puis redirection vers la page de connexion. Pas de réauthentification avec le token courant. Pas de nouveau cookie `REMEMBERME` sur cette réponse.

Ordre sur la requête de succès :

1. Persister le nouveau hash et l’incrément (section 4.5).
2. Effacer le cookie remember-me selon 4.4.
3. Invalider la session, puis poser le flash sur la session neuve créée par `invalidate()` (la poser avant détruit le message).
4. Rediriger vers `/login`.

Message neutre, clé de traduction dédiée, dans les fichiers de locale déjà utilisés (`messages.fr.yaml`, `messages.en.yaml`, `messages.de.yaml`, `messages.lt.yaml`, `messages.no.yaml`). Libellé français proposé : « Votre mot de passe a été modifié. Reconnectez-vous. » Aucun mot de passe, jeton, cookie ou identifiant de session dans l’URL, le flash ou les logs.

`password_reset.completed` et le message de succès d’activation sont alignés sur la même information (mot de passe pris en compte, nouvelle connexion nécessaire), sans préciser si d’autres sessions existaient.

Si la requête de réinitialisation ou d’activation est anonyme, la redirection vers la connexion reste, avec effacement du cookie seulement dans le cas 4.4. Si elle porte une session du même compte, cette session est invalidée. Si elle porte une session d’un autre compte, cette session n’est pas invalidée.

Le flash `profile.success.password_updated` ne reste pas sur `/profile` : l’utilisateur n’y est plus. La clé peut demeurer pour d’autres écrans ; la réponse de succès utilise la clé de reconnexion.

Le second facteur suit le parcours de connexion existant. `confirmPasswordChange()` et `completePasswordReset()` révoquent déjà les appareils de confiance : un appareil qui sautait le code e-mail doit le saisir à nouveau. `activateInvitation()` ne révoque pas d’appareils aujourd’hui ; un compte invité n’en a pas encore. Ne pas ajouter de révocation d’appareils dans l’activation sauf si un appareil existe déjà pour cet identifiant, au même appel `revokeAll()` que les deux autres parcours, afin qu’un compte réinvité ne conserve pas un saut de second facteur. Cet appel est le seul élargissement : il réutilise le service déjà appelé par les deux autres écritures.

---

## 5. Stories

| Story | Rôle |
|---|---|
| [001](../stories/STORY-SEC-SESSION-001.md) | Refuser une version absente, illisible ou ancienne. Initialiser la version seulement sur un succès d’authentification. |
| [002](../stories/STORY-SEC-SESSION-002.md) | Signer `sessionVersion`. Effacer le cookie du navigateur courant sans prendre cet effacement pour une révocation. |
| [003](../stories/STORY-SEC-SESSION-003.md) | Un incrément atomique sur chaque écriture réelle de mot de passe. |
| [004](../stories/STORY-SEC-SESSION-004.md) | Terminer la session courante et afficher le message de reconnexion. |
| [005](../stories/STORY-SEC-SESSION-005.md) | Tests fonctionnels, y compris le rejeu serveur d’un ancien cookie. Mettre à jour T10. |

Ordre : 003 (méthode unique), puis 001 et 002 ensemble (le contrôle strict sans l’initialisation, ou sans la signature, casse le remember-me ou le laisse renaître), puis 004, puis 005 qui fige l’ensemble. 005 peut être écrite en parallèle dès que le comportement de chaque story est figé, et doit être verte avant de passer l’epic à **Implémenté**.

---

## 6. Exigences transverses

- Mécanismes Symfony déjà présents : session, `RememberMeHandlerInterface`, `SignatureRememberMeHandler`, logout uniquement là où la section 4.6 en a besoin.
- Une seule méthode d’écriture du hash incrémentant la version.
- La version comparée est celle de l’entité chargée par le provider. Aucune version envoyée par le client n’est acceptée comme référence.
- Les échecs de cookie et de jeton restent les réponses actuelles (redirection login, message de jeton invalide). Pas de corps qui distingue « cookie faux » et « cookie révoqué ».
- Ne pas journaliser cookies, jetons, mots de passe, hash, secrets ou identifiants de session.
- `PendingMfaRememberMeSubscriber` et l’émission du cookie après le code e-mail restent ceux d’EPIC-SEC-MFA.
- Limite multi-nœud : section 1.5. Pas de handler de session partagé dans le dépôt. La colonne `session_version` est le signal commun.

---

## 7. Plan d’exécution

L’inspection demandée avant code est faite (sections 1 et 4). Implémentation seulement après validation de la section 4, en particulier le coût de déploiement de 4.3 (tous les cookies `REMEMBERME` antérieurs deviennent invalides).

Fichiers prévus, à relire au moment du code si les lignes ont bougé :

| Fichier | Story |
|---|---|
| `src/Entity/User.php` | 003 |
| `src/Service/Profile/ProfileUpdateService.php` | 003 |
| `src/Service/Auth/UserPasswordResetService.php` | 003 |
| `src/Service/Auth/UserInvitationService.php` | 003 |
| `src/Controller/SetupController.php` | 003 |
| `src/EventSubscriber/SessionVersionSubscriber.php` | 001 |
| Nouveau listener d’initialisation au succès remember-me, à côté des subscribers d’auth existants | 001 |
| `config/packages/security.yaml` | 002 |
| Réponse de `ProfileController`, `PasswordResetController`, `InvitationActivationController` | 002, 004 |
| `translations/messages.*.yaml` | 004 |
| `tests/Functional/Security/MfaRememberMeTest.php` (T10) | 005 |
| Nouvelle classe de tests fonctionnels sécurité | 005 |

---

## 8. Checklist

### Préparation

- [x] EPIC relue et rédigée
- [x] Code actuel inspecté (subscriber, firewall, écritures de mot de passe, tests T9 et T10)
- [x] Parcours de changement de mot de passe recensés (section 1.3)
- [x] Cycle de vie session / remember-me documenté (sections 1.1, 1.2, 1.5)
- [x] Plan technique et fichiers identifiés (sections 4 et 7)
- [x] Section 4 confirmée par l’implémentation, y compris l’invalidation de tous les cookies `REMEMBERME` au déploiement

### Implémentation

- [x] Story 1 — absence ou version obsolète traitée en échec
- [x] Story 1 — version écrite seulement sur un succès d’authentification
- [x] Story 2 — remember-me révoqué côté serveur via `sessionVersion` signé
- [x] Story 2 — cookie courant supprimé avec les attributs du handler
- [x] Story 3 — tous les parcours qui écrivent un mot de passe sont traités
- [x] Story 4 — session courante terminée, redirection et message
- [x] Story 5 — tests de sécurité ajoutés, T10 mis à jour

### Validation

- [x] Ancienne session refusée après changement de mot de passe
- [x] Ancien remember-me refusé après changement de mot de passe (rejeu serveur)
- [x] Ancien remember-me refusé après réinitialisation (rejeu serveur)
- [x] Version absente refusée
- [x] Nouveau login avec le nouveau mot de passe
- [x] Second facteur toujours exigé si le compte l’impose
- [x] Aucun impact sur les autres comptes
- [x] Tests automatisés passés (`PasswordChangeSessionRevocationTest`, `MfaRememberMeTest`, 40 tests avec les suites home, admin et le subscriber MFA)
- [x] Analyse statique : PHPStan niveau 5 sur les classes nouvelles, sans erreur de type. Le dépôt n’a pas de `phpstan.neon` ; `composer analyse` reste au niveau par défaut.
- [x] Aucun secret dans les logs ajoutés
- [x] Résultats et limites reportés dans cette epic

Règle de clôture : l’epic passe à **Implémenté** dans cet en-tête et dans `docs/epics/README.md` seulement lorsque le rejeu serveur d’un ancien cookie `REMEMBERME` est couvert par un test vert, après changement de mot de passe et après réinitialisation. L’effacement du cookie dans le navigateur courant ne suffit pas à clore.

---

## 9. Definition of Done

- Les stories 001 à 005 sont implémentées et leurs critères sont verts.
- `testT9PasswordChangeRejectsPreviousRememberMeCookie` reste vert.
- Le test T10 ne caractérise plus la survie du cookie après `bumpSessionVersion()`.
- Un test rejoue un cookie capturé avant réinitialisation par jeton et constate le refus d’accès.
- Une session authentifiée sans `auth.session_version` n’ouvre pas une route `ROLE_USER`.
- Le parcours MFA d’EPIC-SEC-MFA reste vert (`PendingMfaRememberMeSubscriber` inchangé dans son rôle).
- `vendor/` et les migrations ne changent pas.
- Cette page et l’index passent au statut **Implémenté** seulement à ce moment-là.
