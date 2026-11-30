# EPIC UP-BATCH — Un envoi groupé, une opération

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-UP-BATCH |
| Statut | **Livré** — US-01 à US-10 (identité, manifeste, formule, modale, pipeline, annulation, relecture, ETA, toast, purge et contrats). |
| Auteur | Stephane H. |
| Date | 2026-11-30 |
| Projet | StuWebStorage (Symfony 8.1 / PHP 8.4 / JS vanilla / Bootstrap 5) |
| Contrat technique | [`docs/upload/`](../upload/README.md) — à suivre tel quel. Cet épic ne redéfinit pas les formules ni les courses. |
| Écart code | [`docs/upload/01-ecart-existant.md`](../upload/01-ecart-existant.md) |
| Cible | [`docs/upload/02-modele-cible.md`](../upload/02-modele-cible.md) |
| Anti-patterns | [`docs/upload/03-risques-organisation.md`](../upload/03-risques-organisation.md) |
| S’appuie sur | EPIC-OPS (centre, Famille B, G1, rétention), EPIC-ENC / EPIC-ENC-RETRY (job `file_encrypt`, clair retenu), EPIC-ETA (`transfer-eta.js`), EPIC-UP-504 / UP-504b (chunks, fallback d’`upload_id`) |
| Ne remplace pas | Les moteurs `chunk_upload` et `file_encrypt`. Il ajoute le parent `upload_batch` et change **la ligne que l’utilisateur voit**. |
| Hors périmètre | Téléchargement listing (EPIC-OPS US-16, EPIC-DL100). Extraction ZIP. Préparation d’archive. Réessayer un chiffrement depuis la modale de relecture. |

---

## 0. Pourquoi

Aujourd’hui un clic **Envoyer** ou un dépôt de plusieurs fichiers crée une opération **par fichier**, puis souvent une seconde pour le chiffrement. La file est strictement séquentielle. La barre globale mesure l’envoi du lot, puis elle est remplacée par le pourcentage de chiffrement du fichier en cours. Annuler vise la tâche courante. L’historique ne peut pas réafficher la liste du geste.

Le détail des points de code est figé dans [`01-ecart-existant.md`](../upload/01-ecart-existant.md). On ne le re-diagnostique pas dans les stories.

## 1. Vision

> Un geste (Envoyer ou glisser-déposer) est **une** opération `upload_batch`. Sa progression pondère chaque fichier par sa taille, moitié envoi et moitié chiffrement. Dès qu’un fichier est reçu, son chiffrement démarre pendant l’envoi du suivant. Un seul Annuler arrête tout ce qui tourne encore et laisse **une** ligne d’historique, rouvrable en liste figée, sans autre action.

## 2. Principes figés

Les principes numériques et d’ordre d’écriture sont ceux de [`02-modele-cible.md`](../upload/02-modele-cible.md). Rappel opposable :

1. **Un geste, un `batchId`.** Y compris pour un seul fichier. Submit et drop passent par le même `startBatch` **après** filtrage. [`02` §1](../upload/02-modele-cible.md), [`03` Identité](../upload/03-risques-organisation.md).
2. **Les enfants restent les moteurs.** `upload_id` et `encryptTaskId` ne sont pas la ligne produit. La liste masque les enfants tant que le parent est listable. [`02` §1 et §5](../upload/02-modele-cible.md).
3. **Le pourcentage n’est pas un champ maître.** `workDone = Σ (u_i + e_i)`, `workTotal = Σ 2 × S_i` pour `S_i > 0`. Même formule pour la barre du lot, la barre primaire de chaque ligne, et le centre. [`02` §2](../upload/02-modele-cible.md).
4. **Pipeline de profondeur 1.** Au plus un envoi et un chiffrement actifs. Le tick n’est pas exécuté dans la requête de finalize. Contre-pression disque avant d’ouvrir le fichier suivant. [`02` §3](../upload/02-modele-cible.md).
5. **Annuler fige le manifeste.** Statut `cancelling` avant tout `finalize` concurrent. Les fichiers déjà livrés restent. Les clairs `EPIC-ENC-RETRY` ne sont pas détruits par ce bouton. [`02` §4](../upload/02-modele-cible.md).
6. **Relire n’est pas reprendre.** `cancelled` (et `done`) s’ouvrent dans une modale dédiée, fermeture seule. Interdit d’appeler `FilesOperations.resume` pour cette action. [`02` §6](../upload/02-modele-cible.md).
7. **Persistance avant peinture.** Le snapshot de lot existe avant le premier chunk et avant le premier upsert du centre, sinon G1 l’efface. [`02` §5 et §7](../upload/02-modele-cible.md), [`03`](../upload/03-risques-organisation.md).

