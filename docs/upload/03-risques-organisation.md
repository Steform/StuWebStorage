# Risques — mauvaise découpe du lot

Chaque entrée est une décision qui a l’air locale et qui casse un invariant de [02-modele-cible.md](./02-modele-cible.md). Le correctif indiqué est normatif.

## Identité

**Le lot n’existe que dans le DOM.** Au refresh, G1 (`EPIC-OPS` §5.4) supprime toute ligne locale dont le `taskId` n’est pas dans `GET /files/operations`. L’historique ne peut pas se rouvrir. Un second onglet ne voit rien et ne peut pas annuler.

Correctif : snapshot serveur créé avant le premier affichage « en cours ».

**Deux créateurs de lot** (submit d’un côté, drop de l’autre) avec des types différents. L’un passe par `pendingEntriesOverride`, l’autre par l’input. Si un seul des deux appelle `startBatch`, le geste « équivalent » produit encore des `chunk_upload` nus.

Correctif : un seul point d’entrée après la construction des entrées.

**Réutiliser le `taskId` du fichier en cours et changer `type` de `chunk_upload` à `file_encrypt`.** C’est le `currentUploadOpsTask()` actuel. Le centre suit un id qui meurt au finalize, `resume` branche le mauvais exécuteur, A1 masque ou révèle la mauvaise ligne.

Correctif : `taskId` produit = `batchId` pour toute la vie du geste. Les ids enfants ne sont que des champs d’item.

**Cardinalité 1 hors lot.** L’UI, le cancel, l’historique et les tests divergent. Les bugs de pourcentage ne se voient pas sur un fichier puis explosent à quinze.

Correctif : cardinalité 1 = lot de un item.

## Pourcentage

**Compter les fichiers, pas les octets.** Quinze fichiers de 1 Mio et le couple 2 Gio + 1 Mio donnent le même poids au petit fichier. C’est le bug que la cible interdit.

**Barre globale = chiffrement du fichier actif** (`paintEncryptProgress` aujourd’hui). La barre recule au milieu du lot. Le centre, s’il recopie cette barre, recule aussi.

**`completedBytes += size` seulement en fin de fichier**, et dénominateur = somme des tailles (une fois). Pendant le chiffrement la barre est gelée ou remplacée. Le 50 % chiffrement n’existe pas. Si on ajoute ensuite `e_i` dans le même numérateur **sans** passer le dénominateur à `2 × Σ S_i`, le lot dépasse 100 % ou est saturé trop tôt.

**Sommer les % par ligne.** L’arrondi et les tailles différentes ne redonnent pas le % lot. La modale et le centre divergent d’un point, puis « on aligne » en copiant le mauvais.

**`e_i` en octets de chiffré, `u_i` en octets de clair.** Le second 50 % ne pèse plus la même chose que le premier. Projeter sur le clair.

**Retirer les items annulés du dénominateur.** Annuler un lot presque entier fait bondir la barre vers 100 % alors que presque rien n’a été fait. Figer le manifeste, garder les `pending` dans `workTotal`.

**Deux pourcentages « officiels »** : un calcul JS dans la modale, un `percent` PHP figé à l’envoi dans le snapshot. Après F5 le centre ment. Une fonction, des vecteurs, le serveur recalcule depuis `u_i` et `e_i`.

**Réinitialiser `TransferEta` à chaque phase.** Le débit et l’ETA sautent ou passent en « calcul » à chaque fichier. Si on nourrit l’estimateur en octets réseau puis en octets de chiffrement sans changer le libellé, le « Mo/s » change de sens en cours de route. Soit un estimateur sur le travail du lot pour toute la durée, soit deux estimateurs nommés. Pas un estimateur silencieux.

**Fichier 0 octet dans la somme.** Division par zéro si le lot entier est vide de ce point de vue, ou barre NaN. Les exclure du travail, pas de la liste.

## Pipeline

**Garder `pollUntilTerminal` avant `runNext`.** Le texte « pipeline » dans un commentaire ne change pas l’ordre. Le test de contrat utile est : un chunk de `n+1` est observable pendant un tick de `n`.

