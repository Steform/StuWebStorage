# EPIC SEC-MFA — Remember Me après le second facteur

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-SEC-MFA |
| Statut | **Implémenté** |
| Auteur | Stephane H. |
| Date | 2026-12-07 |
| Projet | StuWebStorage (Symfony 8.1.0 verrouillé dans `composer.lock`, PHP ≥ 8.4, firewall `main`) |
| S’appuie sur | `config/packages/security.yaml`, `App\Security\LoginFormAuthenticator`, `App\Controller\SecurityUiController`, `App\EventSubscriber\PendingTotpAccessSubscriber`, `App\Service\Auth\TrustedDeviceService` |
| Stories | [`STORY-SEC-MFA-001`](../stories/STORY-SEC-MFA-001.md) à [`STORY-SEC-MFA-006`](../stories/STORY-SEC-MFA-006.md) |
| Index | [`docs/epics/README.md`](./README.md) |

Aucune modification de code n’est portée par ce document. Il décrit le correctif à faire développer.

---

## 0. Contexte métier

La connexion d’un compte se fait par e-mail et mot de passe. Le second facteur est un code numérique à 6 chiffres envoyé par e-mail (`random_int(100000, 999999)`), valable le temps configuré par `APP_TOTP_CHALLENGE_TTL_SECONDS` (exemple : 300 secondes). Ce n’est pas un TOTP RFC 6238 : il n’y a pas de secret partagé dans l’application.

`User::$totpEnabled` vaut `true` par défaut. L’invitation (`UserInvitationService`) et le setup (`SetupController`) forcent aussi `true`. Aucun écran de profil ne le désactive. Le chemin « MFA absent » existe toutefois dans le code : si `isTotpEnabled()` est faux, `LoginFormAuthenticator::onAuthenticationSuccess()` n’ouvre pas `/login/totp`.

La case « Se souvenir de moi » (`templates/security/login.html.twig`, champ `_remember_me`) déclenche aujourd’hui **deux effets distincts** :

1. Le cookie persistant Symfony `REMEMBERME` (durée `2592000` secondes, soit 30 jours, `security.yaml`).
2. Après un code e-mail accepté, une ligne `trusted_device` (`auth.totp_remember` dans la session, puis `TrustedDeviceService::trustDevice()`), valable 6 mois, qui saute le code e-mail aux connexions suivantes depuis la même empreinte (User-Agent, `Accept-Language`, IP).

Ces deux effets ne sont pas interchangeables. Un cookie `REMEMBERME` ne doit pas créer d’appareil de confiance. Un appareil de confiance ne doit pas être traité comme un cookie Remember Me.

---

## 1. Vulnérabilité

### 1.1 Ordre réel, Symfony 8.1.0

Paquets verrouillés : `symfony/security-http`, `symfony/security-bundle` et `symfony/security-core` en **v8.1.0**.

Le firewall `main` déclare `remember_me` avec `secret`, `lifetime` et `path` uniquement. Il n’y a ni `service`, ni `token_provider`. `RememberMeFactory` instancie donc `SignatureRememberMeHandler` (cookie signé, pas de jeton en base).

`AuthenticatorManager::handleAuthenticationSuccess()` fait, dans cet ordre :

1. Pose le jeton dans le token storage.
2. Appelle `LoginFormAuthenticator::onAuthenticationSuccess()` (redirection vers `/login/totp` si le MFA est requis, et écriture de `auth.totp_pending_user_id`).
3. Émet `InteractiveLoginEvent` si l’authentificateur est interactif.
4. Émet `LoginSuccessEvent` sur le dispatcher du firewall `security.event_dispatcher.main`.

Sur ce dispatcher, deux listeners Symfony sont enregistrés :

| Listener | Événement | Priorité |
|---|---|---|
| `CheckRememberMeConditionsListener::onSuccessfulLogin` | `LoginSuccessEvent` | **-32** |
| `RememberMeListener::onSuccessfulLogin` | `LoginSuccessEvent` | **-64** |