EPIC-OPS US-17 reste le contrat des **moteurs**. Cet épic amende la **surface** du centre pour l’envoi : une ligne parent, plus une ligne produit par fichier. Ne pas lire US-17 comme l’interdiction du parent.

## 3. Ordre de livraison

L’ordre interdit est « barre dans la modale, persistance ensuite » ([`03` Découpage](../upload/03-risques-organisation.md)).

| Ordre | Story | Bloque |
|---|---|---|
| 1 | US-01 identité + US-02 manifeste | tout le reste |
| 2 | US-03 formule | US-04, US-08 |
| 3 | US-05 pipeline | US-06 (il faut connaître `fallbackUploadId` et le chiffrement parallèle) |
| 4 | US-04 modale de progression, US-08 ETA | — |
| 5 | US-06 annulation | US-07 |
| 6 | US-07 relecture, US-09 toasts, US-10 purge / règle / contrats | clôture |

US-10 se rédige au fil de l’eau : un critère n’est coché que si le vecteur ou le test nommé existe.

## 4. Stories

### US-01 — Un geste, un lot

**En tant qu’** utilisateur qui envoie un ou plusieurs fichiers,  
**je veux** qu’Envoyer et le glisser-déposer créent la même opération,  
**afin qu’** il n’y ait pas deux modèles selon le geste.

**Contrat :** [`02` §1](../upload/02-modele-cible.md). **À ne pas faire :** [`03` Identité](../upload/03-risques-organisation.md).

**Statut : livré (identité seulement).** Le pipeline est livré en US-05. L’annulation groupée est livrée en US-06. La relecture en lecture seule est livrée en US-07. Le pourcentage de la ligne vivante vient de la formule US-03.

**Critères :**

- [x] Les deux gestes appellent `startBatch` après `shouldFilterSystemUploadPath` et les plafonds de file déjà en place. Le lot n’est pas créé puis filtré.
- [x] `batchId` est un hex de 32 caractères, non devinable, créé côté serveur avant le premier chunk.
- [x] Un seul fichier est un lot d’un item. Pas de chemin UI qui publie encore un `chunk_upload` nu comme ligne produit.
- [x] `zip_extract`, `archive_prepare` et le téléchargement listing sont inchangés ([`02` §1](../upload/02-modele-cible.md), EPIC-OPS US-16).

### US-02 — Manifeste et liste

**En tant que** centre des opérations,  
**je veux** une vérité serveur du lot, résumée dans la liste et détaillée à la demande,  
**afin qu’** un refresh ou un second onglet voie la même opération.

**Contrat :** [`02` §5 et §7](../upload/02-modele-cible.md). **Écart :** [`01` Historique](../upload/01-ecart-existant.md). **À ne pas faire :** manifeste seulement client, liste inline de milliers d’items, réécriture du snapshot chunk ([`03` Identité, Relecture](../upload/03-risques-organisation.md)).

**Statut : livré (manifeste et liste).** Le résumé serveur recalcule `workDone`, `workTotal`, le pourcentage et les compteurs de phases à la lecture. Le manifeste est tenu depuis les metas chunk et chiffrement. La formule affichée est US-03. L’affichage de la page de détail reste US-07.

