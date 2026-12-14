# STORY-SEC-LOGIN-001 — Plafond de POST /login/check

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-LOGIN-001 |
| Epic | [EPIC-SEC-LOGIN](../epics/EPIC-SEC-LOGIN.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne (environ 1 jour, tests inclus) |

## Histoire

En tant que plateforme exposée sur `/login/check`,

je souhaite limiter les essais de mot de passe par e-mail et par IP,

afin qu’un mot de passe ne puisse pas être balayé sans fin.

## Description technique

Le firewall n’a pas de `form_login`. Ne pas ajouter `login_throttling`. Ajouter deux limiteurs `fixed_window` dans `config/packages/rate_limiter.yaml`, aux valeurs de l’epic : 5 / 15 minutes par e-mail normalisé, 30 / 15 minutes par IP.

Le compteur e-mail avance aussi quand le compte n’existe pas, sur la chaîne envoyée dans le formulaire. La réponse reste la redirection d’échec déjà produite par `LoginFormAuthenticator::onAuthenticationFailure()` vers `/login`. Pas de texte distinct pour « trop d’essais », « e-mail inconnu » ou « mot de passe faux ».

Les deux limiteurs sont consultés avant la vérification du mot de passe. Si l’un refuse, l’autre n’a pas besoin d’être consommé une fois de plus dans la même requête. Un succès de mot de passe ne remet pas le compteur à zéro : la fenêtre se réarme seule.

Branchements : le même style que `PasswordResetController` (`RateLimiterFactory`). Le point d’entrée est l’authenticator ou un subscriber appelé sur `POST /login/check`, pas un deuxième formulaire.

## Fichiers

| Fichier | Rôle |
|---|---|
| `config/packages/rate_limiter.yaml` | `login_password_email`, `login_password_ip` |
| `src/Security/LoginFormAuthenticator.php` | Refus avant le contrôle du mot de passe |
| Test unitaire ou fonctionnel ciblé | 5e refus e-mail, 30e refus IP, autre e-mail encore accepté |

## Critères d'acceptation

**Given** cinq échecs pour le même e-mail dans la fenêtre,  
**When** un sixième `POST /login/check` arrive,  
**Then** la redirection est celle d’un échec de login, sans vérification du mot de passe.

**Given** ces cinq échecs,  
**When** un autre e-mail est essayé depuis une autre IP,  
**Then** la tentative n’est pas refusée par le limiteur.

**Given** trente échecs depuis la même IP,  
**When** la requête suivante vient de cette IP,  
**Then** elle est refusée même si l’e-mail change.

## Cas limites

- E-mail vide ou illisible : le limiteur e-mail ne doit pas partager un seul seau entre toutes les requêtes vides. Clé fixe `empty` acceptable, documentée dans le test.
- `GET /login/check` : pas un essai de mot de passe, pas consommé.

## Dépendances

La story 003 doit être livrée dans la même mise en place si la suite fonctionnelle tourne avec la config de prod. Sinon les login de test cassent au sixième essai.

## Definition of Done

- Les deux limiteurs existent avec les nombres de l’epic.
- `login_throttling` n’est pas ajouté.
