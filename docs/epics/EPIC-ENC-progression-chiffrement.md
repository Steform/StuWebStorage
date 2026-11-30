# EPIC ENC — Chiffrement progressif, tâches fond & fiabilité gros volumes

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-ENC |
| Statut | **Implémenté** — job tick, centre via **`file_encrypt`** (4b) |
| Auteur | Stephane H. |
| Date | 2026-11-09 (révision E6 : 2026-11-27) |
| Projet | StuWebStorage (Symfony 8.1 / PHP 8.4 / JS vanilla) |
| Règle associée | `.cursor/rules/crypto-progress-eta.mdc` |
| Lié à | `EPIC-OPS` (UI centre), `EPIC-ETA` (`transfer-eta.js`) |
| Référence 4b | `operation-center-audit/E5-livrable-E5.5-integration-file-encrypt.md` |
| UI centre | **EPIC-OPS** (`US-17`, `US-14`, `US-16`) — source d’autorité affichage des moteurs. Surface « un geste = une ligne » : [EPIC-UP-BATCH](./EPIC-UP-BATCH-envoi-groupe.md) (**proposé**), contrat [`docs/upload/`](../upload/README.md). |

---

## 0. Rôle dans la chaîne 4b

| Phase | Type centre | Epic propriétaire comportement |
|---|---|---|
| Envoi octets | `chunk_upload` | EPIC-OPS §8.1 + EPIC-UP-* (transport) |
| Finalize | Snapshot upload `done` | EPIC-OPS / orchestration (E5.6) |
| Chiffrement ticks | `file_encrypt` | **Cet EPIC** (job, tick, cancel, SharedFile) |
| Liste / historique | Les deux types possibles | EPIC-OPS §4.2, dedup A1 |

**Hors périmètre ENC** : téléchargement listing (`EPIC-DL100`, launcher natif) ; modal OPS download (**US-07 annulée**).

---

## 1. Contexte et problématique

### 1.1 Flux actuel (livré)

1. Chunks → `.part` clair (`chunk_upload` visible au centre OPS).
2. `finalize` → snapshot terminal upload + orchestration job chiffrement.
3. Job **`file_encrypt`** (type disque `file_encrypt` ; lecture legacy `upload_encrypt`) → ticks progression.
4. `done` → `SharedFile` + cleanup `.part`.

### 1.2 Problèmes initialement adressés

Progression, ETA, dismiss OPS, centre nav, cancel + cleanup, quota/disque — **livrés** dans le cadre ENC + refonte OPS E5.

---

## 2. Vision

> Le chiffrement post-finalize est une **tâche serveur** suivie dans le **Centre des opérations** sous le type **`file_encrypt`**, distinct de l’envoi **`chunk_upload`**, avec annulation, ticks, ETA `TransferEta`, et résilience onglet fermé (job serveur continue).

**Centre d’autorité UI** : **EPIC-OPS** (US-06 / US-08 ENC marquées supersédées par OPS).

---

## 3. Périmètre

| Inclus | Exclu |
|---|---|
| Libellé Chiffrement | Changer algo CVF2 |
| Progression + ETA encrypt | ETA download natif |
| Jobs serveur + tick HTTP | Messenger obligatoire |
| Type centre `file_encrypt` | Refonte UI hors OPS |
| Annulation + cleanup | |
| Quota / disque preflight | |
| Tests fiabilité / smokes (échelle documentée) | |

---

## 4. Stories — état

US-01 à US-05, US-07, US-09 à US-11 : **livrées** côté comportement cible (dismiss via OPS P2, pas ENC-specific center).

### US-06 / US-08 — Centre / taskId

**Supersédées par EPIC-OPS** — implémentation = `files-operations-center.js` + `GET /files/operations`.

---

## 5. Conception technique (alignée code livré)

### Chaîne 4b

```
chunk_upload (session upload_id)
    → finalize OK
    → snapshot chunk terminal (done)
    → create file_encrypt job (encrypt_task_id)
    → encrypt loop (segments) + progress + cancel
    → done → SharedFile + abortSession chunk meta active
       | failed / cancelled → cleanup selon règles job
```

**Si upload `failed` / `cancelled` avant finalize** : **aucun** `file_encrypt` (critère global V6).

### Contrat tâche centre (encrypt)

```json
{
  "taskId": "job-meta-id",
  "type": "file_encrypt",
  "status": "running|done|failed|cancelled",
  "label": "film.mkv",
  "doneBytes": 0,
  "totalBytes": 0,
  "modalKey": "files_upload",
  "payload": { "uploadId": "…", "encryptTaskId": "…" },
  "finishedAt": null
}
```

**Legacy** : lectures `type: upload_encrypt` encore possibles sur vieilles metas ; écriture disque actuelle **`file_encrypt`** (E5.5).

### Persistances

| Phase | Magasin |
|---|---|
| Envoi | `var/chunk_upload/{owner}/` |
| Snapshot upload terminal | `var/ops/chunk_upload/{owner}/` |
| Chiffrement | `var/tasks/{owner}/*.json` |

### API

- Liste : `GET /files/operations` (fusion OPS).
- Tick / cancel : routes encrypt existantes (CSRF).
- Ack notified : `POST /files/operations/ack` — appel **client** réservé à `file_encrypt` après toast (L1, EPIC-OPS §5.2).

### Point d’accroche crypto

`encryptPlainFileToV2Storage(…, ?callable $onProgress, ?callable $shouldCancel)` — inchangé conceptuellement.

---

## 6. Parcours UX (référence)

1. Envoi visible comme **`chunk_upload`** (barre octets si connus).
2. Finalize → ligne historique upload + démarrage **`file_encrypt`** (En cours).
3. ✕ pendant encrypt → mini-dialogue OPS ; Reduce continue ticks dans l’onglet.
4. Centre : deux lignes possibles selon timing ; pas de fusion obligatoire (A2 hors scope).
5. Retour onglet : réhydratation `GET /files/operations` ; toast encrypt terminal ; ack serveur **encrypt-only**.
6. +24 h : meta encrypt disparaît de la liste ; fichier reste stocké.

---

## 7. Plan de validation

| Scénario | Preuve |
|---|---|
| Progression encrypt ticks | Contrats + tests unit job |
| Cancel mid-encrypt | Cleanup, pas SharedFile |
| Upload cancel avant encrypt | Pas de job encrypt |
| TTL meta | `OpsExpiredPurgeTest` |
| Centre types | `OperationsCenterFileEncryptContractTest` |

---

## 8. Ordre d’implémentation (réalisé)

Labels → ticks → ETA → dismiss OPS → centre OPS (E2–E3) → **4b** `file_encrypt` disque (E5.5) → finalize (E5.6) → frontend (E5.7) → cancel chunk (E5.8).

---

## 9. Hors scope

- Modifier crypto au repos.
- ETA download navigateur.
- Téléchargement dans modal OPS (voir EPIC-OPS US-16).
- Conserver le clair après un échec et le relancer sans réupload : **EPIC-ENC-RETRY** (implémenté). Le bouton de la ligne en échec est **Réessayer**.