**Critères :**

- [x] Snapshot mutable jusqu’au statut terminal, puis remplacement atomique et immuable.
- [x] Création du snapshot avant le premier upsert centre (survit à G1, EPIC-OPS §5.4).
- [x] `GET /files/operations` expose le résumé (`status`, label, compteurs de travail, compteurs de phases, `finished_at`), pas `items[]`.
- [x] `GET /files/operations/batch/{batchId}` renvoie les items, paginé, owner contrôlé.
- [x] Les lignes `chunk_upload` et `file_encrypt` liées à un parent listable sont masquées. Si le parent est absent, les enfants réapparaissent.
- [x] La liste des chemins n’est pas écrite dans le snapshot `chunk_upload` (immuabilité E5 conservée).
- [x] Chaque item porte `clientKey`, chemins, `expectedBytes`, `phase`, `uploadId`, `encryptTaskId`, `fallbackUploadId`, `uploadBytes`, `encryptBytes`, `errorKey` comme dans [`02` §5](../upload/02-modele-cible.md).

### US-03 — Pourcentage de travail

**En tant qu’** utilisateur qui mélange un fichier de 2 Gio et un fichier de 1 Mio,  
**je veux** que le petit fichier ne pèse presque rien dans la barre, envoi et chiffrement compris,  
**afin que** la progression représente le volume, pas le nombre de fichiers.

**Contrat :** [`02` §2.1 à §2.3](../upload/02-modele-cible.md). **Écart :** [`01` Progression](../upload/01-ecart-existant.md). **À ne pas faire :** [`03` Pourcentage](../upload/03-risques-organisation.md).

**Statut : livré (formule).** `UploadWorkProgress` et `public/js/upload-work.js` partagent `tests/Fixtures/upload/work-progress-vectors.json`. La barre du lot, la barre primaire de chaque ligne et le pourcentage du centre lisent ce résultat. Le libellé « fichier i/n », le détail de phase et la reprise de la modale restent US-04. L’ETA du lot est livrée en US-08.

**Critères :**

- [x] `u_i` et `e_i` sont des octets de clair, bornés à `S_i`. Un tick qui expose du chiffré est projeté sur le clair.
- [x] `workTotal = Σ 2 × S_i` pour `S_i > 0`. `S_i = 0` est exclu du travail, reste dans la liste, et ne provoque pas de division par zéro.
- [x] Lot composé uniquement de fichiers vides : 0 % tant que `running`, 100 % seulement si `done`.
- [x] Un item `failed` après envoi complet laisse `u_i = S_i` et `e_i` figé. Le lot n’atteint pas 100 % et n’est pas `done`.
- [x] Les `pending` restent dans le dénominateur. L’annulation ne renormalise pas.
- [x] Le serveur recalcule depuis les compteurs. Il ne fait pas foi d’un `percent` stocké.
- [x] Les mêmes vecteurs (1 Mio + 2 Gio, chiffrement seul, zéro octet, annulation avec `pending`) couvrent le calcul JS et le calcul PHP.

### US-04 — Modale de progression raccord avec le centre

**En tant qu’** utilisateur qui suit l’envoi,  
**je veux** la même barre dans la modale, sur chaque fichier, et dans le centre,  
**afin de** voir le détail envoi / chiffrement sans un second pourcentage contradictoire.

**Contrat :** [`02` §2.2 et §6.1](../upload/02-modele-cible.md). **Écart :** `paintEncryptProgress` et `currentUploadOpsTask()` dans [`01`](../upload/01-ecart-existant.md).

**Statut : livré (modale de progression).** Réduire puis Reprendre rouvre la file du lot en cours. Après rechargement, la file vient du manifeste. Le pipeline est livré en US-05. L’annulation groupée est livrée en US-06. La relecture d’un lot terminé est livrée en US-07. L’ETA du lot est livrée en US-08.

**Critères :**

