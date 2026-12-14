# STORY-SEC-LOGIN-003 — Les tests de login restent possibles

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-LOGIN-003 |
| Epic | [EPIC-SEC-LOGIN](../epics/EPIC-SEC-LOGIN.md) |
| Statut | **Implémenté** |
| Complexité | Faible (environ 0,5 jour) |

## Histoire

En tant que suite de tests fonctionnels,

je souhaite que les login de l’environnement `test` ne soient pas coupés par le plafond de production,

afin que les scénarios déjà verts le restent.

## Description technique

`config/packages/test/` redéfinit les quatre limiteurs de l’epic (`login_password_email`, `login_password_ip`, `login_totp_email`, `login_totp_ip`) à 10000 requêtes par 15 minutes. Le code de production n’a pas de branche `if (test)`.

Les tests qui prouvent le plafond de 5 et de 30 ne passent pas par ce client fonctionnel. Ils construisent le limiteur avec les valeurs de l’epic, ou ils appellent le service de défi directement.

Cette story ne désactive pas les limiteurs d’invitation ni de reset.

## Fichiers

| Fichier | Rôle |
|---|---|
| `config/packages/test/rate_limiter.yaml` | Quatre limites à 10000, créées si le fichier n’existe pas |
| Tests fonctionnels de login déjà présents | Ils restent verts, sans nouvel essai en boucle |

## Critères d'acceptation

**Given** l’environnement `test`,  
**When** un scénario de login existant poste plusieurs fois sous le seuil de 10000,  
**Then** le limiteur ne répond pas à la place de l’authenticator.

**Given** un test unitaire du plafond,  
**When** il simule le sixième essai e-mail,  
**Then** il observe le refus, malgré la config `test` de 10000.

## Cas limites

- Oublier un des quatre noms dans le fichier `test` laisse la limite de prod sur ce seul seau. Le test de cette story liste les quatre clés.

## Dépendances

Stories 001 et 002 pour les noms des limiteurs. Le fichier `test` peut être ajouté dans le même changement que 001.

## Definition of Done

- La config `test` porte les quatre noms.
- Aucun test fonctionnel de login n’est supprimé pour faire passer le plafond.