`CheckRememberMeConditionsListener` active le `RememberMeBadge` si le paramètre `_remember_me` est un booléen vrai (`filter_var`, `FILTER_VALIDATE_BOOL`). La valeur `1` de la case coche est vraie. `always_remember_me` reste à sa valeur par défaut `false`.

`RememberMeListener`, si le passport contient un `RememberMeBadge` :

1. Appelle toujours `RememberMeHandlerInterface::clearRememberMeCookie()`.
2. Si le badge est activé, appelle `createRememberMeCookie()`.

Le handler écrit le cookie dans l’attribut de requête `ResponseListener::COOKIE_ATTR_NAME` (`_security_remember_me_cookie`). `ResponseListener` (priorité par défaut sur `kernel.response`) le copie ensuite sur la réponse HTTP. Le nom de cookie par défaut est `REMEMBERME`. `clearRememberMeCookie()` pose un cookie de valeur nulle et d’expiration `1` (effacement navigateur). Il n’invalide pas une copie déjà extraite du cookie : `SignatureRememberMeHandler` ne stocke aucun jeton serveur. Sa documentation de classe le dit explicitement.

`RegisterGlobalSecurityEventListenersPass` recopie les listeners `LoginSuccessEvent` du dispatcher global vers le dispatcher du firewall. Un subscriber applicatif sur `LoginSuccessEvent` est donc bien exécuté, à la priorité déclarée.

### 1.2 Défaut

`LoginFormAuthenticator::authenticate()` ajoute **toujours** un `RememberMeBadge`. Le succès du mot de passe est déjà un `LoginSuccessEvent`, avant la saisie du code e-mail.

Si la case est cochée, la réponse de redirection vers `/login/totp` contient un `Set-Cookie: REMEMBERME` valide. Le garde `PendingTotpAccessSubscriber` ne regarde que `auth.totp_pending_user_id` dans la session courante. `RememberMeAuthenticator::supports()` ne s’exécute que s’il n’y a pas déjà de jeton en session. En jetant le cookie de session et en ne renvoyant que `REMEMBERME`, une nouvelle session est ouverte par `RememberMeAuthenticator`, sans drapeau MFA, et `access_control` accorde `ROLE_USER` sur `/files`.

Le mot de passe seul suffit alors à obtenir une session complète, pour la durée de vie du cookie.

### 1.3 Impact

Toute personne qui connaît le mot de passe d’un compte dont le MFA est actif obtient l’accès aux fichiers, aux partages et aux actions du rôle, sans boîte mail. Le cookie volé sur cette réponse reste valable 30 jours. La signature inclut par défaut la propriété `password` (`signature_properties` non surchargé, défaut `['password']`). Un changement de mot de passe rend donc les cookies déjà émis invalides à `SignatureHasher::verifySignatureHash()`. Un simple `bumpSessionVersion()` ne le fait pas : `sessionVersion` ne fait pas partie de la signature.

---

## 2. Objectifs

### Fonctionnels

- Le mot de passe, lorsque le MFA est requis, ouvre uniquement l’écran `/login/totp`.
- Aucun cookie `REMEMBERME` valide n’est présent sur cette réponse.
- Si l’utilisateur a coché la case, le cookie est émis sur la réponse qui suit un code e-mail accepté.
- Sans la case, aucun cookie persistant n’est émis après le code.
- Une session qui porte encore `auth.totp_pending_user_id` ne peut pas utiliser les routes protégées.
- Un cookie `REMEMBERME` obtenu avant la fin du MFA ne restaure pas une session applicative.
- Un compte sans MFA (`isTotpEnabled() === false`) conserve l’émission du cookie au succès du mot de passe.
- Un appareil déjà reconnu par `TrustedDeviceService::isTrustedDevice()` conserve le saut du code e-mail et l’émission du cookie au succès du mot de passe.
- La case cochée continue, après le code accepté, d’enregistrer l’appareil de confiance. Ce second effet reste indépendant du cookie.

