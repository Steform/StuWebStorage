# EPIC OPS-LIVE — Centre des opérations : reprise fidèle, barres live, plafond d’envois

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-OPS-LIVE |
| Statut | **Implémenté** (US-01 … US-06) |
| Auteur | Stephane H. |
| Date | 2026-11-30 |
| Projet | StuWebStorage (Symfony 8.1 / PHP 8.4 / JS vanilla / Bootstrap 5) |
| S’appuie sur | [EPIC-OPS](./EPIC-OPS-centre-operations.md) (contrat centre, Famille B, G1), [EPIC-UP-BATCH](./EPIC-UP-BATCH-envoi-groupe.md) (ligne `upload_batch`, manifeste), [`docs/upload/02-modele-cible.md`](../upload/02-modele-cible.md) §6 |
| Complète | EPIC-OPS **P3** (reprendre = modal + hydrate) sans remplacer le chrome Famille B |
| Ne remplace pas | Téléchargements listing, pipeline batch (formule, annulation groupée), EPIC-ENC-RETRY (**Réessayer** reste distinct de **Ouvrir**) |
| Règles à aligner | `.cursor/rules/operations-center.mdc` |
| Diagnostic d’écart | Comportement actuel vs besoin — analyse chat 2026-11-30 ; garde `loadBatchProgress` + file locale mono-modale |
| Index | [`docs/epics/README.md`](./README.md) |

---

## 0. Pourquoi

Avec [EPIC-UP-BATCH](./EPIC-UP-BATCH-envoi-groupe.md) livré, le centre peut lister **plusieurs** lots `upload_batch` en parallèle (plusieurs onglets, ou un lot serveur encore `running` pendant qu’un autre geste démarre ailleurs). L’UI d’envoi reste **une seule** modale et **une seule** file `queueEntries` par onglet.

Symptômes observés :

1. **Ouvrir** (aujourd’hui libellé *Reprendre*) le premier gros envoi alors qu’un second lot tourne affiche la progression du **mauvais** lot : `hydrate` fixe `activeBatchId`, mais `loadBatchProgress` **abandonne** si des `File` locaux sont encore dans la file ; `paintWorkBars` continue d’alimenter la modale depuis la file en mémoire.
2. Le centre n’affiche qu’un **pourcentage texte**, pas de barre ; le rafraîchissement serveur n’a lieu qu’**à l’ouverture** du panneau (`refresh()` sur `show.bs.collapse`) — pas de tick tant que le centre reste ouvert (`pollTimer` déclaré mais jamais armé).
3. Aucun **plafond produit** sur le nombre d’opérations d’envoi simultanées côté owner (seul `uploadBusy` empêche un second lot dans le **même** onglet pendant le cycle client).

---

## 1. Vision

> Le centre des opérations montre chaque opération active avec une **barre** à jour. Tant que le panneau est ouvert, les pourcentages **continuent** de progresser pour toutes les lignes en cours. **Ouvrir** une ligne rouvre la vue **de cette** `taskId` (manifeste serveur ou exécuteur dédié), jamais celle d’un autre lot. Le nombre de lots d’envoi **actifs** est plafonné (défaut **5**, surcharge `.env`).

---

## 2. Principes figés

### P1 — Ouvrir ≠ Réessayer ≠ Détails (terminaux)

| Statut / type | Bouton centre | Action |
|---|---|---|
| `running` / `pending` / `cancelling` (tous types Famille B listés) | **Ouvrir** | `FilesOperations.resume(taskId)` → modale + `hydrate` **du bon contexte** |
| `file_encrypt` / `failed` + `retrySupported` | **Réessayer** | Inchangé (EPIC-ENC-RETRY) |
| `upload_batch` terminal (`done`, `failed`, `cancelled`) | **Détails** | `FilesBatchInspect` — pas `resume` |
| Historique autres types | **Voir** ou aucun | Selon EPIC-OPS actuel |

Le renommage UI **Reprendre → Ouvrir** ne change pas le nom de la fonction JS `resume` (stabilité des contrats).

