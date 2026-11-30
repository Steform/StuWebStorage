# EPIC ENC-RETRY — Reprise du chiffrement sans réupload

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-ENC-RETRY |
| Statut | **Implémenté** |
| Auteur | Stephane H. |
| Date | 2026-11-27 |
| Projet | StuWebStorage (Symfony 8.1 / PHP 8.4 / JS vanilla) |
| Dépend de | `EPIC-ENC` (job `file_encrypt`), `EPIC-OPS` (centre, Historique), `OpsRetention::TERMINAL_SECONDS` |
| Ne remplace pas | Annulation utilisateur, purge globale, succès (`done` supprime le clair) |
| Lot d’envoi | **Proposé** — [EPIC-UP-BATCH](./EPIC-UP-BATCH-envoi-groupe.md) US-06 : Annuler un lot ne supprime pas le clair retenu. US-07 : pas de Réessayer dans la modale de relecture. Détail : [`docs/upload/02-modele-cible.md` §4 et §6.3](../upload/02-modele-cible.md). |
| Règles à aligner à l’implémentation | `.cursor/rules/operations-center.mdc`, `.cursor/rules/crypto-progress-eta.mdc` |
| Index | [`docs/epics/README.md`](./README.md) |

---

## 0. Pourquoi

Le fichier clair est **déjà sur le serveur** à la fin de l’envoi (`finalize` → `.part`). Le chiffrement est une tâche **après** cet envoi.

Aujourd’hui, deux comportements obligent à renvoyer les octets :

1. **Reprendre** une ligne `file_encrypt` rouvre la modale d’upload (`modalKey: files_upload`, même exécuteur que `chunk_upload`). L’utilisateur revoit le sélecteur de fichier.
2. **`fail()`** appelle `abortSession` : le `.part` et la meta chunk disparaissent tout de suite. Le chiffré partiel est aussi effacé. Il ne reste rien à rechiffrer.

Un échec de chiffrement (disque, quota, droits, erreur de stockage) n’invalide pas l’envoi déjà terminé. Rejouer l’upload est du travail inutile.

---

## 1. Vision

> Après un échec de chiffrement, le clair reste **24 h**. Sur cette ligne, le centre affiche **Réessayer**, pas **Reprendre**. Reprendre reste réservé au chiffrement **en cours**. La suppression du clair retenu se fait **à la prochaine activité** du propriétaire, sans cron.

---

## 2. Principes figés

### P1 — L’envoi réussi n’est pas à refaire

`chunk_upload` terminal `done` reste un succès. L’échec concerne **uniquement** `file_encrypt`. Pas de nouveau parcours d’upload, pas de resélection de fichier.

### P2 — Échec : conserver le clair 24 h

Fenêtre = `OpsRetention::TERMINAL_SECONDS` (86400 s), ancrée sur le **premier** `finished_at` d’échec (`retain_until`, non renouvelé par un nouvel essai).

Conservé : le fichier clair assemblé, rattaché au job `file_encrypt`.

Effacé tout de suite à l’échec : chiffré partiel et index CVF2 incomplets (un nouvel essai repart du clair, pas d’un `.dat` tronqué).

### P3 — Le clair retenu n’appartient plus au cycle chunk

La purge des sessions `chunk_upload` (TTL depuis `created_at` de l’envoi) ne doit pas supprimer ce clair. À l’échec, la session chunk est close **sans** `unlink` du clair ; le chemin retenu est porté par la meta du job encrypt.

### P4 — Réessayer depuis le centre, pas Reprendre

Sur la ligne Historique `failed`, le bouton est **Réessayer** tant que le clair existe et que `now <= retain_until`. Il relance le job `file_encrypt` sur ce clair (même `taskId`, retour en `running`).

Ce n’est pas **Reprendre** : Reprendre rouvre une opération encore en cours. Ici l’opération est terminée en échec ; le geste est un nouvel essai. Pas de bouton Voir qui ouvre le formulaire d’upload.

### P5 — Reprendre un chiffrement en cours ≠ upload

`running` : **Reprendre** affiche la phase Chiffrement (ticks, `plainDone` / `plainTotal`, ETA `TransferEta`). Le sélecteur de fichier et la file d’envoi ne sont pas l’écran de reprise.

### P6 — Suppression lazy, pas de cron

Pas de nouvelle tâche planifiée. Pas de dépendance à `app:operations:purge-expired` pour le produit.

Le clair retenu et la meta encrypt expirés sont retirés sur la **prochaine activité du propriétaire** qui touche déjà les opérations (liste centre, tick, création de job, tentative de rechiffrement). Même compromis que la rétention meta OPS : sans visite, le fichier peut rester sur disque au-delà de 24 h.

