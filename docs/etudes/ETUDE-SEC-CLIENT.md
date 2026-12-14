# Étude — chiffrement dans le navigateur

| Champ | Valeur |
|---|---|
| Identifiant | ETUDE-SEC-CLIENT |
| Date | 2026-12-10 |
| Auteur | Stephane H. |
| Epic | [EPIC-SEC-CLIENT](../epics/EPIC-SEC-CLIENT.md) |
| Conception | [EPIC-SEC-ZK](../epics/EPIC-SEC-ZK.md) |

Cette étude ne change aucun code. Elle dit si la conception zero-knowledge doit être implémentée.

---

## 1. Inventaire

Lecture du code au 2026-12-10. Une ligne « reste au serveur » dit ce que le serveur continue de voir.

| Fonction | Où le clair ou la clé passent | Issue |
|---|---|---|
| Envoi par morceaux, puis chiffrement | Le navigateur envoie le clair. `UploadEncryptJobService` appelle `FileEncryptionService::encryptPlainFileToV3StorageTick` et écrit un CVF3. La clé est `APP_FILE_ENCRYPTION_KEY` | Passe dans le navigateur. Le serveur ne reçoit que des segments déjà chiffrés |
| Téléchargement Range | `FileEncryptionService` vérifie le tag CVF3 puis écrit le clair dans la réponse | Passe dans le navigateur. Le Range porte sur le chiffré. Le client vérifie le tag |
| Aperçu image, PDF, vidéo, audio, texte | `FilesController::preview` envoie les octets déchiffrés. Le texte est plafonné à 20 Mio (`MAX_TEXT_PREVIEW_BYTES`) | Passe dans le navigateur. Une vidéo longue demande des Range de chiffré. Le serveur ne prépare pas de flux clair |
| Extraction ZIP | `ZipExtractService::extractFileEntry` déchiffre l’archive, écrit un clair `zex_` sous `var/plain`, rechiffre chaque entrée | Passe dans le navigateur, jusqu’à 512 Mio de clair. Au-delà, le fichier se télécharge et l’application ne l’extrait pas |
| Édition de texte | `SharedFileContentUpdateService::saveContent` écrit un clair `sws_txt_edit_` puis rechiffre. Plafond 20 Mio | Passe dans le navigateur, même plafond |
| Création d’un texte vide | Le serveur chiffre le clair avant de le stocker | Passe dans le navigateur |
| ZIP virtuel, compte ou lien public | `DownloadArchiveService` relit les fichiers pour composer l’archive. Le serveur déchiffre pour produire le ZIP | Disparaît au-delà de 512 Mio de clair. En dessous, le navigateur déchiffre puis zippe. Le serveur ne compose plus le ZIP clair |
| Lien public | Le serveur déchiffre pour le visiteur après autorisation du jeton | Le serveur autorise encore le téléchargement du chiffré. La clé est dans le fragment d’URL, absent de la requête |
| Mot de passe de partage | `PublicDownloadController::verifySharePassword` reçoit le mot de passe en POST. `PublicSharePasswordVault` le rechiffre avec un secret serveur (`psp.v1.`) pour que le propriétaire le revoie | Passe dans le navigateur. Le mot de passe ne part plus dans une requête. Le coffre serveur de ce mot de passe disparaît pour les fichiers au nouveau format : le serveur ne peut plus le réafficher |
| Réessayer après un chiffrement échoué | Clair jusqu’à 24 heures dans `var/tasks/{owner}/{taskId}.plain` | Disparaît pour un envoi déjà chiffré par le navigateur. Le bouton Réessayer concerne les CVF3 produits par le serveur |
| Clair d’extraction et d’édition | `var/plain`, mode `0700`, effacé en fin de requête | Disparaît pour les fichiers au nouveau format, puisque ces clairs ne sont plus créés sur le serveur |
| Nom, extension, dossier, taille, propriétaire, destinataires, dates | Colonnes en base. `SharedFileOwnerListCriteria` décrit la recherche comme un filtre sur le nom ou l’extension | Reste au serveur. La recherche ne lit pas le contenu. Aucun chemin parcouru ne cherche dans les octets du fichier |
| Quota | Somme des tailles stockées | Reste au serveur. Il voit la taille du chiffré, pas le contenu |
| Grant de téléchargement | HMAC serveur, 48 heures et 17 jours | Reste au serveur. Il dit qui peut télécharger. Il ne déchiffre pas |
| Fichiers déjà en CVF3, CVF2 ou blob plus ancien | `FileEncryptionService` les déchiffre avec la clé serveur. L’en-tête CVF3 fait 32 octets et commence par `CVF3` | Reste au serveur tant que le propriétaire ne renvoie pas le fichier. Pas de réécriture de fond |

Les journaux d’envoi ne sont pas un second canal de contenu tant qu’ils ne recopient pas les octets. Le résidu réel est ailleurs : le processus qui sert la page peut remplacer le script, et les métadonnées du tableau restent lisibles.

---

## 2. Intégrité du code livré