### Techniques

- Intervenir sur `LoginSuccessEvent` **après** la priorité -32 et **avant** la priorité -64, en appelant `RememberMeBadge::disable()` lorsque le MFA est en attente.
- Après le code accepté, appeler `RememberMeHandlerInterface::createRememberMeCookie()` (alias déjà déclaré : `FirewallAwareRememberMeHandler`).
- Réémettre un effacement de cookie après la priorité -64 tant que le MFA est en attente, pour couvrir un badge qui serait encore activé.
- Ne pas introduire `PersistentRememberMeHandler` ni de migration.
- Ne pas modifier `vendor/`.

---

## 3. Périmètre

| Inclus | Exclu |
|---|---|
| Firewall `main`, authentificateur de formulaire, cookie `REMEMBERME` | Changement d’algorithme du code e-mail, durée du code, modèle `LoginTotpChallenge` |
| Ordre badge / handler décrit ci-dessus | `PersistentRememberMeHandler`, table de jetons, migration Doctrine |
| Effacement du cookie sur la réponse qui entre dans le MFA | Révocation unitaire d’un cookie déjà copié avant ce correctif |
| Garde d’accès pendant `auth.totp_pending_user_id` | Réécriture de `SessionVersionSubscriber` |
| Conservation du chemin appareil de confiance et du chemin sans MFA | Durcissement de l’empreinte d’appareil (IP, User-Agent) |
| Tests fonctionnels listés dans la story 006 | Limitation de débit du login, politique de mot de passe |
| | Rotation de `APP_SECRET` |
| | Ajout de `sessionVersion` dans `signature_properties` |

Le défaut voisin « `SessionVersionSubscriber` prend la version courante comme valeur par défaut si `auth.session_version` est absent, donc un remember-me restauré survit à `bumpSessionVersion()` » est réel (`src/EventSubscriber/SessionVersionSubscriber.php`). Il est **hors** de cette epic. Le changer ici mélangerait deux correctifs. La story 006 le caractérise par un test, sans en faire un critère de correction. Le suivi est [EPIC-SEC-SESSION](./EPIC-SEC-SESSION-PASSWORD.md) : tant que cette epic n’est pas implémentée, le test T10 conserve le comportement actuel.

`RememberMePolicyService` est enregistré dans `config/services.yaml` et n’est appelé par aucun autre code de `src/`. Le firewall lit sa durée dans `security.yaml`. Cette epic ne le branche pas.

---

## 4. Solution retenue

Trois options ont été comparées sur le code installé.

### Option A — Retirer le `RememberMeBadge` quand le MFA est requis

Dans `authenticate()`, n’ajouter le badge que si le MFA n’est pas requis. `RememberMeListener` sort alors immédiatement (`hasBadge` faux) et n’appelle ni `clear` ni `create`.

Avantage : pas de cookie créé. Inconvénient : la décision MFA est dupliquée avant `onAuthenticationSuccess()`, et l’absence de badge **empêche aussi l’effacement** que le listener fait aujourd’hui à chaque login réussi. Un cookie valide déjà présent dans le navigateur resterait envoyé avec la session MFA en attente. Ce n’est pas le contournement décrit (il faut jeter la session), mais ce n’est pas non plus l’API prévue pour « empêcher la création ».

### Option B — `RememberMeBadge::disable()` entre les deux listeners Symfony

`disable()` existe et son commentaire indique qu’il sert à supprimer la création après activation. Un subscriber à la priorité **-48** :

- voit déjà `auth.totp_pending_user_id`, posé dans `onAuthenticationSuccess()` avant l’événement ;
- désactive le badge après `CheckRememberMeConditionsListener` (-32) et avant `RememberMeListener` (-64).

`RememberMeListener` efface alors le cookie et ne le recrée pas. Les comptes sans drapeau d’attente (MFA désactivé, appareil de confiance) ne passent pas dans ce subscriber : le badge reste activé et le cookie part avec la redirection de fin de login.

