# STORY-SEC-SESSION-001 — Refuser une version de session absente ou obsolète

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-SESSION-001 |
| Epic | [EPIC-SEC-SESSION](../epics/EPIC-SEC-SESSION-PASSWORD.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne |

## Histoire

En tant que système d'authentification,

je veux comparer la version portée par la session à la version de sécurité du compte,

afin de ne jamais traiter une session non initialisée comme valide.

## Description technique

`SessionVersionSubscriber::onKernelRequest()` fait aujourd'hui :

```php
$sessionVersion = (int) $request->getSession()->get('auth.session_version', $user->getSessionVersion());
```

Le second argument de `Session::get()` est utilisé quand l'attribut est absent. La version courante sert alors de valeur « lue ». Une session ouverte par `RememberMeAuthenticator` n'a jamais reçu `auth.session_version` (`LoginFormAuthenticator::onAuthenticationSuccess()` n'est pas appelé sur ce chemin). Après `bumpSessionVersion()`, l'attribut manquant est encore égal à la version déjà incrémentée, et la session reste authentifiée.

Règle de remplacement :

- requête non principale, session absente, ou utilisateur qui n'est pas un `App\Entity\User` : sortir sans erreur et sans redirection ;
- attribut absent, tableau, booléen, nombre décimal, ou chaîne qui n'est pas un entier décimal : échec ;
- entier (ou chaîne d'un entier) différent de `User::getSessionVersion()` : échec ;
- égalité : laisser la requête suivre.

En cas d'échec : `Session::invalidate()`, retirer le token de sécurité de cette requête selon l'API déjà utilisée par le projet (`Security` ou token storage du firewall `main`), répondre par une redirection vers `/login`. Ne pas écrire `auth.session_version` dans cette session.

Le cast `(int)` ne suffit pas : `(int) '1abc'` vaut `1`. Accepter un entier PHP, ou une chaîne qui passe une lecture entière stricte (`0` ou un entier sans zéro en tête). Refuser les négatifs.

Une session qui porte `auth.totp_pending_user_id` pour l'utilisateur authentifié n'a pas encore de version : le formulaire ne l'écrit qu'une fois le code accepté, ou tout de suite si le code n'est pas exigé. Le subscriber ne la refuse pas. `PendingTotpAccessSubscriber` continue de limiter cette session à l'écran du code.

### Initialisation, sur un succès seulement

Le firewall tourne sur `kernel.request` à la priorité 8. Ce subscriber reste à la priorité 0. Une authentification remember-me réussie sur la requête courante doit donc avoir écrit `auth.session_version` avant le subscriber, sinon toute restauration légitime serait refusée.

Écrire la version courante :

- là où c'est déjà fait : `LoginFormAuthenticator::onAuthenticationSuccess()` quand le second facteur n'est pas en attente, et `SecurityUiController::loginTotpSubmit()` après le code accepté ;
- au succès de `RememberMeAuthenticator`, dans un listener exécuté pendant le traitement du firewall, après la validation de signature.

Ce listener ne s'exécute pas pour une session qui avait déjà un token. Il ne crée pas de cookie, ne contourne pas `PendingMfaRememberMeSubscriber`, et n'écrit pas la version lorsqu'un `auth.totp_pending_user_id` est posé pour cet utilisateur.

`processRememberMe()` renouvelle déjà le cookie pendant `consumeRememberMeCookie()`. Ce renouvellement reste celui de Symfony. Cette story ne l'annule pas et ne le déplace pas.

## Fichiers et composants

| Fichier | Rôle |
|---|---|
| `src/EventSubscriber/SessionVersionSubscriber.php` | Comparaison stricte, invalidation, redirection. |
| Nouveau listener de succès remember-me, sous `src/EventSubscriber/` ou `src/Security/` | Écrit `auth.session_version` après une authentification remember-me acceptée. |
| `src/Security/LoginFormAuthenticator.php` | Déjà l'écriture sur le succès formulaire hors MFA. Ne pas y déplacer le cas remember-me. |
| `src/Controller/SecurityUiController.php` | Déjà l'écriture après le code e-mail. |
| `src/EventSubscriber/PendingMfaRememberMeSubscriber.php` | Inchangé. |

## Critères d'acceptation

**Given** une session dont le token est un `User` et dont `auth.session_version` est absent,  
**When** une route protégée est demandée,  
**Then** la réponse redirige vers `/login` et la session authentifiée n'est plus réutilisable.

**Given** le même compte avec `auth.session_version` égal à une version inférieure à `User::getSessionVersion()`,  
**When** une route protégée est demandée,  
**Then** la réponse redirige vers `/login`.

**Given** `auth.session_version` égal à `User::getSessionVersion()`,  
**When** une route protégée autorisée pour ce compte est demandée,  
**Then** l'accès suit le comportement actuel.

**Given** une requête sans utilisateur authentifié,  
**When** le subscriber s'exécute,  
**Then** il ne lève pas d'erreur et ne redirige pas vers `/login` à cause de la version.

**Given** un cookie `REMEMBERME` encore valide au sens de la story 002,  
**When** il ouvre une session neuve,  
**Then** cette session reçoit `auth.session_version` pendant le succès d'authentification, et le subscriber de priorité 0 la laisse passer.

**Given** une session déjà authentifiée sans attribut,  
**When** le subscriber la refuse,  
**Then** il n'écrit pas la version courante pour la conserver.

## Tests automatisés attendus

Couverts par la story 005 : version absente, version obsolète, version courante, anonyme, remember-me encore valide qui initialise la version.
