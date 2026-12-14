# STORY-SEC-SESSION-005 — Tests de révocation des sessions et du remember-me

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-SESSION-005 |
| Epic | [EPIC-SEC-SESSION](../epics/EPIC-SEC-SESSION-PASSWORD.md) |
| Statut | **Implémenté** |
| Complexité | Élevée |

## Histoire

En tant qu'équipe de maintenance,

je veux des tests reproductibles sur les sessions et le remember-me,

afin qu'une authentification antérieure à un changement de mot de passe ne redevienne pas utilisable sans faire échouer un test.

## Description technique

S'appuyer sur `tests/Functional/Security/MfaRememberMeTest.php` : `WebTestCase`, comptes créés dans le test, cookie `REMEMBERME` capturé à part du cookie de session, code e-mail lu dans le mail de la requête (`MailerAssertionsTrait`), CSRF `authenticate` lu sur `GET /login`.

Ne pas réutiliser de données de production. Ne pas journaliser la valeur du cookie dans un message d'assertion autre que le strict nécessaire à un échec de test local.

`config/packages/test/security.yaml` ne doit pas désactiver `remember_me`. Après la story 002, la config de test hérite de `signature_properties`.

Mettre à jour `testRememberMeSurvivesSessionVersionBumpUntilPasswordChanges` dans la même livraison. Il caractérise le défaut pour EPIC-SEC-MFA. Une fois `sessionVersion` signé, le cookie rejoué après `bumpSessionVersion()` est refusé. Renommer le test pour décrire le refus. La phrase de [STORY-SEC-MFA-006](./STORY-SEC-MFA-006.md) (T10) indique que cette mise à jour se fait ici, pas dans l'epic MFA.

`testT9PasswordChangeRejectsPreviousRememberMeCookie` reste un rejeu serveur après changement de hash. Le conserver vert.

Le refus d'un ancien cookie se vérifie en rejouant la valeur capturée avant l'opération, avec un client qui n'envoie pas l'ancienne session. Une assertion sur le seul `Set-Cookie` d'effacement ne couvre pas ce critère.

### Scénarios

| Id | Scénario | Résultat attendu |
|---|---|---|
| S1 | Connexion complète, changement de mot de passe, réutilisation du cookie de session ancien (sans refaire un login) | Route protégée refusée, redirection vers la connexion. |
| S2 | Connexion avec remember-me, changement de mot de passe dans un autre client, rejeu du cookie capturé avant le changement | Pas d'accès au listing. Le cookie seul ne réauthentifie pas. |
| S3 | Session authentifiée, réinitialisation par jeton, rejeu de l'ancienne session | Accès refusé. |
| S4 | Session authentifiée sans `auth.session_version` | Accès refusé, sans erreur 500. |
| S5 | Session dont `auth.session_version` est une version précédente | Accès refusé. |
| S6 | Session dont `auth.session_version` égale `User::getSessionVersion()` | Accès autorisé selon le rôle. |
| S7 | Nouveau login avec le nouveau mot de passe | Parcours normal, accès ensuite autorisé. |
| S8 | Compte avec second facteur actif | Le nouveau login exige encore le code e-mail. Aucun `REMEMBERME` utilisable avant ce code. |
| S9 | Changement ou réinitialisation en échec (TOTP faux, jeton expiré ou consommé) | Hash inchangé, `sessionVersion` inchangée, session de départ encore utilisable. |
| S10 | Changement de mot de passe du compte A pendant qu'une session du compte B est ouverte | La session de B ouvre encore une route protégée. Le cookie de B, s'il est rejoué, authentifie encore B. |
| S11 | Cookie capturé, puis `bumpSessionVersion()` sans changer le mot de passe, rejeu du cookie seul | Refus. Remplace l'attente de T10. |
| S12 | Cookie émis après authentification complète, aucun changement de version ni de hash, rejeu du cookie seul | Accès autorisé, et la session obtenue a `auth.session_version` égal à la version du compte. |
| S13 | Activation d'invitation | `sessionVersion` augmente de 1. Création d'invitation : la version reste l'initiale. |

S2 et le pendant réinitialisation (cookie capturé, `completePasswordReset()`, rejeu) sont obligatoires pour clore l'epic. S1 couvre la session PHP. S3 peut réutiliser le même schéma de rejeu de session que S1, avec le parcours jeton.

Les comptes de test avec second facteur suivent le flux déjà écrit dans `MfaRememberMeTest` (mot de passe, puis code). Les comptes sans second facteur restent réservés aux tests MFA qui en ont besoin ; S8 utilise un compte dont `isTotpEnabled()` est vrai.

## Fichiers et composants

| Fichier | Rôle |
|---|---|
| `tests/Functional/Security/MfaRememberMeTest.php` | T9 conservé. T10 réécrit (S11). |
| Nouvelle classe, par exemple `tests/Functional/Security/PasswordChangeSessionRevocationTest.php` | S1 à S10, S12, et le rejeu après réinitialisation. |
| Test d'activation / création, dans cette classe ou un test du service d'invitation | S13. |
| `src/EventSubscriber/SessionVersionSubscriber.php` | S4, S5, S6. |
| `config/packages/security.yaml` | S2, S11, S12. |

## Critères d'acceptation

**Given** les scénarios S1 à S13,  
**When** la suite de tests de sécurité est exécutée,  
**Then** chacun est couvert par un test automatisé qui crée ses propres utilisateurs.

**Given** S2 et le rejeu après réinitialisation,  
**When** le test s'exécute,  
**Then** il envoie la valeur de cookie capturée avant l'opération et constate un refus d'accès, pas seulement un `Set-Cookie` d'effacement.

**Given** la suite MFA existante,  
**When** cette story est livrée,  
**Then** les tests EPIC-SEC-MFA autres que T10 restent verts.

La commande de test du dépôt et l'analyse statique déjà utilisées sur `src/` et `tests/` passent pour les fichiers touchés. Le résultat est reporté dans l'epic au moment de l'implémentation. L'epic ne passe pas à **Implémenté** si S2 ou le rejeu après réinitialisation n'a pas été exécuté avec succès.
