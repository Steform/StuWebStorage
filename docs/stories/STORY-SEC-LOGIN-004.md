# STORY-SEC-LOGIN-004 — Plafond du code de téléchargement public

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-LOGIN-004 |
| Epic | [EPIC-SEC-LOGIN](../epics/EPIC-SEC-LOGIN.md) |
| Statut | **Implémenté** |
| Complexité | Faible (environ 0,5 jour) |

## Histoire

En tant que plateforme qui vérifie un code envoyé pour un lien public,

je souhaite fermer le défi après cinq codes faux,

afin que ce code à 6 chiffres ait le même plafond que le code de login.

## Description technique

`PublicDownloadChallenge` incrémente déjà `attemptCount` dans `verify()` et `verifyTotpCodeOnly()`, y compris sur un succès. Le plafond est 5 échecs, pas 5 appels.

Règle : si le nombre d’échecs déjà enregistrés est supérieur ou égal à 5, les deux méthodes retournent `false` avant la comparaison du code. Le cinquième `hash_equals` / `password_verify` faux incrémente et retourne `false`. L’appel suivant, même avec le bon code, retourne `false`.

Un succès avant le cinquième faux reste un succès. `markEmailChallengeVerified()` ne compte pas comme un essai de devinette.

Le limiteur IP du mot de passe de partage (`PublicSharePasswordRateLimiterService`, 3 échecs, 300 secondes) n’est pas modifié.

Pas de migration : la colonne `attempt_count` existe.

## Fichiers

| Fichier | Rôle |
|---|---|
| `src/Entity/PublicDownloadChallenge.php` | Refus à partir de 5 échecs |
| Test unitaire de l’entité | 4 faux puis bon code ; 5 faux puis bon code refusé |

## Critères d'acceptation

**Given** quatre codes faux,  
**When** le bon code est vérifié,  
**Then** le défi devient vérifié.

**Given** cinq codes faux,  
**When** le bon code est vérifié,  
**Then** la méthode retourne faux et `verified` reste faux.

**Given** trois mots de passe de partage faux,  
**When** le quatrième arrive dans les 5 minutes,  
**Then** le blocage actuel de 300 secondes s’applique encore.

## Cas limites

- Défi expiré ou déjà vérifié : `false`, comme aujourd’hui, avant le plafond.
- `verifyTotpCodeOnly()` qui réussit n’incrémente pas aujourd’hui. Cette story ne le fait pas compter comme un échec. Le succès final passe par `markEmailChallengeVerified()`.

## Dépendances

Peut être codée avant ou après [STORY-SEC-REPLAY-002](./STORY-SEC-REPLAY-002.md). Le plafond compare le résultat de la vérification, que la colonne soit un clair ou un hash. Ne pas livrer les deux changements dans le même diff.

## Definition of Done

- Cinq faux codes ferment le défi public.
- Le limiteur de mot de passe de partage est inchangé.