Avantage : une seule source de vérité pour « MFA en attente » (la session déjà écrite), pas de duplication de `isTrustedDevice()`, effacement aligné sur le comportement actuel du listener. Inconvénient : si un jour le badge est retiré du passport, ce subscriber ne peut plus le désactiver, et le listener Symfony ne passe plus par là.

### Option C — N’effacer qu’après coup

Appeler `clearRememberMeCookie()` dans `onAuthenticationSuccess()` est **inefficace** : cet appel a lieu avant `LoginSuccessEvent`. `RememberMeListener` (-64) réécrit ensuite l’attribut de requête avec un cookie valide. L’effacement utile est un listener de priorité **strictement inférieure à -64** (par exemple -80), donc après la création éventuelle, et avant `ResponseListener`.

### Recommandation

**B puis C.** La story 001 désactive le badge à -48. La story 003 efface à -80 tant que le MFA est en attente. Les deux s’appuient sur le drapeau de session déjà posé. La story 002 crée le cookie seulement dans `loginTotpSubmit()`, après `validateLoginChallenge()`.

Cette combinaison reste valide avec `SignatureRememberMeHandler` et avec l’alias `RememberMeHandlerInterface` → `FirewallAwareRememberMeHandler`. Elle ne demande pas de changer `security.yaml`, sauf si un test prouve qu’un autre firewall se met à émettre un remember-me (aujourd’hui `dev` a `security: false`).

---

## 5. Critères d’acceptation globaux

1. Compte avec MFA, case cochée, mot de passe correct : réponse vers `/login/totp`, en-tête `Set-Cookie` de `REMEMBERME` absent ou cookie d’effacement (valeur vide, expiration passée). Aucune valeur signée utilisable.
2. Même parcours, code e-mail correct : réponse vers `/`, cookie `REMEMBERME` présent, `HttpOnly`, chemin `/`, durée conforme à `lifetime: 2592000`.
3. Même parcours, case non cochée, code correct : pas de cookie `REMEMBERME` valide, appareil de confiance non créé.
4. Cookie capturé sur la réponse du mot de passe (avant correctif, ou tentative résiduelle) : requête suivante sans cookie de session vers `/files` refusée (redirection login ou équivalent non authentifié), pas de listing de fichiers.
5. Compte avec `isTotpEnabled() === false` et case cochée : cookie émis dès le succès du mot de passe, pas d’étape `/login/totp`.
6. Appareil déjà de confiance et case cochée : pas d’étape `/login/totp`, cookie émis au succès du mot de passe, pas de second enregistrement d’appareil déclenché par le cookie lui-même.
7. Case cochée et code accepté : une ligne `trusted_device` est créée, comme aujourd’hui, **et** le cookie est créé. Les deux restent deux mécanismes.
8. Déconnexion (`app_logout`) : le listener Symfony existant efface `REMEMBERME` (`LogoutEvent` → `RememberMeListener::clearCookie`). Le correctif ne retire pas ce comportement.
9. Aucune migration, aucun changement de `vendor/`.

---

## 6. Risques et dépendances

