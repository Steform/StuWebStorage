# STORY-SEC-MFA-006 — Tests de non-régression et de sécurité

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-MFA-006 |
| Epic | [EPIC-SEC-MFA](../epics/EPIC-SEC-MFA-REMEMBER-ME.md) |
| Statut | **Implémenté** |
| Complexité | Élevée (environ 1,5 à 2 jours) |

## Histoire

En tant qu'équipe qui maintient l'authentification,

je souhaite une suite automatisée qui rejoue le contournement Remember Me et les parcours légitimes,

afin qu'une modification ultérieure du firewall ne réouvre pas la faille sans faire échouer un test.

## Description technique

Il n'existe pas aujourd'hui de test fonctionnel de `POST /login/check` ni de `/login/totp` (recherche dans `tests/` : aucun appel login de ce flux). Les tests fichiers désactivent le MFA avec `setTotpEnabled(false)` pour ne pas entrer dans ce parcours. Cette story ajoute une classe dédiée, par exemple `tests/Functional/Security/MfaRememberMeTest.php`, en `WebTestCase`.

Infrastructure de test déjà disponible :

- firewall `main` surchargé dans `config/packages/test/security.yaml` par un provider en chaîne, Remember Me inchangé (pas redéclaré, donc toujours `SignatureRememberMeHandler`, secret de test, `lifetime` 2592000) ;
- `symfony/browser-kit` ;
- envoi du code par `TotpEmailNotificationService`, champ de contexte `totpCode` du `TemplatedEmail`.

Lire le code via le mail capturé pendant la requête de login (`MailerAssertionsTrait` du FrameworkBundle, message envoyé sur cette requête). Ne pas relire `TotpEmailNotificationService::getMessages()` après un second `request()` : le kernel de test redémarre et le tableau est vide.

CSRF : le formulaire envoie `_csrf_token` pour l'identifiant `authenticate`. Le client de test récupère le jeton sur `GET /login`.

Cookie : nom `REMEMBERME`. Une valeur d'effacement a une expiration passée ou une valeur vide. Une valeur utilisable est celle qui, seule, fait accepter `RememberMeAuthenticator`.

Helper de test recommandé, local à la classe : poser un utilisateur en base, suivre ou non les redirections selon le cas, séparer le cookie de session du cookie `REMEMBERME`.

### Cas à couvrir

| Id | Cas | Résultat attendu |
|---|---|---|
| T1 | MFA, `_remember_me=1`, mot de passe correct | Redirection `/login/totp`. Cookie `REMEMBERME` de cette réponse inutilisable. |
| T2 | MFA, sans `_remember_me`, mot de passe correct | `/login/totp`. Pas de cookie valide. |
| T3 | MFA désactivé, `_remember_me=1` | Pas de `/login/totp`. Cookie valide. Requête suivante sans session : accès `/files` (ou page authentifiée équivalente de ce compte). |
| T4 | Appareil de confiance, `_remember_me=1` | Pas de mail de code. Cookie valide dès le mot de passe. |
| T5 | T1 puis on ne garde que `REMEMBERME` et on appelle `GET /files` | Pas de listing. Redirection vers la connexion (pas vers une session déjà complète). |
| T6 | T1, code correct, case demandée | Cookie valide. Session PHP retirée. `GET /files` authentifié. |
| T7 | Cookie émis par un login complet antérieur, puis nouveau login MFA interrompu | Le cookie **copié avant** ce login reste valide : `SignatureRememberMeHandler` ne le révoque pas. Le `Set-Cookie` de la réponse MFA, lui, ne doit pas être une nouvelle valeur utilisable. Le test distingue les deux cookies. |
| T8 | Déconnexion après T6 | `GET /logout` (route `app_logout`). Réponse suivante sans session : `REMEMBERME` refusé. `RememberMeListener` écoute `LogoutEvent` et appelle `clearCookie()`. |
| T9 | Changement de mot de passe après T6 | Le hash fait partie de `signature_properties` (défaut `password`). L'ancien cookie est rejeté par `SignatureHasher::verifySignatureHash()`. Utiliser le service déjà responsable (`ProfileUpdateService::confirmPasswordChange()` ou un changement de hash équivalent en test) puis rejouer le cookie. |
| T10 | `User::bumpSessionVersion()` après T6, mot de passe inchangé | Comportement **actuel** à caractériser, pas à corriger dans cette epic : le cookie reste accepté, et `SessionVersionSubscriber` ne coupe pas la session restaurée parce que l'attribut absent prend la version courante comme défaut. Le test se nomme de façon explicite (`testRememberMeSurvivesSessionVersionBumpUntilPasswordChanges`) et pointe vers l'epic, section périmètre exclu. [EPIC-SEC-SESSION](../epics/EPIC-SEC-SESSION-PASSWORD.md) est l'epic qui change ce résultat. Le test se met à jour dans cette epic, au moment de son implémentation, pas silencieusement ici. |
| T11 | Cookie dont `expires` est dans le passé | `SignatureHasher::acceptSignatureHash()` lève `ExpiredSignatureException`, enveloppée en `AuthenticationException`. Pas d'accès. |
| T12 | Session avec `auth.totp_pending_user_id`, `GET /files`, `GET /profile`, `GET /`, `GET /login/totp` | Les trois premières redirigent vers `/login/totp`. La dernière affiche le formulaire. |