- [x] La barre globale du lot et la barre primaire de chaque ligne utilisent US-03. Le détail de phase (envoi, chiffrement) est secondaire et ne remplace pas la barre primaire.
- [x] Le libellé de l’opération est le résumé du lot (nombre de fichiers, octets), pas le nom du fichier en cours.
- [x] Réduire puis Reprendre rouvre la modale de progression du `batchId` (file + phases), pas le sélecteur de fichiers.
- [x] Le chiffrement d’un fichier ne réécrit plus la barre globale avec `done/total` de ce seul fichier.
- [x] Libellés dans toutes les locales qui portent déjà `files.ops.*` / `files.upload.multi.*`.

### US-05 — Pipeline et budgets

**En tant qu’** utilisateur qui envoie plusieurs fichiers,  
**je veux** que le chiffrement d’un fichier reçu démarre pendant l’envoi du suivant,  
**afin de** ne pas attendre la fin de tous les chiffrements pour continuer, sans remplir le disque.

**Contrat :** [`02` §3](../upload/02-modele-cible.md). **Écart :** `uploadFileQueue` / `pollUntilTerminal` avant le fichier suivant ([`01`](../upload/01-ecart-existant.md)). **À ne pas faire :** [`03` Pipeline](../upload/03-risques-organisation.md).

**Statut : livré (pipeline).** Un seul envoi de chunks et un seul chiffrement à la fois. Le fichier suivant s’envoie pendant le tick du précédent. L’attente disque laisse le fichier en attente. L’annulation groupée est livrée en US-06. La relecture est livrée en US-07. L’ETA de travail est livrée en US-08.

**Critères :**

- [x] Au plus une session chunk en écriture et au plus un job `file_encrypt` en ticks.
- [x] Un POST de chunk du fichier *n+1* est possible pendant un tick du fichier *n*. Le chiffrement n’est pas exécuté dans la requête de finalize.
- [x] `finalize` ne crée pas de `file_encrypt` si le lot est `cancelling` ou terminal.
- [x] Avant d’ouvrir la session *n+1*, le libre disque couvre les clairs déjà reçus non consommés + le temporaire de chiffré actif + la taille de *n+1*. Sinon *n+1* reste `pending` (attente, pas échec du lot).
- [x] Le quota est évalué sur la somme des chiffrés finaux encore à produire. Un refus en cours de lot n’efface pas les `SharedFile` déjà `done`.
- [x] Le fallback UP-504b enregistre `fallbackUploadId` sur l’item. La profondeur d’envoi reste 1.

### US-06 — Un Annuler pour tout le geste

**En tant qu’** utilisateur qui renonce à un envoi en cours,  
**je veux** un seul bouton qui stoppe l’envoi et le chiffrement encore actifs,  
**afin que** le geste entier passe en historique annulé, y compris les fichiers pas encore commencés.

**Contrat :** [`02` §4](../upload/02-modele-cible.md). **Écart :** [`01` Annulation](../upload/01-ecart-existant.md). **À ne pas faire :** [`03` Annulation](../upload/03-risques-organisation.md).

**Statut : livré (annulation).** Un bouton dans la modale de progression et le même POST sur la ligne du centre. Le lot passe `cancelling` avant l’arrêt des enfants. Les fichiers déjà livrés restent. La relecture en lecture seule est livrée en US-07.

**Critères :**

- [x] Un seul contrôle dans la modale de progression, et la même action sur la ligne de lot du centre. Pas d’annulation item par item.
- [x] `POST` idempotent, CSRF, owner contrôlé. Déjà terminal → même snapshot, `finished_at` non réécrit.
- [x] Le lot passe `cancelling` avant le parcours des items.
- [x] Item `uploading` : cancel de `uploadId` et de `fallbackUploadId` s’il existe.
- [x] Item `encrypting` : cancel chiffrement existant, pas de `SharedFile`.
- [x] Item `pending` : phase `cancelled` dans le manifeste, sans session.
- [x] Item `done` : inchangé, fichier livré conservé.
- [x] Clair retenu par EPIC-ENC-RETRY : non supprimé par ce bouton.
- [x] Manifeste figé, `status = cancelled`, même s’il reste des items `done`. Le libellé donne les compteurs `done` / `cancelled` / `failed`.
- [x] Le drapeau navigateur (abort XHR, arrêt du poll) accompagne le POST. Après refresh, aucun enfant du lot n’est encore `running`.