### P2 — Une ouverture = une vérité pour cette `taskId`

Pour `upload_batch` **running** :

- La modale affiche le **manifeste** (`GET /files/operations/batch/{batchId}`) ou la file **locale** **uniquement** si `batchId` === lot **dont cet onglet** envoie encore les octets (même `activeBatchId` + pipeline actif).
- Si un **autre** lot pilote la file locale : **Ouvrir** remplace la vue par le manifeste du lot choisi (ou bascule explicite avec annulation du conflit documentée) — **interdit** de peindre la barre globale du lot A avec les octets du lot B.
- Les mises à jour temps réel de la modale pour le lot « conduit » par l’onglet n’écrasent pas `activeBatchId` tant qu’une vue « lecture seule manifeste » d’un autre lot est affichée sans reprise d’envoi (à trancher en US-01 : soit séparation vue / pilote, soit une seule opération conductrice par onglet).

Pour `file_encrypt`, `zip_extract`, `archive_prepare` : comportement EPIC-OPS inchangé, mais soumis au même test « la modale montre la tâche demandée ».

### P3 — Barres dans le centre

Chaque ligne **En cours** avec `progressKnown !== false` affiche une **barre Bootstrap** (`role="progressbar"`) alignée sur `percent` du contrat tâche (même valeur que le texte actuel). Lignes sans octets connus : libellé navigateur / vide — pas de barre fictive.

### P4 — Rafraîchissement live du centre

- **À l’ouverture** du panneau : `GET /files/operations` (comportement actuel conservé).
- **Panneau ouvert** : polling périodique (intervalle documenté, cible ~2–5 s, pas plus agressif que la charge réseau raisonnable) tant que `menuEl` est visible (`show`), arrêté à la fermeture ou `pagehide`.
- Le poll met à jour **toutes** les lignes actives depuis le serveur ; les types dont la progression n’est mise à jour que côté client (ex. chunk actif dans **cet** onglet) peuvent toujours recevoir des `upsert` locaux entre deux polls — le merge ne doit pas régler une ligne `running` serveur à un pourcentage **inférieur** sans raison (stratégie max(local, server) ou serveur fait foi hors pilote local — détail US-04).

### P5 — Plafond d’envois concurrents

- Variable d’environnement : `APP_UPLOAD_MAX_CONCURRENT_BATCHES` (nom exact à figer en US-05), entier ≥ 1, **défaut 5** si absent ou invalide.
- Compte : lots `upload_batch` de l’owner en statut OPS actif (`pending`, `running`, `cancelling`) — même définition que le badge « en cours » pour ce type.
- **Création** de lot (`POST` création batch / équivalent) : si le plafond est atteint → refus JSON explicite (`error_code` + message i18n), pas de snapshot partiel.
- Option produit : compter ou non les `chunk_upload` orphelins sans parent — **décision US-05** : par défaut **non** (seuls les `upload_batch` produit).

### P6 — Hors périmètre

- Multi-pipeline : plusieurs envois **actifs dans le même onglet** avec plusieurs XHR (hors EPIC-UP-BATCH pipeline profondeur 1) — sauf si requis pour corriger P2 ; sinon documenter « un conducteur réseau par onglet ».
- Téléchargements, Messenger, deep-link `?task=`.
- Modifier la formule `workDone` / `workTotal` (EPIC-UP-BATCH US-03).

---

## 3. Ordre de livraison

| Ordre | Story | Bloque |
|---|---|---|
| 1 | US-01 Reprise fidèle (`upload_batch`) | US-02 à US-04 (tests manuels multi-lots) |
| 2 | US-02 Libellé Ouvrir | — |
| 3 | US-03 Barres centre | US-04 (affichage cohérent) |
| 4 | US-04 Poll centre ouvert | — |
| 5 | US-05 Plafond envois `.env` | — |
| 6 | US-06 Contrats, règle Cursor, i18n | clôture |

---

## 4. Stories