T5 est le test de la vulnérabilité. Il doit échouer sur le code d'avant correctif et passer après 001 et 003.

## Fichiers et composants

| Fichier | Rôle |
|---|---|
| `tests/Functional/Security/MfaRememberMeTest.php` | Nouvelle classe. Aucun test login existant à étendre. |
| `src/Service/Notification/TotpEmailNotificationService.php` | Source du code, via le mail. |
| `src/EventSubscriber/PendingTotpAccessSubscriber.php` | T12. |
| `src/EventSubscriber/SessionVersionSubscriber.php` | T10, lecture seule. |
| `config/packages/test/security.yaml` | Ne pas y désactiver `remember_me`. |

## Critères d'acceptation

**Given** la classe de test exécutée sur le kernel `test`,  
**When** les cas T1 à T12 tournent,  
**Then** chacun respecte la colonne « résultat attendu », T10 inclus dans son rôle de caractérisation.

**Given** le correctif 001 à 005,  
**When** T5 est lancé,  
**Then** il est vert.

**Given** un développeur qui retire l'appel `disable()` ou la priorité -80,  
**When** T1 ou T5 est lancé,  
**Then** le test échoue.

## Tests automatisés attendus

Cette story **est** la suite automatisée. Elle reprend les assertions des stories 001 à 005 pour qu'une seule classe reste le filet de sécurité. Les tests plus petits ajoutés au fil des stories peuvent y être déplacés pour éviter deux implémentations du même login.

Pas de test qui appelle le SMTP réel. Pas de test qui dépend de l'horloge de production : l'expiration T11 se fabrique avec un cookie dont la date est déjà passée, ou avec le handler et une attente simulée si le projet a déjà un moyen de figer l'horloge. `SignatureRememberMeHandler` utilise `time()` directement. Pour T11, construire un cookie expiré via `RememberMeDetails` n'est pas nécessaire : un cookie dont le timestamp encodé est dans le passé suffit, en réutilisant la forme produite par le handler sur un utilisateur de test puis en substituant l'expiration, **ou** en documentant dans le test que l'on s'appuie sur `ExpiredSignatureException` à travers un cookie modifié. Si la fabrication manuelle est fragile, marquer T11 comme test du handler avec un double de `SignatureHasher` n'est pas fidèle. Préférer un cookie réel émis avec une configuration de test `lifetime` très courte n'est pas possible sans changer `security.yaml` de test pour toute la suite. **Décision :** T11 modifie le timestamp d'un cookie capturé pour une date passée et vérifie le rejet. Si le format interne rend cette mutation trop couplée à Symfony, remplacer T11 par un test d'intégration qui appelle `SignatureHasher::acceptSignatureHash()` avec `expires` dans le passé et attend `ExpiredSignatureException`. Cette seconde forme est autorisée et doit être commentée comme substitut.

## Cas limites

- Suivre les redirections (`followRedirects`) mélange les `Set-Cookie`. Pour T1, ne pas suivre : inspecter la première réponse de `/login/check`.
- Le firewall lazy peut n'authentifier le cookie qu'à l'accès à une route sécurisée. T5 et T6 ciblent `/files`, pas `/login`.
- Les fixtures doivent créer un utilisateur actif, un mot de passe connu, et les rôles minimaux pour ouvrir `/files` (`ROLE_USER` est ajouté par `User::getRoles()`). Si `/files` exige aussi le module stockage ou `ROLE_SHARE`, utiliser la route authentifiée la plus simple déjà employée par les tests fonctionnels existants et le noter dans le test. Le critère reste « page qui exige un utilisateur complètement connecté », pas un fichier précis.
- Ne pas afficher le code e-mail ni le secret dans les messages d'assertion.

## Dépendances

Stories 001, 002, 003, 004 et 005. La classe peut être créée plus tôt avec T5 en échec attendu ; elle n'est mergée verte qu'avec le correctif.

## Definition of Done

- `tests/Functional/Security/MfaRememberMeTest.php` (ou chemin équivalent sous `tests/Functional`) contient T1 à T12.
- La suite est verte avec le correctif.
- T10 documente la limite `bumpSessionVersion` sans la corriger.
- Aucun compte réel, aucun envoi SMTP hors transport de test.