**Chiffrement synchrone dans la requête de finalize.** Le client ne peut pas entrelacer. Le tick doit rester une requête séparée, déjà le cas du job `file_encrypt` ; il ne faut pas « simplifier » en chiffrant avant la réponse de finalize.

**Parallélisme d’envoi > 1** pour accélerer. Plafond de connexions, 504, fallback qui change `upload_id` (`EPIC-UP-504b`), plusieurs clairs partiels. La cible est profondeur 1. Si on l’augmente, il faut un budget explicite, pas un `Promise.all` sur la file.

**Plusieurs chiffrements en parallèle** « parce que le disque a déjà les clairs ». Les ticks se marchent dessus, le pic disque devient somme des temporaires de chiffré, et l’annulation doit en trouver N. La cible est un chiffrement actif.

**Pas de contre-pression.** L’envoi de tout le lot finit avant le chiffrement du premier gros fichier : tous les clairs sont sur le disque. Le préflight par fichier, au moment de la session, ne voit pas la file déjà reçue. Règle : refuser d’ouvrir `n+1` si `clairs en attente + temporaire chiffré actif + taille de n+1` dépasse le libre. Attendre, pas échouer le lot entier.

**Préflight quota fichier par fichier, dans l’ordre.** Les premiers passent, un suivant dépasse, et un rollback général efface des `SharedFile` déjà légitimes. Ou l’inverse : on ne vérifie que le fichier courant et le quota est dépassé seulement au dernier chiffrement. Contrôle sur la somme restante, échec localisé, les `done` restent.

## Annulation

**Drapeau JS sans POST, ou POST d’un seul `upload_id`.** Au refresh les jobs continuent, l’historique ne montre pas `cancelled`, le chiffrement suivant est créé par un finalize déjà en vol.

**`cancelling` posé après la boucle.** Course : finalize lit `running`, crée `file_encrypt`, le cancel ne connaît pas encore `encryptTaskId`. Le job reste actif et A1 / la liste montrent un chiffrement orphelin. Le statut `cancelling` est lu par finalize **avant** création de job. Le cancel recommence (idempotent) tant qu’un enfant `running` est lié au lot.

**Oublier `fallbackUploadId`.** L’ancienne session 504 est annulée, la nouvelle continue, ou l’inverse.

**Annuler le lot = supprimer tous les enfants, y compris `done`.** Les fichiers déjà chiffrés disparaissent. L’item `done` est intouchable. Le libellé doit dire qu’une partie a été livrée.

**Annuler le lot = effacer les clairs `EPIC-ENC-RETRY`.** L’utilisateur a demandé d’arrêter ce qui tourne, pas de purger les échecs déjà retenus 24 h. La purge globale existante a sa propre sémantique ; ne pas la recopier dans le bouton Annuler de la modale.

**Historique = N lignes `chunk_upload` cancelled.** Les fichiers jamais sessionnés n’ont pas de snapshot. La relecture ne liste que ce qui a eu un `upload_id`. Le manifeste est la seule liste complète, figée au cancel.

**Second cancel non idempotent.** Double clic, retry du POST, purge concurrente. Déjà terminal → renvoyer le même snapshot, ne pas réécrire `finished_at`, ne pas relancer un cleanup destructeur.

## Relecture

**`Voir` appelle `resume`.** C’est le code actuel du centre. Sur un lot annulé, `resume` ouvre `#filesUploadModal`, peut afficher Annuler / Réduire, et `hydrate` n’a pas la liste. À la fermeture, le handler `hidden.bs.modal` remet la modale d’envoi à zéro et peut interrompre un autre lot si on a réutilisé la même modale.

Correctif : modale dédiée, action `inspect`, aucun `executor.hydrate` de progression, aucun poll.

**Mettre des actions « utiles » dans la liste** (Réessayer, télécharger le livré, relancer le pending). Le contrat de relecture est fermer la fenêtre. Une action réintroduit un état `running` depuis un snapshot immuable, sans les `File` d’origine (impossibles à rejouer). Le retry chiffrement reste sur le flux `EPIC-ENC-RETRY` d’un job `failed`, pas dans la modale d’un lot `cancelled`.

