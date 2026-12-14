# STORY-SEC-SESSION-004 — Terminer la session qui change le mot de passe

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-SESSION-004 |
| Epic | [EPIC-SEC-SESSION](../epics/EPIC-SEC-SESSION-PASSWORD.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne |

## Histoire

En tant qu'utilisateur qui vient de changer son mot de passe,

je veux être informé qu'une nouvelle connexion est nécessaire,

afin de comprendre pourquoi ma session se termine.

## Description technique

Comportement retenu (epic, section 4.6) : la session qui vient d'écrire le mot de passe est fermée tout de suite, puis le navigateur est envoyé vers la page de connexion. Elle n'est pas réauthentifiée avec le token courant. La réponse n'émet pas de cookie `REMEMBERME` utilisable.

État actuel à remplacer pour le changement connecté : `ProfileController::confirmPasswordChange()` redirige vers `/profile` et ajoute `profile.success.password_updated`. La session garde l'ancien `auth.session_version`. Le flash disparaîtrait si le subscriber invalidait la session à la requête suivante.

`PasswordResetController::resetSubmit()` redirige déjà vers `app_login` avec `password_reset.completed`. Il ne ferme pas une session du même compte présente sur cette requête.

Ordre, une fois le hash et l'incrément persistés (story 003) et le cookie effacé selon la story 002 :

1. Si l'utilisateur authentifié est le compte modifié, invalider sa session.
2. Poser le flash sur la session neuve issue de `invalidate()` (un flash posé avant est détruit avec l'ancienne session).
3. Rediriger vers `/login`.

Si la réinitialisation ou l'activation est anonyme, garder la redirection vers la connexion et le flash, sans invalider une session qui n'existe pas. Si la requête est authentifiée en tant qu'un autre compte, ne pas invalider cette session et ne pas effacer son cookie (story 002).

Clé de traduction nouvelle, dans `translations/messages.fr.yaml`, `messages.en.yaml`, `messages.de.yaml`, `messages.lt.yaml` et `messages.no.yaml`. Libellé français : « Votre mot de passe a été modifié. Reconnectez-vous. » Aligner `password_reset.completed` et le message de succès d'activation sur la même information : le mot de passe est pris en compte, une connexion est nécessaire. Le message ne dit pas si d'autres appareils étaient connectés, et ne contient aucun secret.

`profile.success.password_updated` n'est plus le message de cette réponse. La clé peut rester dans les catalogues.

Le second facteur n'est pas rejoué dans cette requête. La connexion suivante repasse par `LoginFormAuthenticator`. Les changements et réinitialisations révoquent déjà les appareils de confiance ; l'activation le fait aussi (story 003). Un compte qui exige le code e-mail le redemande.

Aucune valeur de mot de passe, de jeton de réinitialisation, de cookie ou d'identifiant de session dans l'URL, le flash ou un log ajouté par cette story.

## Fichiers et composants

| Fichier | Rôle |
|---|---|
| `src/Controller/ProfileController.php` | Succès : déconnexion et redirection `/login` avec le nouveau flash. Erreur : rester sur le parcours actuel, sans déconnexion. |
| `src/Controller/PasswordResetController.php` | Succès : flash aligné, session du même compte invalidée. |
| `src/Controller/InvitationActivationController.php` | Succès : flash aligné, session du même compte invalidée. |
| `translations/messages.{fr,en,de,lt,no}.yaml` | Libellés. |

## Critères d'acceptation

**Given** un changement de mot de passe réussi depuis le compte connecté,  
**When** la réponse est renvoyée,  
**Then** elle redirige vers `/login`, la session précédente ne permet plus d'ouvrir une route `ROLE_USER`, et le flash affiché sur la page de connexion indique que le mot de passe a été modifié et qu'une connexion est nécessaire.

**Given** cette redirection,  
**When** l'utilisateur se reconnecte avec le nouveau mot de passe,  
**Then** le parcours habituel s'applique, y compris `/login/totp` si le compte l'exige.

**Given** un échec de validation (mot de passe courant, TOTP, CSRF, jeton expiré),  
**When** la réponse d'erreur est renvoyée,  
**Then** la session en cours n'est pas invalidée et la version de sécurité est inchangée (story 003).

**Given** le flash ou l'URL de redirection,  
**When** on les inspecte,  
**Then** ils ne contiennent ni mot de passe, ni jeton, ni cookie.

## Tests automatisés attendus

La story 005 vérifie la redirection, l'impossibilité de réutiliser la session qui a changé le mot de passe, et le nouveau login. Un contrôle de la réponse vérifie l'absence de la valeur du nouveau mot de passe et du jeton dans l'en-tête `Location` et dans le corps qui affiche le flash.
