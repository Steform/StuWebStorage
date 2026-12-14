# STORY-SEC-MFA-005 — Conserver les appareils de confiance et le login sans MFA

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-MFA-005 |
| Epic | [EPIC-SEC-MFA](../epics/EPIC-SEC-MFA-REMEMBER-ME.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne (environ 1 jour) |

## Histoire

En tant qu'utilisateur dont l'appareil est déjà reconnu, ou dont le compte n'exige pas le code e-mail,

je souhaite que « Se souvenir de moi » continue de poser le cookie au succès du mot de passe,

afin que le correctif MFA ne change pas la règle métier de ces deux parcours.

## Description technique

`LoginFormAuthenticator::onAuthenticationSuccess()` n'appelle `startTotpStep()` que si `isTotpEnabled()` est vrai **et** `TrustedDeviceService::isTrustedDevice()` est faux. Sinon il écrit `auth.session_version` et renvoie vers l'accueil. Il ne pose pas `auth.totp_pending_user_id`.

Les stories 001 et 003 ne désactivent et n'effacent le cookie que si ce drapeau est présent. Ces deux parcours ne doivent donc pas entrer dans le subscriber. Le `RememberMeBadge` reste sur le passport, `CheckRememberMeConditionsListener` l'active si la case est cochée, `RememberMeListener` crée le cookie. Aucun appel à `createRememberMeCookie()` dans le contrôleur n'est nécessaire ici : l'émission native au `LoginSuccessEvent` reste la bonne pour un login **terminé** dès le mot de passe.

Règles à figer par des tests, sans les réécrire :

- Appareil de confiance : ligne `trusted_device` dont l'empreinte égale `TrustedDeviceService::computeFingerprint()` (SHA-256 de `User-Agent`, `Accept-Language` et IP, séparés par `|`) et `trustedUntil` dans le futur (`isStillTrusted()`). Durée à la création : 6 mois (`computeExpiration()`, `P6M`).
- Le cookie `REMEMBERME` n'écrit pas dans `trusted_device`. Seul `loginTotpSubmit()` le fait, et seulement si le souhait booléen est vrai, après un code accepté.
- Un appareil de confiance ne dispense pas de la case à cocher pour obtenir `REMEMBERME`. Sans la case, le badge n'est pas activé, le listener efface un ancien cookie et n'en crée pas. C'est le comportement Symfony actuel. Le conserver.
- Un compte `isTotpEnabled() === false` ne reçoit pas de code et n'obtient pas de ligne `trusted_device` via `startTotpStep()` (cette méthode n'est pas appelée). Le cookie suit uniquement la case.
- En production, l'invitation et le setup forcent `totpEnabled` à vrai, et aucun contrôleur de `src/` ne le passe à faux. Le chemin reste testé quand même, parce que `onAuthenticationSuccess()` le contient.

Ne pas élargir l'empreinte, ne pas raccourcir les 6 mois, ne pas faire du cookie une preuve d'appareil.

## Fichiers et composants

| Fichier | Rôle |
|---|---|
| `src/Security/LoginFormAuthenticator.php` | Condition `isTotpEnabled()` et `isTrustedDevice()`. Ne pas la déplacer dans le subscriber Remember Me. |
| `src/Service/Auth/TrustedDeviceService.php` | `isTrustedDevice()`, `trustDevice()`, `computeFingerprint()`. |
| `src/Entity/TrustedDevice.php` | Durée portée par `trustedUntil`. |
| `src/Controller/SecurityUiController.php` | `trustDevice()` reste dans `loginTotpSubmit()`, pas dans le handler Remember Me. |
| `src/EventSubscriber/PendingMfaRememberMeSubscriber.php` (nom de la story 001) | Doit ignorer ces parcours. |

## Critères d'acceptation

**Given** un utilisateur MFA et une ligne `trusted_device` valide pour l'IP, le User-Agent et `Accept-Language` de la requête, et `_remember_me=1`,  
**When** le mot de passe est correct,  
**Then** la réponse n'est pas une redirection vers `/login/totp`, aucun code n'est envoyé, `auth.totp_pending_user_id` est absent, et un cookie `REMEMBERME` valide est présent.

**Given** le même appareil de confiance sans `_remember_me`,  
**When** le mot de passe est correct,  
**Then** il n'y a pas d'étape code, et la réponse ne contient pas de cookie `REMEMBERME` valide.

**Given** un utilisateur avec `isTotpEnabled() === false` et `_remember_me=1`,  
**When** le mot de passe est correct,  
**Then** même résultat : pas de `/login/totp`, cookie valide, pas de nouvelle ligne `trusted_device`.

**Given** un utilisateur MFA sans appareil de confiance, case cochée, code ensuite accepté,  
**When** `loginTotpSubmit()` se termine,  
**Then** une ligne `trusted_device` existe pour cette empreinte **et** le cookie de la story 002 existe. Supprimer le cookie et se reconnecter avec le même User-Agent, la même langue et la même IP saute le code. Le cookie n'est pas requis pour ce saut.

**Given** un cookie `REMEMBERME` valide et aucun enregistrement `trusted_device`,  
**When** une connexion par mot de passe est faite depuis une autre IP,  
**Then** le code e-mail est exigé. Le cookie ne remplace pas l'appareil de confiance. (La restauration du cookie sans repasser par le formulaire reste, elle, le rôle de `RememberMeAuthenticator`, story 002.)

## Tests automatisés attendus

- Appareil de confiance + case → cookie au mot de passe, zéro mail de code.
- Appareil de confiance sans case → pas de cookie valide.
- `totpEnabled` faux + case → cookie au mot de passe.
- Après un MFA complet avec case : la connexion formulaire suivante, même empreinte, n'envoie pas de code.
- Cookie présent, empreinte inconnue : le formulaire exige le code.

Les tests d'empreinte fixent `HTTP_USER_AGENT`, `HTTP_ACCEPT_LANGUAGE` et l'IP client (`REMOTE_ADDR`) de façon identique entre l'enregistrement et la vérification.

## Cas limites

- Empreinte expirée (`trustedUntil` dans le passé) : `isTrustedDevice()` est faux, le MFA s'applique, les stories 001 et 003 s'appliquent.
- Même utilisateur, User-Agent différent : autre empreinte, MFA requis. Ne pas assouplir.
- `getMessages()` / mail : le parcours appareil de confiance ne doit pas appeler `sendTotpCode()`. L'assertion « aucun mail TOTP » fait partie du test.

## Dépendances

Stories 001 et 003 (le subscriber ne doit pas toucher ces parcours). Story 002 pour le critère « case + code crée à la fois l'appareil et le cookie ». Cette story est surtout une non-régression : peu de code nouveau si 001 est écrite avec le drapeau de session comme seule condition.

## Definition of Done

- Les cinq critères ci-dessus sont automatisés.
- Aucune écriture `trusted_device` n'a été ajoutée dans le handler Remember Me.
- La durée de 6 mois et la fonction d'empreinte sont inchangées.