**Pas de manifeste, seulement `label`.** On ne reconstruit pas quinze chemins depuis « 15 fichiers · 2,4 Go ».

**Manifeste inline dans chaque `GET /files/operations`.** Un lot au plafond de fichiers alourdit chaque ouverture du centre et chaque merge G1. Résumé dans la liste, détail paginé à l’ouverture.

**Garder les enfants visibles en plus du lot.** Le centre redevient 2N lignes, le badge compte les fichiers, l’utilisateur annule la mauvaise ligne. Masquer les enfants tant que le parent est listable. Les réafficher seulement si le parent a disparu.

**Écrire la liste du lot dans le snapshot chunk, pourtant immuable.** La seconde écriture lève `chunk_upload.snapshot.immutable` ou, si on force, corrompt l’idempotence E5. Le manifeste de lot est l’autre fichier.

## Découpage du travail (organisation de l’implémentation)

**UI d’abord, persistance ensuite.** La barre 50/50 dans la modale sans snapshot donne un produit qui ment après F5 et qu’on ne peut pas annuler depuis un autre contexte. L’ordre tenable : identité serveur + manifeste, formule testée, pipeline branché sur ces compteurs, cancel qui fige, modale de lecture branchée sur le GET de détail. Pas l’inverse.

**Dupliquer la formule** dans `files-space.js`, dans `files-operations-center.js` et dans `OperationsListService`. Trois arrondis. Le centre « corrige » le pourcentage en affichant `task.percent` pendant que la modale recalcule. Un module JS et un calcul PHP couverts par les **mêmes** vecteurs (1 Mio + 2 Gio, phase chiffrement seule, zéro octet, cancel avec pending).

**Étendre A1 pour « cacher le chiffrement » au lieu d’introduire le parent.** A1 est défini par `upload_id`. En pipeline, le chunk du fichier 2 est `running` pendant que le chiffrement du fichier 1 est `running` : ce ne sont pas le même id. A1 ne les regroupe pas. Un bricolage qui supprime tout `file_encrypt` dès qu’un `chunk_upload` quelconque est actif cache le chiffrement du fichier 1. Le masquage se fait par `batchId`, pas par « un chunk existe quelque part ».

**Laisser L1 (ack encrypt) inchangé.** Chaque enfant `done` ou `failed` envoie un toast. Quinze toasts pour un geste. Le drapeau `notified` suit la ligne que l’utilisateur voit, le lot.

**Réutiliser la rétention ou la purge sans `finished_at` sur le lot.** La ligne `running` fantôme reste, ou disparaît au premier GET. Le terminal du lot a un `finished_at`, les enfants aussi, et la purge d’un enfant ne retire pas le parent encore dans la fenêtre.

**Tests qui ne font que chercher une chaîne** (`upload_batch` présent dans un fichier) sans vecteur numérique ni séquence cancel. Ils restent verts si la barre est encore celle de `paintEncryptProgress`. Le contrat minimal : vecteurs de `workDone`, test que finalize ne crée pas de job quand le lot est `cancelling`, test que `Voir`/`Détails` n’appelle pas `resume` pour un lot `cancelled`.

## Carte courte

| Tentation | Symptôme | Règle qui l’interdit |
|---|---|---|
| Agrégat seulement client | Disparaît au refresh, cancel incomplet | Snapshot avant affichage |
| % = fichiers ou % du fichier actif | 1 Mio pèse autant que 2 Gio, ou la barre recule | `workDone / (2 × Σ S_i)` |
| Chiffrer puis seulement après envoyer la suite | Pas de pipeline | Profondeur 1, tick ≠ finalize |
| Envoyer toute la file sans attendre le disque | Disque plein au milieu, clairs orphelins | Contre-pression avant session `n+1` |
| Cancel = drapeau + un `upload_id` | Jobs vivants, historique troué | `cancelling` puis tous les enfants actifs |
| Cancel = tout supprimer | Fichiers livrés ou clairs retry détruits | `done` et retry ENC exclus |
| `resume` pour relire | Modale d’envoi, pas de liste | Modale lecture seule sur le manifeste figé |
