# STORY-SEC-PLAIN-001 — Clair d’extraction et d’édition sous var/plain

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-PLAIN-001 |
| Epic | [EPIC-SEC-PLAIN](../epics/EPIC-SEC-PLAIN.md) |
| Statut | **Implémenté** |
| Complexité | Faible (environ 0,5 jour, tests inclus) |

## Histoire

En tant que plateforme qui chiffre une entrée de ZIP ou un texte édité,

je souhaite que ce clair ne passe pas par le répertoire temporaire du système,

afin qu’un autre compte du serveur ne puisse pas le lire pendant la requête.

## Description technique

Un seul helper crée `var/plain` à côté de `var/shared` : `mkdir` récursif, puis `chmod 0700`. Les deux services appellent `tempnam` dans ce répertoire, préfixes `zex_` et `sws_txt_edit_` conservés.

Le `finally` existant supprime ce fichier, et lui seul. Pas de scan du répertoire. Pas de cron. Pas de nouveau délai.

`var/tasks` et le téléchargement HTTP ne sont pas modifiés.

## Fichiers

| Fichier | Rôle |
|---|---|
| Helper nouveau sous `src/Service/File/` | Créer `var/plain` en `0700` et rendre son chemin |
| `src/Service/File/ZipExtractService.php` | Plus de `sys_get_temp_dir()` pour `zex_` |
| `src/Service/File/SharedFileContentUpdateService.php` | Plus de `sys_get_temp_dir()` pour `sws_txt_edit_` |
| Test unitaire | Répertoire `0700`, fichier absent après succès et après échec, chemin sous `var/plain` |

## Critères d'acceptation

**Given** une entrée de ZIP chiffrée,  
**When** l’entrée est terminée,  
**Then** le fichier `zex_` est sous `var/plain` pendant le chiffrement et il n’existe plus ensuite.

**Given** une édition de texte qui échoue au chiffrement,  
**When** l’exception sort,  
**Then** le fichier `sws_txt_edit_` n’existe plus.

**Given** le répertoire `var/plain`,  
**When** on lit ses droits sur Linux,  
**Then** ils sont `0700`.

## Cas limites

- `tempnam` qui échoue lève déjà l’erreur de stockage. Le helper ne masque pas cet échec.
- Deux requêtes en parallèle ont deux noms. Le `finally` de l’une n’efface pas le fichier de l’autre.
- Un crash du processus peut laisser un fichier. Cette story ne le ramasse pas.

## Dépendances

Aucune.

## Definition of Done

- Les deux `tempnam(sys_get_temp_dir(), …)` de ces préfixes ont disparu.
- Le test de suppression est vert.
