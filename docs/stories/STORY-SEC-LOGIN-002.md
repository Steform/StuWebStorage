# STORY-SEC-LOGIN-002 — Plafond des codes de login

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-LOGIN-002 |
| Epic | [EPIC-SEC-LOGIN](../epics/EPIC-SEC-LOGIN.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne (environ 1 jour, tests inclus) |

## Histoire

En tant que plateforme qui attend un code à 6 chiffres,

je souhaite fermer le défi après cinq codes faux,

afin que le million de valeurs ne soit pas essayable pendant les 300 secondes du défi.

## Description technique

Deux limiteurs, valeurs de l’epic : `login_totp_email` 5 / 15 minutes, `login_totp_ip` 30 / 15 minutes. Ils couvrent `POST /login/totp`. Ils ne remplacent pas le cooldown de `POST /login/totp/resend`.

En plus du limiteur, `validateLoginChallenge()` compte les codes faux du défi actif. Au cinquième faux, le défi est `consume()` et la méthode retourne `false`. Les quatre premiers faux retournent `false` sans consommer. Un bon code avant ce cinquième faux consomme encore le défi par le chemin de succès déjà en place.

Après consommation par échecs, le bon code échoue jusqu’à ce qu’un nouveau `POST /login/check` réussi crée un nouveau défi.

La redirection reste `/login/totp?error=auth.totp.invalid`, y compris quand le limiteur ou le plafond du défi refuse. Pas de paramètre qui dise « défi brûlé ».

## Fichiers

| Fichier | Rôle |
|---|---|
| `config/packages/rate_limiter.yaml` | `login_totp_email`, `login_totp_ip` |
| `src/Service/Auth/TotpChallengeService.php` | Compteur de faux codes, `consume()` au cinquième |
| `src/Controller/SecurityUiController.php` | Limiteurs sur le POST du code, pas sur le renvoi |
| `src/Entity/LoginTotpChallenge.php` | Seulement si le compteur ne peut pas vivre dans le service |
| Test unitaire de `TotpChallengeService` | 4 faux puis bon code ; 5 faux puis bon code refusé |

## Critères d'acceptation

**Given** quatre codes faux,  
**When** le bon code est envoyé,  
**Then** il est accepté.

**Given** cinq codes faux,  
**When** le bon code est envoyé ensuite,  
**Then** il est refusé et le défi est consommé.

**Given** le plafond IP atteint,  
**When** un autre compte envoie son code depuis la même IP,  
**Then** la redirection est `auth.totp.invalid`.

**Given** un renvoi dans le cooldown,  
**When** on poste sur `/login/totp/resend`,  
**Then** la réponse reste celle du cooldown actuel.

## Cas limites

- Défi déjà consommé par un succès : le chemin de la story replay 001 reste faux au second envoi.
- Code qui n’a pas 6 chiffres : `false`, et ce n’est pas un essai compté dans les cinq, parce que `validateLoginChallenge()` sort avant de charger le défi.

## Dépendances

Story 001 de l’epic login pour le même fichier de limiteurs, si les deux sont codées ensemble. Le compteur du défi peut être livré seul.

## Definition of Done

- Cinq faux codes brûlent le défi.
- Le renvoi garde 60 secondes et 3 envois.
