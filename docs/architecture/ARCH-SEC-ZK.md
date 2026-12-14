# Architecture — chiffrement dans le navigateur

| Champ | Valeur |
|---|---|
| Identifiant | ARCH-SEC-ZK |
| Date | 2026-12-10 |
| Auteur | Stephane H. |
| Epic | [EPIC-SEC-ZK](../epics/EPIC-SEC-ZK.md) |
| Étude | [ETUDE-SEC-CLIENT](../etudes/ETUDE-SEC-CLIENT.md) |

L’étude conclut que le point 13 s’ouvre. Ce document fige les octets. Il ne contient pas le code.

Les entiers multi-octets sont en gros-boutiste. `AES-256-GCM` produit un chiffré de même longueur que le clair et un tag de 16 octets. Un tag refusé ne produit pas de clair.

---

## 1. Coffre

Le mot de passe de compte reste celui du formulaire de connexion. Il n’entre dans aucun KDF. Il n’enveloppe ni la clé de coffre ni une clé de fichier.

Le secret de coffre est une autre saisie, uniquement dans le navigateur. Il n’est pas un champ de login ni d’envoi.

Argon2id dérive la clé d’enveloppe de 32 octets :

| Paramètre | Minimum |
|---|---|
| Mémoire | 19 Mio |
| Itérations | 2 |
| Parallélisme | 1 |
| Sel | 16 octets aléatoires, stockés avec l’enveloppe |
| Résultat | 32 octets |

Cette clé enveloppe la clé de coffre. La clé de coffre fait 32 octets aléatoires, tirés dans le navigateur, une par compte. Elle enveloppe chaque clé de fichier. Une clé de fichier fait 32 octets aléatoires, une par fichier.

Enveloppe AES-256-GCM d’une clé de 32 octets, dans les deux cas :

| Champ | Taille |
|---|---|
| Version | 1 octet, valeur 1 |
| IV | 12 octets aléatoires |
| Tag | 16 octets |
| Chiffré | 32 octets |

Pour l’enveloppe de la clé de coffre, le serveur stocke aussi le sel et les trois paramètres Argon2id. Pour l’enveloppe d’une clé de fichier, les données associées sont l’identifiant du fichier en UTF-8, pour qu’une enveloppe ne soit pas rejouée sur un autre fichier.

À la création du coffre, le navigateur affiche une fois la clé de coffre, encodée pour être copiée. Le serveur n’en stocke que l’enveloppe. Ce code de récupération est la clé de coffre, pas le mot de passe de compte.

Oublier le secret et perdre cet affichage rend tous les fichiers du compte illisibles, y compris pour un administrateur. Réinitialiser le mot de passe de compte ne touche pas l’enveloppe. Changer le secret se fait dans le navigateur : déenveloppe avec l’ancien secret ou avec le code, puis réenveloppe. Sans l’un des deux, il n’y a pas d’autre chemin.

---

## 2. Format de fichier

Magie `ZK01`, quatre octets ASCII. Elle n’est ni `CVF2` ni `CVF3`. Un lecteur qui ne reconnaît que ces deux magies ne tente pas de déchiffrer ce fichier avec `APP_FILE_ENCRYPTION_KEY`. `FileEncryptionService` ne reçoit pas un fichier `ZK01`.

En-tête, 32 octets :

| Offset | Taille | Champ |
|---|---|---|
| 0 | 4 | `ZK01` |
| 4 | 1 | Version, valeur 1 |
| 5 | 1 | Fanions, valeur 0 |
| 6 | 2 | Réservé, zéro |
| 8 | 8 | Taille du clair, entier 64 bits |
| 16 | 16 | Réservé, zéro |

Le corps commence à l’offset 32. Le clair est coupé en segments d’au plus 4 194 304 octets (4 Mio). Le dernier segment est plus court quand la taille n’est pas un multiple.

Chaque segment, dans l’ordre :

| Champ | Taille |
|---|---|
| IV | 12 octets aléatoires, nouveaux pour ce segment |
| Chiffré | longueur du clair de ce segment |
| Tag | 16 octets |

Un segment plein occupe 4 194 332 octets (12 + 4 194 304 + 16). Le segment `i`, tant qu’il est plein, commence à `32 + i × 4194332`. Le dernier commence après tous les segments pleins. Sa longueur de clair est `taille totale mod 4194304`, ou 4 194 304 si le reste est nul et que le fichier n’est pas vide. Un Range qui ne tombe pas sur un bord de segment est élargi par le client aux segments entiers. Le serveur ne convertit pas un offset de clair.

Données associées du GCM, 21 octets :

| Champ | Taille |
|---|---|
| `ZK01` | 4 |
| Version 1 | 1 |
| Index du segment, entier 32 bits, depuis zéro | 4 |
| Longueur du clair de ce segment | 4 |
| Taille totale du clair | 8 |

Un segment modifié, déplacé ou tronqué a un tag faux. Le client le refuse et n’en produit pas le clair.

L’envoi reprend par index de segment chiffré. Le téléchargement reprend par Range sur les octets stockés, sous les grants déjà en place (48 heures de glissement, plafond 17 jours). Cela vaut pour un fichier jusqu’à 100 Gio. Le serveur ne voit pas le clair de ce format.

---

## 3. Partage