- **Cookies déjà volés avant déploiement.** `SignatureRememberMeHandler` ne peut pas les révoquer un par un. Ils restent valides jusqu’à expiration (30 jours) ou jusqu’à un changement de mot de passe (propriété signée `password`). Le communiquer à l’exploitation. Une rotation de `APP_SECRET` invaliderait aussi tous les cookies et tous les jetons signés avec `kernel.secret` : hors périmètre.
- **Priorités.** -48 et -80 sont libres dans le code applicatif actuel (aucun listener `LoginSuccessEvent` dans `src/`). Un listener ajouté ailleurs à la même priorité rend l’ordre entre eux indéfini. Les stories fixent ces priorités et demandent de ne pas en ajouter d’autre sur cet événement sans les réserver.
- **Dispatcher.** Le subscriber doit écouter `LoginSuccessEvent`. Le compiler pass Symfony recopie cet événement vers `security.event_dispatcher.main`. Le vérifier par le test 006, pas seulement par lecture du conteneur.
- **Effacement pendant un login MFA.** Le navigateur de l’utilisateur perd un ancien `REMEMBERME` dès le succès du mot de passe, comme aujourd’hui lorsque la case n’est pas cochée (le listener efface dès que le badge est présent). S’il abandonne le code, il devra recocher la case à la prochaine connexion. C’est le comportement déjà produit par `RememberMeListener` ; cette epic le conserve et retire seulement la recréation prématurée.
- **`auth.totp_remember`.** Aujourd’hui le drapeau vaut vrai dès que `_remember_me` est une chaîne non vide. Symfony, lui, utilise `FILTER_VALIDATE_BOOL`. La story 002 aligne la décision d’émission du cookie sur le booléen Symfony. La valeur envoyée par le formulaire reste `1`.
- **Tests e-mail.** Le code en clair est dans le corps du mail (`totpCode`) et dans `TotpEmailNotificationService::$messages`. Ce tableau ne survit pas au redémarrage du kernel entre deux requêtes de `WebTestCase`. Les tests fonctionnels lisent le mail capturé par le profiler / `MailerAssertionsTrait`, pas `getMessages()` après une seconde requête.
- **Appareil de confiance.** L’empreinte dépend de l’IP, du User-Agent et de `Accept-Language`. Les tests qui veulent ce chemin doivent renvoyer les mêmes en-têtes et la même IP.

---

## 7. Stratégie de validation

Tests fonctionnels Symfony (`WebTestCase`) sur le firewall `main`, décrits dans la story 006. Chaque story 001 à 005 a en plus ses propres cas Given / When / Then, repris par 006 pour ne pas les perdre.

Vérifications manuelles minimales, sur un compte de test, après implémentation :

- Cocher la case, s’arrêter sur `/login/totp`, supprimer le cookie de session dans le navigateur, recharger `/files`.
- Terminer le code, fermer le navigateur, rouvrir `/files` avec le seul cookie `REMEMBERME`.
- Rejouer la connexion depuis un appareil déjà présent dans `trusted_device`.

Pas d’attaque sur des comptes réels. Pas de modification des données de production.

---

## 8. Definition of Done

- Les stories 001 à 006 sont implémentées et leurs critères d’acceptation sont verts.
- Le test « session jetée, seul `REMEMBERME` issu du POST mot de passe » échoue à ouvrir `/files`.
- Le test « code accepté et case cochée » montre un cookie utilisable pour une requête suivante sans session.
- Les chemins sans MFA et appareil de confiance restent verts.
- `vendor/` et les migrations ne changent pas.
- Cette epic passe au statut **Implémenté** dans le tableau d’en-tête et dans `docs/epics/README.md` seulement quand 006 est verte.

---

## 9. Ordre d’implémentation

1. [STORY-SEC-MFA-001](../stories/STORY-SEC-MFA-001.md) — désactiver le badge.
2. [STORY-SEC-MFA-003](../stories/STORY-SEC-MFA-003.md) — effacer après le listener Symfony.
3. [STORY-SEC-MFA-002](../stories/STORY-SEC-MFA-002.md) — créer le cookie après le code.
4. [STORY-SEC-MFA-005](../stories/STORY-SEC-MFA-005.md) — non-régression appareil de confiance et compte sans MFA.
5. [STORY-SEC-MFA-004](../stories/STORY-SEC-MFA-004.md) — garde d’accès, une fois le cookie tardif en place.
6. [STORY-SEC-MFA-006](../stories/STORY-SEC-MFA-006.md) — filet de tests.

001 et 003 peuvent être développées dans la même branche : 003 n’a de sens qu’avec le drapeau d’attente déjà écrit par le login actuel. 002 dépend de 001, sinon le cookie existe déjà avant le code. 005 se valide dès que 001 et 002 existent. 004 se referme après 001 et 003. 006 s’écrit en dernier et fige l’ensemble.
