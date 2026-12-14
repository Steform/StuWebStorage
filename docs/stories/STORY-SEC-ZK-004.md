# STORY-SEC-ZK-004 — Ce qui reste au serveur, l’empreinte, les anciens fichiers

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-ZK-004 |
| Epic | [EPIC-SEC-ZK](../epics/EPIC-SEC-ZK.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne (chapitre d’architecture, pas de code) |

## Histoire

En tant que personne qui utilise l’aperçu, l’édition, le ZIP et les fichiers déjà en ligne,

je souhaite savoir ce que le navigateur fait seul et ce que le serveur continue de voir,

afin de ne pas croire que les noms, ou les anciens fichiers, sont couverts par le coffre.

## Description technique

Écrire le dernier chapitre du document d’architecture.

Dans le navigateur, après déchiffrement local : aperçu, édition d’un texte (plafond inchangé, 20 Mio), extraction d’une archive et ZIP d’une sélection (plafond 512 Mio de clair au total). Au-dessus de 512 Mio, l’application télécharge le fichier et ne l’extrait pas, ne le fusionne pas. Le serveur ne déchiffre pas ces contenus pour les produire.

Restent en clair côté serveur : nom, extension, dossier, taille, propriétaire, destinataires, dates. La recherche du listing reste sur le nom et l’extension. Les grants restent un contrôle d’accès.

Empreinte : la valeur de référence est celle publiée avec la release du dépôt, consultée hors de l’instance. Le chapitre dit qu’une empreinte affichée par l’instance, ou écrite dans sa page, ne prouve pas le script. Pas de client natif.

Fichiers déjà écrits en CVF3 ou en blob plus ancien : ils restent lisibles avec la clé serveur. Aucune tâche de fond ne les réécrit. Le passage au nouveau format est un nouvel envoi depuis le navigateur, par le propriétaire. Un fichier au nouvel en-tête n’est pas confié à `FileEncryptionService`. Le clair de 24 heures dans `var/tasks` ne concerne pas un envoi déjà chiffré par le navigateur.

## Fichiers

| Fichier | Rôle |
|---|---|
| `docs/architecture/ARCH-SEC-ZK.md` | Chapitre fonctions, empreinte et transition |

## Critères d'acceptation

**Given** une sélection dont le clair dépasse 512 Mio,  
**When** on lit le chapitre,  
**Then** l’application ne construit pas le ZIP et n’extrait pas l’archive.

**Given** l’empreinte du script,  
**When** on cherche sa source de vérité,  
**Then** c’est la release du dépôt, pas la page de l’instance.

**Given** un `.dat` CVF3 déjà stocké,  
**When** on lit la transition,  
**Then** il reste déchiffrable par le serveur tant que son propriétaire ne l’a pas renvoyé.

## Cas limites

- Un aperçu vidéo long demande des Range de chiffré et déchiffre dans le navigateur. Le serveur ne prépare pas un flux clair.
- Masquer les noms de fichiers n’est pas un oubli : c’est hors de cette conception.

## Dépendances

[STORY-SEC-ZK-002](./STORY-SEC-ZK-002.md) et [STORY-SEC-ZK-003](./STORY-SEC-ZK-003.md).

## Definition of Done

- Le chapitre clôt le document d’architecture.
- Aucun code applicatif n’a changé.