Le serveur qui envoie la page peut remplacer le JavaScript. S’il écrit aussi l’empreinte dans cette page, l’empreinte suit le script. Une sous-ressource d’intégrité dont le hash est dans le HTML du même hôte ne protège pas contre cet hôte. Un CDN ou un second nom DNS du même hébergeur compte comme le même serveur.

| Voie | Ce qu’elle empêche | Ce qu’elle laisse |
|---|---|---|
| Empreinte publiée hors de ce serveur | Une personne qui compare le script reçu à l’empreinte de la release du dépôt, lue sur la forge et pas sur l’instance, voit un script remplacé et ne saisit pas son secret | La taille, les horaires, le compte, les noms, les dossiers, les destinataires. Une personne qui ne compare pas peut encore donner son secret au script de l’attaquant |
| Client natif | Le script servi par l’instance n’est plus celui qui voit le secret, à condition que le binaire vienne d’ailleurs | Les mêmes métadonnées. Il faudrait installer un logiciel et y porter l’aperçu, l’édition, l’extraction et le ZIP |
| Accepter le risque | Rien contre l’hôte qui sert la page | Cet hôte peut lire le secret au moment de la saisie. Le chiffrement dans le navigateur ne tient plus |

[EPIC-SEC-ZK](../epics/EPIC-SEC-ZK.md) a retenu la première voie. Elle est opérable : la source de vérité est la release du dépôt, consultée hors de l’instance. Si l’empreinte affichée par l’instance, ou le script servi, diverge de cette release, le secret de coffre ne se saisit pas. Ce n’est pas un contrôle automatique. Un client natif n’est pas retenu.

---

## 3. Conclusion

Le point 13 s’ouvre.

L’inventaire ne contredit pas [EPIC-SEC-ZK](../epics/EPIC-SEC-ZK.md). Les fonctions qui voient le clair aujourd’hui passent dans le navigateur ou disparaissent dans les plafonds déjà écrits (20 Mio pour le texte, 512 Mio pour l’extraction et le ZIP groupé). Les noms restent en clair. Les fichiers CVF3 déjà stockés restent lisibles par le serveur jusqu’à un renvoi. L’empreinte de la release, lue hors de l’instance, est la voie d’intégrité opérable.

Cette phrase ne réécrit ni le format, ni Argon2id, ni le partage. La section 4 dit comment le coder sur le dépôt actuel, sans le coder ici.

---

## 4. Contrat pour coder

Les octets restent ceux de [`ARCH-SEC-ZK`](../architecture/ARCH-SEC-ZK.md). Cette section fige ce qui manquait pour les écrire dans ce dépôt. Le CVF2 et le CVF3 ne changent pas de chemin.

### 4.1 Ce que le serveur stocke

| Donnée | Où | Clair ou non |
|---|---|---|
| Sel, mémoire, itérations, parallélisme, enveloppe de la clé de coffre | Colonnes du compte | Le secret de coffre n’y est pas |
| Clé publique X25519, 32 octets | Colonne du compte | Oui, c’est une clé publique |
| Clé privée X25519 | Colonne du compte, enveloppe AES-256-GCM sous la clé de coffre, données associées UTF-8 `x25519-private` | Non. Sans cette enveloppe, un autre navigateur du même compte ne peut pas ouvrir un partage reçu |
| `storage_format` | Colonne de `SharedFile` : `server` par défaut, ou `zk01` | Le format, pas le contenu |
| `byteSize` | Colonne actuelle | Taille du clair, recopiée depuis l’en-tête une fois le cadrage vérifié |
| Quota | Somme des tailles sur disque | Taille du fichier stocké, en-tête compris |
| Enveloppe propriétaire de la clé de fichier | Table dédiée, une ligne par fichier `zk01`, données associées = identifiant décimal du fichier en UTF-8 | Non |
| Enveloppe X25519 par destinataire | Table dédiée, une ligne par couple fichier + compte, effacée avec le `ShareGrant` | Non |
| Enveloppe du mot de passe de partage | Même ligne propriétaire : sel et paramètres Argon2id, plus l’enveloppe. Absente s’il n’y a pas de mot de passe | Le mot de passe n’est pas stocké. `PublicSharePasswordVault` (`psp.v1.`) ne sert pas pour `zk01` |

Les clés ouvertes (coffre, fichier, privée X25519) restent dans la mémoire de l’onglet. Pas de `localStorage`, pas de cookie, pas de champ POST. Recharger la page redemande le secret de coffre.

Le code de récupération affiché une fois est la clé de coffre en base64url sans padding (43 caractères). La case « je l’ai copié » est locale à cette page. Le serveur n’enregistre que l’enveloppe.

### 4.2 Envoi

Le flux actuel assemble le clair puis `uploadFinalize` appelle `finalizeAndStartEncrypt`. Pour `zk01`, ce second temps n’existe pas.