### US-01 — Ouvrir affiche le bon lot

**En tant qu’** utilisateur avec plusieurs envois en cours,  
**je veux** qu’en cliquant **Ouvrir** sur une ligne du centre la modale reflète **cet** envoi,  
**afin de** ne pas voir la file ou la barre d’un autre lot.

**Références :** [`02-modele-cible.md` §6.1](../upload/02-modele-cible.md) ; `public/js/files-space.js` (`hydrate`, `loadBatchProgress`) ; `public/js/files-operations.js` (`resume`).

**Critères :**

- [ ] Scénario repro : lot A (gros fichier) réduit ou en arrière-plan ; lot B (fichiers plus petits) actif dans le même onglet ou second onglet ; **Ouvrir** sur A affiche le manifeste / la progression de A (label, file, barre globale cohérente avec `GET /files/operations/batch/{A}`), pas B.
- [ ] Suppression ou contournement de la garde qui empêche `loadBatchProgress` quand `queueEntries` contient des `File` **d’un autre** `batchId` (distinction par id, pas blocage aveugle).
- [ ] `paintWorkBars` / `currentUploadOpsTask` n’attribuent pas le `taskId` du lot ouvert aux octets d’un pipeline rattaché à un autre `batchId` (séparation « vue consultée » vs « lot piloté » documentée dans le code).
- [ ] Lot ouvert en vue manifeste seule : pas de bouton Annuler qui cible le mauvais id ; Annuler reste sur le lot affiché si `cancelSupported` (comportement EPIC-UP-BATCH).
- [ ] Tests : extension `OperationsCenterContractTest` ou test fonctionnel dédié sur les garde-fous JS (chaînes critiques) ; scénario manuel ou E2E listé dans la story si pas d’automate multi-lot.

### US-02 — Reprendre devient Ouvrir

**En tant qu’** utilisateur,  
**je veux** le libellé **Ouvrir** sur les opérations encore en cours,  
**afin que** l’action soit comprise comme « afficher cette opération », pas « reprendre un téléchargement navigateur ».

**Critères :**

- [ ] Clé `files.ops.resume` → libellé **Ouvrir** (fr) ; équivalents en, de, lt, no cohérents (ex. *Open*, pas *Resume*).
- [ ] `data-msg-resume` dans `_operations_center_nav.html.twig` inchangé en nom d’attribut ; valeur traduite mise à jour.
- [ ] EPIC-OPS / ENC-RETRY : **Réessayer** et **Détails** / **Voir** inchangés ; documentation EPIC-OPS-LIVE P1 référencée depuis `.cursor/rules/operations-center.mdc` (phrase « Resume » → « Open (Ouvrir) » côté UI).
- [ ] Pas de renommage public de `FilesOperations.resume` ni des routes.

### US-03 — Barres de progression dans le centre

**En tant qu’** utilisateur,  
**je veux** une barre de progression sur chaque opération en cours dans le centre,  
**afin de** voir l’avancement sans ouvrir la modale.

**Critères :**

- [ ] `buildRow` (actif) : barre `progress` + `progress-bar` Bootstrap, `aria-valuenow` = `percent`, largeur = `percent` %.
- [ ] Caption texte (`42 %`) conservée ou intégrée (accessibilité : barre + texte visible).
- [ ] `progressKnown === false` : pas de barre ; message `data-msg-browser` comme aujourd’hui.
- [ ] Styles dans `operations-center.css` : lisibles en thème clair / sombre, ligne history inchangée (badge statut seulement).
- [ ] À l’ouverture du panneau, les barres reflètent le dernier `refresh()` (données serveur).

### US-04 — Progression live panneau ouvert

**En tant qu’** utilisateur qui laisse le centre ouvert,  
**je veux** que les barres et pourcentages continuent d’évoluer pour **toutes** les opérations en cours,  
**afin de** suivre 1, 2 ou 5 jobs sans rouvrir le panneau.

**Critères :**

