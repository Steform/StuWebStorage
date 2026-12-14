# STORY-SEC-MFA-004 — Refuser l'accès tant que le second facteur est en attente

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-MFA-004 |
| Epic | [EPIC-SEC-MFA](../epics/EPIC-SEC-MFA-REMEMBER-ME.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne (environ 1 jour) |

## Histoire

En tant que système d'autorisation,

je souhaite refuser les routes protégées tant que le code e-mail obligatoire n'est pas accepté,

afin qu'une session, un cookie persistant ou une authentification restaurée ne termine pas le login à la place du second facteur.

## Description technique

Le mot de passe réussi pose déjà un jeton `ROLE_USER`. `access_control` laisse donc passer `/files`, `/profile`, `/admin` (si le rôle admin est là) et `/bug-report`. Le seul garde métier est `PendingTotpAccessSubscriber`, priorité par défaut `0` sur `kernel.request`.

Comportement actuel à conserver :

- il ne traite que la requête principale ;
- il ne fait rien si `auth.totp_pending_user_id` est absent ou ≤ 0 ;
- il ne fait rien si l'utilisateur de sécurité n'est pas cet identifiant ;
- il laisse passer les préfixes `/login/totp`, `/logout`, `/locale`, `/theme`, `/_profiler`, `/_wdt`, `/css`, `/js`, `/images` ;
- sinon il répond `302` vers `/login/totp`.

Limites à traiter dans cette story, sans remplacer ce garde par le seul correctif cookie :

1. **Cookie persistant sans session d'attente.** `RememberMeAuthenticator::supports()` retourne `false` s'il y a déjà un jeton, et `null` (lazy) s'il voit le cookie `REMEMBERME`. Une nouvelle session n'a pas `auth.totp_pending_user_id`. Le subscriber ne bloque pas. Les stories 001 et 003 doivent rendre ce cookie impossible à obtenir sur la réponse du mot de passe. Cette story ajoute le test de bout en bout et vérifie qu'aucune route protégée listée ci-dessous n'est ouvreable avec ce cookie seul. Si une régression réémettait le cookie, le test échoue. Ne pas inventer un second drapeau « ce remember-me n'a pas fait le MFA » dans le cookie signé : `signature_properties` ne porte pas cette information, et l'élargir est hors epic.

2. **`hasSession()` faux.** Le subscriber sort sans bloquer. `AbstractSessionListener` est à la priorité 128, le subscriber à 0, donc la session est en place sur une requête normale (`framework.session.enabled: true`). Documenter cette hypothèse dans un commentaire du subscriber. Ne pas élargir le garde au cas « pas de session » : une requête sans session n'a pas non plus le drapeau, et les routes publiques (`/login`, `/p/`, `/dl`) doivent rester atteignables. Le correctif du contournement Remember Me est l'absence de cookie valide, pas un blocage de toutes les requêtes sans session.

3. **Routes à couvrir par les tests**, avec drapeau d'attente présent et utilisateur correspondant : `GET /files`, `GET /profile`, `GET /admin` pour un admin, `GET /` (accueil authentifié), `POST /files` représentatif déjà protégé par `ROLE_USER`. Réponse attendue : redirection vers `/login/totp`, pas le corps de la page protégée. `GET /login/totp` et `POST /login/totp` restent autorisés. `GET /logout` reste autorisé.

4. **Routes publiques pendant l'attente.** `/dl`, `/download/public` et `/p/` ne sont pas dans la liste blanche. Avec le drapeau présent, le subscriber redirige déjà vers `/login/totp`. Conserver ce comportement : une session MFA incomplète ne sert pas non plus les téléchargements. Le tester sur `GET /dl/file/1` (ou une route `/dl` existante) : redirection vers `/login/totp`, pas un fichier.

5. **Réponse JSON.** Le subscriber envoie un `302` même pour un `POST` XHR. Cette story ne change pas le format. Le critère est l'absence du contenu protégé. Un `401` JSON pourra faire l'objet d'une autre epic.

6. **Restauration légitime.** Un `REMEMBERME` émis par la story 002, sans drapeau d'attente, ouvre les routes protégées. Cette story ne doit pas l'en empêcher. Remember Me et MFA en attente sont deux états différents : le second est uniquement le drapeau de session.

`SessionVersionSubscriber` reste inchangé. Son défaut (valeur par défaut égale à la version courante si l'attribut manque) ne doit pas être « réparé » dans cette story.

## Fichiers et composants

| Fichier | Rôle |
|---|---|
| `src/EventSubscriber/PendingTotpAccessSubscriber.php` | Garde existant. Ajustement limité à un commentaire d'hypothèse session, ou à un préfixe manquant **seulement** si un test montre qu'une route de login MFA (resend inclus) est bloquée. `/login/totp/resend` est déjà couvert par le préfixe `/login/totp`. |
| `config/packages/security.yaml` | `access_control` de `/login/totp` reste `ROLE_USER`. Ne pas le passer en `PUBLIC_ACCESS` : la page TOTP exige un utilisateur déjà passé par le mot de passe. |
| `src/Security/LoginFormAuthenticator.php` | Continue d'ouvrir la session authentifiée avant le code. Le garde, pas `access_control`, exprime l'attente MFA. |
| Stories 001 et 003 | Empêchent le cookie de sortir de cette attente. |

## Critères d'acceptation

**Given** une session dont `auth.totp_pending_user_id` est l'utilisateur connecté,  
**When** il demande `GET /files`, `GET /profile` ou `GET /`,  
**Then** la réponse est une redirection vers `/login/totp` et le corps ne contient pas le listing ni la page de profil.

**Given** cette session,  
**When** il demande `GET /login/totp` ou `POST /login/totp/resend` avec le CSRF attendu,  
**Then** la requête n'est pas redirigée comme une route interdite (la page s'affiche, ou le resend applique ses propres règles de cooldown).

**Given** un cookie `REMEMBERME` pris sur la réponse du mot de passe avant que 001 et 003 n'effacent ce vecteur, ou un cookie fabriqué comme le ferait le handler au moment du mot de passe,  
**When** il est renvoyé seul vers `GET /files`,  
**Then** après 001 et 003 ce cookie n'authentifie pas. La réponse n'est pas le listing.

**Given** un cookie émis après un code accepté (story 002),  
**When** il est renvoyé seul vers `GET /files`,  
**Then** le listing est accessible.

**Given** la session d'attente,  
**When** elle demande `GET /logout`,  
**Then** la déconnexion Symfony reste possible (le listener Remember Me efface le cookie s'il y en a un).

## Tests automatisés attendus

- Matrice courte : drapeau présent × `{/files, /profile, /, /login/totp, /logout}`.
- Cookie seul issu du POST mot de passe × `GET /files` → pas de listing.
- Cookie seul issu du POST code × `GET /files` → listing.
- Session d'attente × une URL `/dl/...` → redirection `/login/totp`.

## Cas limites

- Identifiant en session différent de l'utilisateur du jeton : le subscriber actuel ne bloque pas. Ne pas élargir ce cas dans cette story (session incohérente, déjà rejetée par la page `/login/totp` qui renvoie vers `/login`).
- Firewall `dev` (`^/(_(profiler|wdt)|css|images|js)/`, `security: false`) : ces URL n'ont pas de jeton. Le subscriber peut quand même voir la session. Les préfixes correspondants sont déjà autorisés.
- Lazy firewall : le jeton Remember Me peut être créé au premier accès sécurisé. Le test fonctionnel doit demander une route `ROLE_USER`, pas seulement une route publique.

## Dépendances

Stories 001 et 003 pour le critère « cookie du mot de passe inutilisable ». Story 002 pour le critère « cookie d'après code utilisable ». Le renforcement du subscriber, s'il se limite à des tests et à un commentaire, peut être écrit en parallèle. Ne pas merger le critère cookie avant 001 et 003.

## Definition of Done

- Les routes protégées testées renvoient vers `/login/totp` tant que le drapeau est là.
- Le contournement « session jetée, cookie du mot de passe seul » est rouge s'il donne accès à `/files`, vert une fois 001 et 003 en place.
- Le cookie légitime d'après code n'est pas bloqué.
- `SessionVersionSubscriber` et `access_control` ne sont pas détournés pour simuler ce garde.