1. Le navigateur refuse l’envoi tant que le coffre n’est pas ouvert.
2. Il chiffre chaque segment de 4 Mio et assemble un fichier `ZK01` avant le premier morceau.
3. `POST /files/upload/session` reçoit `format=zk01`. Les morceaux de `POST /files/upload/chunk` sont des octets de ce fichier, pas du clair.
4. `POST /files/upload/finalize` avec `format=zk01` écrit le fichier tel quel dans `var/shared`, pose `storage_format=zk01`, et ne crée pas de job `file_encrypt`. Pas de clair dans `var/tasks`.
5. Le serveur vérifie le cadrage sans clé : magie `ZK01`, version 1, taille annoncée, corps égal à la somme des segments. Sinon rejet, rien n’est publié.
6. La réponse donne l’identifiant du fichier. Le navigateur enveloppe la clé de fichier pour le coffre et l’envoie à `POST /files/{id}/zk-key`. Tant que cette enveloppe n’est pas enregistrée, le fichier n’est pas proposable au téléchargement.

Un fichier ajouté dans un dossier déjà partagé à d’autres comptes reçoit, dans la foulée, une enveloppe X25519 par destinataire du dossier. Le serveur ne sait pas les fabriquer.

### 4.3 Téléchargement, aperçu, godview

`FileEncryptionService` ne s’ouvre pas sur un fichier dont les quatre premiers octets sont `ZK01`. Le téléchargement d’un `zk01` est un Range sur les octets stockés, avec le grant actuel, et l’en-tête `X-Stuweb-Storage-Format: ZK01`. Le script déchiffre.

Enregistrer le clair : API d’écriture de fichier du navigateur, segment par segment, y compris à 100 Gio. Sans cette API, un Blob n’est proposé que si le clair fait au plus 512 Mio. Au-dessus, l’application ne propose pas d’enregistrer le chiffré sous le nom d’origine.

L’aperçu, l’édition et l’extraction suivent les plafonds déjà écrits (512 Mio, texte 20 Mio) et déchiffrent dans l’onglet. L’édition renvoie un nouveau `ZK01`. Elle n’appelle pas `SharedFileContentUpdateService` pour ce format.

La godview liste toujours les noms, tailles, dossiers et propriétaires. Pour un `zk01`, les actions qui rendraient le clair (aperçu, édition, extraction, ZIP, téléchargement déchiffré) sont masquées. Le serveur répond `409` et `zk.server_blind` si on les force. L’administrateur n’a pas la clé de coffre du propriétaire. Copier `var/shared` reste du chiffré. Les fichiers `storage_format=server` se comportent comme aujourd’hui, godview comprise.

### 4.4 Partage

Lien public : l’URL enregistrée par le serveur n’a pas de fragment. Le bouton de copie, dans l’onglet du propriétaire, ajoute `#` et la clé de fichier en base64url sans padding. Un e-mail envoyé par le serveur ne peut pas contenir cette clé. Désactiver le lien ne change pas les octets du fichier.

Mot de passe de partage : le navigateur envoie l’enveloppe Argon2id, jamais le mot de passe. `POST /download/public/verify-share-password` ne s’applique pas à un `zk01` et répond `zk.server_blind`. Le visiteur déverrouille l’enveloppe dans la page, puis lit le chiffré avec le grant.

Compte destinataire : le partage crée le `ShareGrant` comme aujourd’hui, plus l’enveloppe X25519. `GET /files/{id}/zk-key` renvoie au propriétaire son enveloppe de coffre, et au destinataire la sienne. Retirer le partage efface les deux. WebCrypto doit exposer `X25519`. S’il ne l’expose pas, le partage de compte à compte est refusé dans l’interface, le lien public reste possible.

### 4.5 Script et empreinte

AES-256-GCM et X25519 passent par WebCrypto. Argon2id passe par une bibliothèque épinglée, livrée avec les scripts de l’application et couverte par l’empreinte de la release. L’empreinte publiée hors de l’instance porte sur ce lot, pas sur un fichier isolé. Tant que l’onglet n’a pas de quoi l’afficher à côté de la saisie du secret, la saisie est refusée. La comparaison avec la forge reste manuelle.

### 4.6 Ordre de code

Chaque rang laisse les fichiers `server` sur leur chemin actuel.

1. Validateur de cadrage `ZK01` et refus de `FileEncryptionService`. Colonne `storage_format`.
2. Finalisation sans job `file_encrypt`, puis `POST /files/{id}/zk-key`.
3. Range du chiffré, en-tête `X-Stuweb-Storage-Format`.
4. Script de coffre et de segments. Envoi chiffré avant les morceaux.
5. Téléchargement du clair dans l’onglet, avec le plafond de 512 Mio s’il n’y a pas d’API fichier.
6. Fragment du lien public et enveloppe de mot de passe.
7. Clé X25519 du compte et enveloppes de destinataires, y compris un fichier ajouté dans un dossier déjà partagé.
8. Aperçu, édition, extraction, ZIP de sélection, dans les plafonds.
9. Godview : actions de clair masquées, `zk.server_blind` côté serveur.

Les tests du rang 1 tiennent sans navigateur : un `ZK01` tronqué est rejeté, un `CVF3` continue de se déchiffrer, un job `done` ne supprime pas le `.dat`.