- [ ] `pollTimer` armé sur `show.bs.collapse`, arrêté sur `hide.bs.collapse` et `pagehide` (nettoyage existant complété).
- [ ] Intervalle configurable côté JS (constante documentée, ex. 3000 ms) ou `data-ops-poll-ms` sur `#files-operations-center` avec défaut.
- [ ] Chaque tick : `GET /files/operations`, merge G1 (prune absent) comme `refresh()` actuel, **sans** fermer le panneau.
- [ ] Vérification manuelle : deux lots `running` (deux onglets) → les deux lignes progressent dans le centre ouvert.
- [ ] Pas de fuite d’intervalle sur navigation SPA légère ; test contract sur présence `setInterval` / `clearInterval` couplé au collapse.

### US-05 — Plafond de lots d’envoi simultanés

**En tant qu’** administrateur / produit,  
**je veux** limiter le nombre d’envois groupés actifs par espace,  
**afin de** protéger le serveur et éviter une file illisible d’opérations parallèles.

**Critères :**

- [ ] Paramètre `APP_UPLOAD_MAX_CONCURRENT_BATCHES` documenté dans `.env` / README configuration ; défaut **5**.
- [ ] Résolution PHP centralisée (ex. méthode sur `FilesController` ou service dédié), réutilisée à la création de lot.
- [ ] Si count actif ≥ plafond : HTTP 409 ou 422 JSON avec code stable (`upload_batch.concurrent_limit`) et flash / message i18n côté client sur la modale d’envoi.
- [ ] Le comptage n’inclut pas les lignes Historique ; `cancelling` compte comme actif jusqu’au terminal.
- [ ] Test unitaire ou fonctionnel : création refusée au seuil ; création OK sous le seuil.
- [ ] Optionnel : exposer le plafond en `data-*` sur la modale d’envoi pour message préventif avant submit.

### US-06 — Contrats et documentation

**En tant que** mainteneur,  
**je veux** des contrats et règles à jour,  
**afin que** les régressions sur le centre multi-opérations soient détectées en CI.

**Critères :**

- [ ] `tests/Functional/Files/OperationsCenterContractTest.php` (ou nouveau fichier) : chaînes poll, barre OPS, garde hydrate si applicable.
- [ ] Test création batch au plafond (US-05).
- [ ] Mise à jour `.cursor/rules/operations-center.mdc` (Ouvrir, barres, poll, plafond).
- [ ] Entrée **OPS-LIVE** dans [`docs/epics/README.md`](./README.md).
- [ ] Lien depuis EPIC-OPS en « complément » si une phrase d’orientation ajoutée en tête d’EPIC-OPS (optionnel, une ligne).

---

## 5. Matrice écart → story

| Constats (état livré) | Story |
|---|---|
| `loadBatchProgress` ignore le manifeste si `File` présents | US-01 |
| Modale mono-état ; progression croisée entre lots | US-01 |
| Bouton *Reprendre* | US-02 |
| `%` texte seulement dans `buildRow` | US-03 |
| `refresh` uniquement à l’ouverture ; pas de poll | US-04 |
| Aucune limite `.env` sur lots actifs | US-05 |

---

## 6. Dépendances et risques

| Risque | Mitigation |
|---|---|
| Poll agressif sur grands comptes | Intervalle ≥ 2 s ; une seule requête liste, pas de N requêtes batch |
| Conflit onglet A pilote / onglet B consulte | Serveur fait foi au poll ; onglet pilote continue `upsert` local (US-04) |
| Utilisateur à 5 lots veut un 6ᵉ | Message clair ; arrêter ou attendre fin d’un lot |
| US-01 impose refonte « vue vs pilote » | Décision d’implémentation dans la PR US-01, notée dans le commit |

---

## 7. Non-objectifs

- Revoir EPIC-OPS US-17 (moteurs 4b) ou masquage enfants batch.
- Barres ETA / débit dans le centre (reste EPIC-ETA sur les modales).
- Autoriser 6ᵉ lot sans configuration admin.