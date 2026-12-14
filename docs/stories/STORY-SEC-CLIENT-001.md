# STORY-SEC-CLIENT-001 — Ce que le serveur voit encore

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-CLIENT-001 |
| Epic | [EPIC-SEC-CLIENT](../epics/EPIC-SEC-CLIENT.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne (inventaire écrit, pas de code) |

## Histoire

En tant que plateforme qui veut que l’hébergeur ne puisse pas lire les fichiers,

je souhaite un inventaire de tout ce que le serveur lit en clair aujourd’hui,

afin de savoir quelles fonctions survivent si le serveur n’a plus la clé.

## Description technique

Écrire la première partie de [`docs/etudes/ETUDE-SEC-CLIENT.md`](../etudes/ETUDE-SEC-CLIENT.md). Pour chaque ligne, nommer le code qui voit le clair ou la clé, puis une issue : reste au serveur, passe dans le navigateur, ou disparaît. Une issue « reste au serveur » dit ce que le serveur continue de voir.

Inventaire de départ, à confirmer dans le code avant de conclure :

| Fonction | Où le clair ou la clé passent |
|---|---|
| Envoi par morceaux, puis chiffrement | Le navigateur envoie le clair. `UploadEncryptJobService` et `FileEncryptionService` écrivent le CVF3 |
| Téléchargement Range | Le serveur déchiffre dans la réponse HTTP |
| Aperçu image, PDF, vidéo, audio, texte | `FilesController` envoie les octets déchiffrés |
| Extraction ZIP | `ZipExtractService` déchiffre l’archive, écrit le clair, rechiffre chaque entrée |
| Édition de texte et création d’un texte vide | Le serveur déchiffre, puis rechiffre |
| ZIP virtuel, compte connecté ou lien public | `DownloadArchiveService` relit les fichiers pour composer l’archive |
| Lien public | Le serveur déchiffre pour le visiteur |
| Réessayer après un chiffrement échoué | Clair jusqu’à 24 heures dans `var/tasks` |
| Nom, extension, dossier, taille, propriétaire, destinataires | Colonnes en base. La recherche du listing filtre le nom et l’extension, pas le contenu |

Ajouter toute autre lecture du clair trouvée en chemin. Le quota, les journaux et les mots de passe de partage se traitent à part : dire s’ils révèlent le contenu ou seulement l’usage.

## Fichiers

| Fichier | Rôle |
|---|---|
| `docs/etudes/ETUDE-SEC-CLIENT.md` | Partie inventaire, créée par cette story |
| Code sous `src/Service/File/`, `src/Service/Download/`, `src/Controller/FilesController.php` | Lecture seule, pour vérifier l’inventaire |

## Critères d'acceptation

**Given** l’inventaire,  
**When** on lit une fonction qui déchiffre aujourd’hui,  
**Then** elle a une issue parmi : reste au serveur, passe dans le navigateur, disparaît.

**Given** une issue « reste au serveur »,  
**When** on lit la ligne,  
**Then** elle dit quelle donnée le serveur continue de voir.

**Given** la recherche du listing,  
**When** l’inventaire en parle,  
**Then** il dit qu’elle porte sur le nom et l’extension, et il confirme qu’aucun chemin ne cherche dans le contenu.

## Cas limites

- Un chemin qui ne fait que stocker le `.dat` sans le déchiffrer n’est pas une lecture du clair.
- Les noms de fichiers sont des métadonnées même si le contenu devient illisible pour le serveur.
- Cette story ne propose pas d’algorithme.

## Dépendances

Aucune.

## Definition of Done

- La partie inventaire est dans `docs/etudes/ETUDE-SEC-CLIENT.md`.
- Aucun code applicatif n’a changé.