### P7 — Les gestes explicites restent immédiats

| Geste | Clair retenu |
|---|---|
| Succès `done` | Supprimé (comportement actuel après `SharedFile`) |
| Annuler | Supprimé tout de suite |
| Purge globale (non-`done`) | Supprimé tout de suite |
| Échec | Conservé jusqu’à `retain_until`, puis lazy |
| Horloge dépassée pendant un `running` | Le job en cours n’est pas coupé ; à l’échec suivant, plus de rechiffrement, suppression lazy |

### P8 — Quota et disque

Le clair temporaire **ne compte pas** dans le quota (quota = fichier chiffré final). Le préflight disque du chiffrement s’applique à chaque essai. Un clair retenu occupe de l’espace disque au plus le temps de la fenêtre, puis jusqu’à la purge lazy.

### P9 — Propriétaire seul

Même auth et CSRF que les routes encrypt existantes. Un clair absent, un `taskId` inconnu, un statut autre que `failed`, ou une fenêtre échue : pas de rechiffrement (et purge lazy si l’échéance est passée).

---

## 3. Périmètre

| Inclus | Exclu |
|---|---|
| Rétention du clair 24 h après `failed` | Garder le clair après Annuler ou purge globale |
| Bouton **Réessayer** sur l’échec (pas Reprendre) | Réupload automatique |
| Reprise `running` sur la progression chiffrement | Nouvelle modale Famille A |
| Détacher le clair de la purge chunk | Cron, systemd timer, Messenger obligatoire |
| Relance du même job depuis le clair | Reprise d’un `.dat` partiel |
| Horloge `retain_until` fixe | Prolonger les 24 h à chaque échec |
| Tests contrat liste + retry + purge lazy | Changer l’algo CVF2 |

Hors échec d’**upload** (chunks incomplets) : aucun clair fiable, aucun `file_encrypt` (inchangé, EPIC-ENC / EPIC-OPS US-17).

---

## 4. Conception cible

### 4.1 Chaîne

```
finalize OK → clair .part sur le serveur
    → file_encrypt running
         → done     : SharedFile, suppression du clair
         → cancelled : suppression clair + chiffré partiel
         → failed   : suppression chiffré partiel uniquement
                      clair retenu, retain_until = finished_at + 86400
                      ligne Historique + bouton Réessayer
    → Réessayer (si now <= retain_until et clair présent)
         → même taskId repasse running, encrypt_state réinitialisé
         → nouvel essai depuis le clair
    → activité owner après retain_until et statut failed
         → unlink clair + meta (lazy)
```

### 4.2 Contrat tâche (complément)

Champs ajoutés au payload public quand ils s’appliquent :

```json
{
  "taskId": "job-meta-id",
  "type": "file_encrypt",
  "status": "failed",
  "retrySupported": true,
  "retainUntil": 0
}
```

`retrySupported` est vrai seulement si statut `failed`, clair présent, et instant courant dans la fenêtre. Le client n’invente pas l’échéance.

### 4.3 API

- Reprise ticks : routes tick existantes, inchangées pour `running`.
- Relance : `POST` CSRF dédié, owner du job, statut `failed`, clair encore là, fenêtre ouverte. Réponse : tâche `running` (contrat centre).
- Liste : `GET /files/operations` expose `retrySupported` / `retainUntil` et déclenche la purge lazy owner (déjà le point d’entrée opportuniste).

### 4.4 Centre

| Statut | Section | Action |
|---|---|---|
| `running` | En cours | **Reprendre** → progression Chiffrement |
| `failed` + `retrySupported` | Historique | **Réessayer** — pas Reprendre, pas Voir vers l’upload |
| `failed` sans clair ou fenêtre close | Historique | Aucune relance ; la ligne disparaît avec la rétention meta |
| `cancelled` / `done` | Historique | Pas de rechiffrement |

Libellés i18n (5 locales, comme le centre) : bouton **Réessayer** distinct de **Reprendre**, et un message court si la relance est refusée parce que le délai est passé.

### 4.5 Suppression lazy

Déclencheurs suffisants : `listForOwner`, tick encrypt, création de job, POST de relance.

À l’échéance, pour un job `failed` avec clair retenu : `unlink` du clair, de la meta, du flag d’annulation. Ne pas supprimer un clair dont le job est `running`, même si `retain_until` est dépassé.

Aucun cron n’est ajouté. La commande CLI de maintenance existante peut rester optionnelle ; elle n’est pas le mécanisme produit.

---

## 5. Stories

### US-01 — Reprendre un chiffrement en cours

**En tant que** propriétaire, **je veux** rouvrir un chiffrement `running` depuis le centre **afin de** voir sa progression sans renvoyer le fichier.