### US-07 — Historique consultable, sans reprise

**En tant qu’** utilisateur qui rouvre un envoi annulé,  
**je veux** une liste figée de ce qui était prévu (chemin, taille, phase, envoi, chiffrement),  
**afin de** comprendre le geste, puis fermer, sans relancer quoi que ce soit.

**Contrat :** [`02` §6.2 et §6.3](../upload/02-modele-cible.md). **Écart :** le bouton Voir appelle `resume` ([`01` Réouverture](../upload/01-ecart-existant.md)). **À ne pas faire :** [`03` Relecture](../upload/03-risques-organisation.md).

**Statut : livré (relecture).** Détails ouvre une modale distincte, en lecture seule, paginée depuis le manifeste. Un lot terminé ne rouvre plus la modale d’envoi. L’ETA de travail est livrée en US-08.

**Critères :**

- [x] Une seule ligne d’historique pour le lot. Pas de bouton Reprendre ni Annuler sur `cancelled`.
- [x] L’action **Détails** appelle une ouverture `inspect`. Elle n’appelle pas `FilesOperations.resume`.
- [x] Modale distincte de `#filesUploadModal`. Fermeture seule (croix, Fermer, Échap, backdrop). Pas Famille B `running` : pas Réduire, pas Annuler, pas Envoyer, pas Réessayer, pas de lien de téléchargement.
- [x] Le contenu vient du GET de détail (US-02) : en-tête figé + lignes. Au-delà du seuil d’affichage, pagination ou repli, sans oublier d’items côté serveur.
- [x] Un lot `done` peut utiliser la même modale, toujours sans action métier.
- [x] Rétention : la ligne disparaît de `GET /files/operations` 86400 s après `finished_at` du lot (EPIC-OPS US-18). Les `SharedFile` livrés ne sont pas supprimés par cette rétention.

### US-08 — ETA du travail du lot

**En tant qu’** utilisateur qui attend la fin de l’envoi et du chiffrement,  
**je veux** un temps restant stable sur toute l’opération,  
**afin de** ne pas le voir repartir de zéro à chaque fichier ou à chaque phase.

**Contrat :** [`02` §2.4](../upload/02-modele-cible.md), règle `.cursor/rules/transfer-eta.mdc`. **À ne pas faire :** [`03` Pourcentage / ETA](../upload/03-risques-organisation.md).

**Statut : livré (ETA).** Un seul estimateur pour le lot, nourri avec le travail envoi plus chiffrement. Le libellé dit « de travail ». Le toast unique reste US-09.

**Critères :**

- [x] Un seul `TransferEta` pour le lot, nourri avec `(workDone, workTotal)` de US-03, sans réinitialisation par fichier ni par phase.
- [x] Réinitialisation au démarrage du lot uniquement (et à l’annulation : affichage vidé).
- [x] Le libellé présente un débit de travail, pas un débit socket.
- [x] Aucune formule d’ETA hors `transfer-eta.js`.

### US-09 — Un toast pour le lot

**En tant qu’** utilisateur qui envoie quinze fichiers,  
**je veux** un seul avis de fin,  
**afin de** ne pas recevoir un toast par chiffrement.

**Contrat :** [`02` §6.1](../upload/02-modele-cible.md). **À ne pas faire :** laisser L1 ack chaque enfant ([`03` Découpage](../upload/03-risques-organisation.md)).

