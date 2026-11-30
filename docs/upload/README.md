# Envoi groupé — spécification technique (proposée)

| Champ | Valeur |
|---|---|
| Statut | **Livré pour le lot.** US-01 à US-10 sont dans le code : identité, manifeste, formule, modale, pipeline, annulation, relecture, ETA, toast, purge et règle du centre. |
| Date | 2026-11-30 |
| Auteur | Stephane H. |
| Nature | Contrat technique cible. La planification fonctionnelle est [EPIC-UP-BATCH](../epics/EPIC-UP-BATCH-envoi-groupe.md) (US-01 … US-10). Ce dossier n’est pas une description du code livré. |
| Code concerné aujourd’hui | `public/js/files-space.js` (`uploadFileQueue`, `bindFilesUploadProgress`), `public/js/files-operations.js`, `public/js/files-operations-center.js`, `src/Service/File/OperationsListService.php`, `ChunkUploadOpsService`, `UploadEncryptJobService`, `OperationsChunkEncryptDedup` |
| Docs livrées à ne pas confondre avec ce dossier | `docs/epics/EPIC-OPS-centre-operations.md` (modèle **4b** livré), `EPIC-ENC-*`, `EPIC-ETA-*`, `EPIC-UP-504*` |

Ce dossier fige la cible discutée pour l’action utilisateur **Envoyer** ou **glisser-déposer** : une opération, une progression pondérée, un pipeline envoi/chiffrement, une annulation de lot, une relecture d’historique en lecture seule.

Il ne décrit pas le téléchargement listing (`EPIC-DL100`, hors centre) ni l’extraction ZIP / la préparation d’archive, qui restent des types OPS séparés.

## Vocabulaire

| Terme ici | Sens | Ne pas confondre avec |
|---|---|---|
| Envoi | Upload chunks du navigateur vers le serveur (`chunk_upload`) | Téléchargement listing (`/dl/*`, launcher natif) |
| Chiffrement | Job `file_encrypt` après finalize du clair | Phase « processing » affichée sans octets de lot |
| Lot (`upload_batch`) | Une intention utilisateur : un clic Envoyer ou un drop | Une session `upload_id` (un fichier) |
| Travail | Unité de progression : chaque octet de clair compte **une fois à l’envoi et une fois au chiffrement** | Le pourcentage d’un seul fichier, ou le rang « fichier 3/15 » |

## Documents

| Fichier | Contenu |
|---|---|
| [01-ecart-existant.md](./01-ecart-existant.md) | Ce que le code fait vraiment, avec les points de code qui contredisent la cible. |
| [02-modele-cible.md](./02-modele-cible.md) | Identité du lot, formule, pipeline, annulation, manifeste, modale de relecture. |
| [03-risques-organisation.md](./03-risques-organisation.md) | Décisions fausses, courses, doubles sources de vérité, effets disque / quota / historique. |

## Règle de lecture

Si un paragraphe de `02` et un comportement de `01` se contredisent, `01` décrit le dépôt **tel qu’il est**, `02` décrit ce qu’il **faudrait** construire. `03` dit comment une implémentation de `02` peut quand même être fausse.

Les stories ne recopient pas ce contrat : elles pointent vers les sections. En cas de conflit entre une story et `02`, `02` fait foi pour la formule, l’ordre d’écriture et les exclusions (fichiers déjà livrés, clairs EPIC-ENC-RETRY, relecture sans action).