Lien public : la clé de fichier est dans le fragment `#` de l’URL, encodée sans padding pour tenir dans une URL. Le navigateur n’envoie pas le fragment. Les journaux HTTP et la requête de téléchargement ne contiennent pas la clé. Le serveur autorise ou refuse le chiffré avec le jeton public, l’expiration et le grant. Désactiver le lien arrête les prochains téléchargements. Il ne réécrit pas le fichier. Une copie déjà obtenue avec le fragment reste déchiffrable hors ligne.

Mot de passe de partage, s’il y en a un : le fragment ne contient pas la clé brute. Le serveur stocke une enveloppe de la clé de fichier sous une clé Argon2id dérivée de ce mot de passe, avec les mêmes minimums que le coffre (19 Mio, 2 itérations, sel de 16 octets). Le navigateur télécharge l’enveloppe et la déverrouille localement. Le mot de passe n’est pas envoyé pour être comparé. Un mot de passe court se devine hors ligne sur cette enveloppe. Le serveur ne compte plus les essais de ce secret, parce qu’il ne le voit plus. Le coffre `psp.v1.` ne s’applique pas à un fichier `ZK01` : le propriétaire ne peut plus faire réafficher ce mot de passe par le serveur.

Autre compte : le destinataire a une paire X25519. La clé publique, 32 octets, est stockée. L’expéditeur tire une clé éphémère X25519, calcule le secret partagé avec la clé publique du destinataire, puis HKDF-SHA-256 (sel = clé publique éphémère, info UTF-8 `sws-zk-file-key`, 32 octets) pour obtenir la clé AES. Cette clé enveloppe la clé de fichier en AES-256-GCM. Le serveur stocke, par destinataire :

| Champ | Taille |
|---|---|
| Clé publique éphémère | 32 |
| IV | 12 |
| Tag | 16 |
| Chiffré de la clé de fichier | 32 |

Deux destinataires ont deux enveloppes. Retirer un destinataire efface son enveloppe. Cela n’efface pas une copie qu’il a déjà déchiffrée. Le serveur ne stocke pas la clé de fichier.

Ce HKDF ne dérive pas `APP_FILE_ENCRYPTION_KEY`. Il sert uniquement à passer du secret X25519 à une clé AES.

---

## 4. Fonctions, empreinte, fichiers déjà écrits

Dans le navigateur, après déchiffrement local et tag valide :

| Fonction | Règle |
|---|---|
| Aperçu | Le serveur ne prépare pas de flux clair. Une vidéo longue consomme des Range de chiffré |
| Édition de texte, création d’un texte | Plafond inchangé, 20 Mio |
| Extraction ZIP | Jusqu’à 512 Mio de clair au total. Au-dessus, téléchargement du fichier, pas d’extraction dans l’application |
| ZIP d’une sélection | Même plafond de 512 Mio. Au-dessus, pas de ZIP. Les fichiers se téléchargent un par un |

Restent visibles pour le serveur : nom, extension, dossier, taille, propriétaire, destinataires, dates. La recherche du listing reste un filtre sur le nom et l’extension. Masquer les noms est hors de cette conception. Le quota voit la taille stockée. Le grant reste un contrôle d’accès.

Empreinte : la valeur de référence est celle publiée avec la release du dépôt, lue hors de l’instance. L’instance n’est pas cette source. Une empreinte dans sa page, ou affichée par elle, ne prouve pas le script. Si le script reçu diverge de la release, le secret de coffre ne se saisit pas. Pas de client natif.

Fichiers déjà écrits en CVF3, CVF2 ou format plus ancien : ils restent déchiffrables par le serveur avec la clé actuelle. Aucune tâche de fond ne les réécrit. Le passage à `ZK01` est un nouvel envoi depuis le navigateur, par le propriétaire. Pendant cet envoi, le serveur voit encore l’ancien clair une dernière fois, parce qu’il sait le déchiffrer aujourd’hui. Le clair de 24 heures dans `var/tasks` et les fichiers `var/plain` ne concernent pas un envoi dont les segments arrivent déjà chiffrés.

---

## 5. Accroches pour le code

Le détail du flux, de la godview et de l’ordre est dans la section 4 de [`ETUDE-SEC-CLIENT`](../etudes/ETUDE-SEC-CLIENT.md). Ici, seulement les champs que le code ne doit pas inventer.

| Champ JSON ou colonne | Contenu |
|---|---|
| `format` | `zk01` sur la session d’envoi et sur la finalisation. Absent ou `server` : chemin CVF actuel |
| `storage_format` | `server` ou `zk01` |
| Enveloppe | version, IV, tag, chiffré, chacun en base64url sans padding dans le JSON. En base, octets bruts |
| Paramètres Argon2id | `memoryKiB` au moins 19456, `iterations` au moins 2, `parallelism` égal à 1, `salt` 16 octets. Le serveur refuse en dessous |
| Fragment public | `#` puis 32 octets de clé de fichier en base64url sans padding. Jamais dans une colonne |
| Réponse de téléchargement `zk01` | Corps = fichier stocké, Range sur ce corps, `X-Stuweb-Storage-Format: ZK01` |
| Refus de clair | HTTP 409, code `zk.server_blind`, pour l’aperçu, l’édition, l’extraction, le ZIP serveur, la godview et `verify-share-password` quand le fichier est `zk01` |

`FileEncryptionService` lit les quatre premiers octets. `ZK01` lève une erreur de format avant tout appel OpenSSL. Un `CVF3` suit le chemin déjà en place.

La clé privée X25519 du compte est une enveloppe sous la clé de coffre, données associées `x25519-private`. Elle n’était pas nommée dans les sections 1 à 3. Sans elle, le partage de compte à compte ne survit pas à la fermeture de l’onglet.