**Statut : livré (toast).** Un seul avis porte sur le lot. `notified` est persisté par l’ack. Un enfant `file_encrypt` ne toaste pas tant que le parent est la ligne produit. La règle Cursor et la purge restent US-10.

**Critères :**

- [x] `notified` est porté par le lot.
- [x] Tant que le parent est la ligne produit, un `file_encrypt` enfant ne déclenche pas son propre toast ni son propre `POST /files/operations/ack`.
- [x] La ligne d’historique reste après l’ack (notify-only, EPIC-OPS §5.2).

### US-10 — Purge, règle et contrats

**En tant que** mainteneur,  
**je veux** que la purge globale, la règle Cursor et les tests parlent du lot,  
**afin qu’** une implémentation partielle ne réintroduise les anti-patterns.

**Contrat :** [`02` §4](../upload/02-modele-cible.md) (dernier alinéa, purge), [`03` carte et découpage](../upload/03-risques-organisation.md). Dépendance livrée : EPIC-OPS-PURGE.

**Statut : livré (clôture).** La purge d’un lot ouvert fige le manifeste comme Annuler. La règle du centre sépare la ligne produit des moteurs. Les tests de clôture couvrent finalize, Détails et les vecteurs numériques.

**Critères :**

- [x] `POST /files/operations/purge` sur un lot `running` exécute la séquence US-06, pas seulement le retrait de la ligne.
- [x] `.cursor/rules/operations-center.mdc` distingue, à l’implémentation, la ligne produit `upload_batch` et les moteurs enfants. La règle n’est pas mise à jour tant que le comportement n’est pas dans le code.
- [x] Test : `finalize` ne crée pas de job quand le lot est `cancelling`.
- [x] Test : l’action Détails d’un lot `cancelled` n’appelle pas `resume`.
- [x] Test : vecteurs numériques US-03 partagés JS et PHP.
- [x] Un test qui ne fait que chercher la chaîne `upload_batch` dans un fichier ne suffit pas à cocher un critère de cet épic.

## 5. Parcours

| # | Scénario | Attendu | Story |
|---|---|---|---|
| B1 | Drop de 15 fichiers, ou Envoyer des mêmes fichiers | Une ligne centre, un `batchId` | US-01, US-02 |
| B2 | 2 Gio + 1 Mio, envoi du petit terminé, gros à peine commencé | La barre bouge comme le gros fichier | US-03, US-04 |
| B3 | Fichier 1 finalisé, fichier 2 en chunks | Tick de chiffrement du fichier 1 pendant un chunk du fichier 2 | US-05 |
| B4 | Disque insuffisant pour le clair suivant | L’envoi attend, le lot ne passe pas `failed` pour ça | US-05 |
| B5 | Annuler au milieu, certains fichiers déjà livrés | Une ligne `cancelled`, livrés conservés, pending listés comme annulés | US-06, US-07 |
| B6 | Détails sur cette ligne | Liste figée, fermeture seule, pas de poll | US-07 |
| B7 | F5 pendant `running` | Le lot revient avec les mêmes compteurs | US-02, US-03 |
| B8 | Double POST cancel | Même `finished_at`, pas de second cleanup destructeur | US-06 |
| B9 | Purge globale pendant un lot actif | Même effet que Annuler | US-10 |
| B10 | +24 h | Ligne absente, `SharedFile` des items `done` encore là | US-07 |

## 6. Fichiers pressentis

Indication, pas un design d’API figé au-delà de [`02`](../upload/02-modele-cible.md) :

- orchestration et snapshot : `src/Service/File/` (nouveau service de lot, branchement `OperationsListService`) ;
- cancel : route dédiée à côté de `/files/upload/cancel` et `/files/operations/purge` ;
- client : `public/js/files-space.js` (file, barres), `public/js/files-operations.js` (`inspect` distinct de `resume`), `public/js/files-operations-center.js` (Détails) ;
- modale de relecture : partial Twig sous `templates/operations/` ;
- formule : un module JS + un calcul PHP, vecteurs communs en test.