Critères :

- [x] **Reprendre** sur `file_encrypt` / `running` affiche la phase Chiffrement (octets, barre, ETA `TransferEta`).
- [x] Le sélecteur de fichier et la file d’envoi ne sont pas proposés comme étape de cette reprise.
- [x] Les ticks reprennent sur le `taskId` et le `part_path` déjà connus du job.
- [x] Réduire / Annuler de cette phase restent ceux d’EPIC-OPS et d’EPIC-ENC (Annuler efface le clair).

### US-02 — Conserver le clair 24 h après un échec

**En tant que** propriétaire, **je veux** que le fichier déjà reçu survive à un échec de chiffrement **afin de** ne pas le réuploader.

Critères :

- [x] `failed` ne supprime pas le clair.
- [x] Le chiffré partiel et son index sont supprimés à l’échec.
- [x] `retain_until` = premier `finished_at` d’échec + 86400 s, et ne bouge pas si un essai suivant échoue encore.
- [x] La purge des sessions `chunk_upload` ne supprime pas ce clair.
- [x] Aucun `SharedFile` n’est créé.
- [x] Le quota ne compte pas ce clair.

### US-03 — Réessayer depuis le centre

**En tant que** propriétaire, **je veux** un bouton **Réessayer** sur l’échec **afin de** relancer le chiffrement du fichier déjà sur le serveur.

Critères :

- [x] La ligne Historique `failed` avec `retrySupported` affiche **Réessayer**. Elle n’affiche pas **Reprendre**, ni un Voir qui ouvre le formulaire d’upload.
- [x] Le POST relance le même `taskId` en `running`, repart du clair, réinitialise l’état de chiffrement.
- [x] La ligne quitte l’Historique et réapparaît dans En cours, avec la progression d’US-01.
- [x] Succès : `SharedFile` créé, clair supprimé, ligne `done`.
- [x] Nouvel échec : clair encore là jusqu’au `retain_until` d’origine ; le bouton reste tant que la fenêtre et le fichier sont valides.
- [x] Refus si autre propriétaire, CSRF invalide, statut ≠ `failed`, clair absent, ou fenêtre échue.
- [x] Libellés présents dans les locales du centre.

### US-04 — Suppression lazy du clair expiré

**En tant que** système, **je veux** effacer le clair après 24 h sans cron **afin de** ne pas garder indéfiniment un fichier qui ne sera plus chiffré.

Critères :

- [x] Aucune planification (cron, timer) n’est introduite pour cette rétention.
- [x] `app:operations:purge-expired` n’est pas requis pour que l’UI et le disque finissent par lâcher le clair.
- [x] Sur une activité owner listée au §4.5, un `failed` avec `now > retain_until` perd son clair et sa meta.
- [x] Un job `running` n’est pas détruit parce que l’horloge est dépassée ; l’essai en cours va à son terme.
- [x] Après échéance, `retrySupported` est faux ; un POST de relance ne recrée pas le fichier et déclenche la purge si elle ne l’a pas déjà fait.
- [x] Sans nouvelle visite du propriétaire, le fichier peut rester au-delà de 24 h : compromis assumé, identique à la rétention meta OPS.

### US-05 — Annuler et tout supprimer restent immédiats

**En tant que** propriétaire, **je veux** qu’un abandon volontaire efface le fichier tout de suite **afin de** ne pas le laisser 24 h alors que je l’ai refusé.

Critères :

- [x] Annuler un `file_encrypt` (`running` ou relance) supprime clair et chiffré partiel, statut `cancelled`, pas de bouton Réessayer.
- [x] `POST /files/operations/purge` supprime les clairs retenus des jobs non-`done` de l’owner.
- [x] Un `done` ne propose pas Réessayer et n’a plus de clair.

---

## 6. Validation prévue

| Scénario | Attendu |
|---|---|
| Reprendre `running` | Progression chiffrement, pas le sélecteur |
| Échec disque / quota / stockage | Clair présent, `retrySupported`, pas de `SharedFile` |
| Réessayer puis succès | Listing du fichier, clair absent |
| Réessayer après `retain_until` | Refus, clair absent après l’activité |
| Annuler / purge globale | Clair absent immédiatement |
| Purge chunk 24 h après le début d’envoi | Clair d’un encrypt `failed` encore là |
| Aucun processus cron ajouté | Revue diff déploiement |

---

## 7. Hors scope

- Reprendre un upload de chunks incomplets.
- Conserver un `.dat` partiel pour continuer au dernier segment.
- Allonger la fenêtre à chaque échec.
- Téléchargement du clair retenu.
- Cron de balayage multi-owners.
