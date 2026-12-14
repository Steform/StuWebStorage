# Suivi des corrections — audit sécurité

| Champ | Valeur |
|---|---|
| Date | 2026-12-09 |
| Source | Audit du dépôt, puis relecture du code au 2026-12-09 |
| Note d'audit | 49/100. Appréciation de cet audit, pas une certification et pas un score de test d'intrusion. |
| Avancement | 11 traités sur 11 pour l’audit initial. Les points 10 et 11 sont retirés. Les points 12, 13 et **14** sont codés (ZK01, purge legacy, retrait CVF2/v1). Sur la prod, le `--execute` de la purge reste à lancer manuellement. Les restes ouverts sont dans [Trous connus](#trous-connus). |

Le chiffrement actuel protège le disque **sans** la clé. Il ne protège pas les fichiers contre l'administrateur ni contre un serveur compromis : le processus PHP détient `APP_FILE_ENCRYPTION_KEY`. Il n'y a ni RSA, ni ECDSA, ni X25519 dans le code applicatif. Aucune migration de courbe P-256 vers P-384 n'est à prévoir. Les nouveaux fichiers sont en AES-256-GCM. Les CVF2 déjà écrits avec la clé de 32 octets restent lisibles, et ils restent sans tag.

Deux objectifs distincts :

| Objectif | Ce qu'il faut |
|---|---|
| Vol du disque seul | Chiffrement serveur correct (clé longue, AES-GCM, fichiers temporaires hors du clair) |
| Hébergeur ou serveur compromis | Chiffrement côté client (points 12 et 13). |
| Fichier chiffré modifié | AES-256-GCM, un tag par segment |
| JavaScript servi par un serveur compromis | Intégrité du code livré, dans l’étude du point 12 |

---

## Traités

### 1. Contournement du second facteur par Remember Me

**Fait.** [EPIC-SEC-MFA](epics/EPIC-SEC-MFA-REMEMBER-ME.md), stories 001 à 006.

Le cookie `REMEMBERME` n'est plus émis sur la réponse du mot de passe tant que `auth.totp_pending_user_id` correspond à l'utilisateur. Il est créé après un code e-mail accepté si la case était cochée. Les routes protégées restent fermées pendant l'attente. L'appareil de confiance et le compte sans MFA reçoivent toujours le cookie au mot de passe.

### 3. Journaux de debug sensibles

**Fait.** 2026-12-09. `DownloadDeliveryController` n'écrit plus le journal d'agent. `UploadEncryptJobService::purgeExpiredForOwner()` non plus : plus d'écriture vers `.cursor/debug-0d4a6f.log` ni `var/log/debug-0d4a6f.log`. Les journaux déjà produits ont été supprimés. Le test `testPurgeSourceHasNoAdHocDebugTelemetry` interdit le retour de ces marqueurs.

### 4. Sessions après changement de mot de passe

**Fait.** [EPIC-SEC-SESSION](epics/EPIC-SEC-SESSION-PASSWORD.md), stories 001 à 005.

`SessionVersionSubscriber` ne prend plus la version courante quand `auth.session_version` est absent : la session est coupée. Le cookie Remember Me est un jeton en base. Depuis le 2026-12-10, ce cookie seul ne réauthentifie pas : le navigateur d’origine garde un secret dans `localStorage` et le renvoie dans `X-Remember-Proof`. Une copie du cookie, sans ce secret, ne ouvre pas de session.

---

## Urgent

### 2. Valider `APP_FILE_ENCRYPTION_KEY`

**Fait.** 2026-12-09. `FileEncryptionKey::parse()` n'accepte qu'une clé de 32 octets : 64 caractères hexadécimaux, décodés, ou 32 octets bruts. Toute autre longueur lève `InvalidArgumentException`. OpenSSL ne peut plus garder silencieusement les 32 premiers octets.

La valeur précédente de la plateforme (40 caractères) est refusée. Les fichiers `.dat` chiffrés avec ses 32 premiers octets, et les instantanés de suppression signés avec la chaîne entière, ne se déchiffrent plus. C'est voulu : pas de mode hérité. Une nouvelle clé de 32 octets a été écrite dans `.env` local. La production doit recevoir sa propre clé. Depuis la racine du projet, cette commande l'écrit dans `.env` seulement si `APP_FILE_ENCRYPTION_KEY` est absente ou vide :

```bash
php -r '$p=".env"; $e=is_file($p)?file_get_contents($p):""; if(preg_match("/^APP_FILE_ENCRYPTION_KEY=\S+/m",$e)){fwrite(STDOUT,"APP_FILE_ENCRYPTION_KEY already set\n"); exit(0);} $k=bin2hex(random_bytes(32)); $e=preg_match("/^APP_FILE_ENCRYPTION_KEY=/m",$e)?preg_replace("/^APP_FILE_ENCRYPTION_KEY=.*$/m","APP_FILE_ENCRYPTION_KEY=$k",$e,1):rtrim($e)."\nAPP_FILE_ENCRYPTION_KEY=$k\n"; file_put_contents($p,$e); fwrite(STDOUT,"APP_FILE_ENCRYPTION_KEY written to .env\n");'
```

Le contrôle est dans le constructeur de `FileEncryptionService`, de `UserHardDeleteVaultService`, et au premier accès HTTP ou console via `FileEncryptionKeySubscriber`.

---

## Important

### 5. Passer le stockage de fichiers d'AES-256-CBC à AES-256-GCM

**Fait.** 2026-12-09. [EPIC-SEC-GCM](epics/EPIC-SEC-GCM-fichiers.md), stories [`001`](stories/STORY-SEC-GCM-001.md) à [`006`](stories/STORY-SEC-GCM-006.md).

Les nouveaux fichiers sont des CVF3 : en-tête de 32 octets, nonce de fichier, IV = nonce + index, AES-256-GCM, un tag de 16 octets par segment de 4 Mio. `FileEncryptionService` n'appelle plus `openssl_encrypt` avec `aes-256-cbc`. Un segment altéré lève `file.encryption.invalid_payload` et n'écrit pas le clair de ce segment. Le filet est `FileEncryptionV3SecurityTest`.

La lecture d'un CVF2 et d'un blob v1 produits avec la clé courante de 32 octets reste. Ces CVF2 n'ont toujours pas de tag : le CRC-32 et `content_sha256` ne sont pas un MAC. Cette epic ne les réécrit pas. Une clé de 40 caractères reste refusée. La purge d'un job `done` conserve le `.dat` et son `.cvf3idx`. `UserHardDeleteVaultService` reste hors de ce chantier.

### 6. Limiter le rejeu

**Fait.** 2026-12-09. [EPIC-SEC-REPLAY](epics/EPIC-SEC-REPLAY.md), stories [`001`](stories/STORY-SEC-REPLAY-001.md) à [`003`](stories/STORY-SEC-REPLAY-003.md). Un code de login, un jeton de réinitialisation, un jeton d’invitation et un code public déjà acceptés échouent au second envoi. Un code public neuf est un `password_hash` (`totp_code` en `VARCHAR(255)`) ; une ligne encore en clair reste comparable jusqu’à expiration. Le même grant `g` ne sert une seconde plage qu’avec le cookie `DLHOLD`. Les durées de ce grant sont le point 8.

Surfaces de rejeu refermées le 2026-12-10 :

- Cookie `REMEMBERME` : jeton persistant (`rememberme_token`, durée toujours `2592000` secondes) plus un secret qui ne quitte pas le navigateur d’origine (`localStorage`, en-tête `X-Remember-Proof`). La copie du cookie seule ne ouvre aucune page. Elle meurt aussi à la déconnexion, au changement de mot de passe et au `bumpSessionVersion()`.
- Jeton de téléchargement : la première requête pose `DLHOLD`. Toute requête suivante sans ce cookie est refusée (`grant_replay_rejected`), y compris dans la même seconde. Le navigateur qui a le cookie reprend les Range jusqu’au bail de 48 heures et au plafond de 17 jours.
- CVF2 déjà sur le disque (point 5, fait pour les nouveaux fichiers). Un segment CVF3 altéré est rejeté. Un CVF2 déjà écrit n'a pas de tag et n'est pas réécrit par cette epic.

Le cookie copié est couvert par le jeton persistant du 2026-12-10. L’epic MFA n’est pas réouverte.

### 7. Limiter les essais de connexion

**Fait.** 2026-12-09. [EPIC-SEC-LOGIN](epics/EPIC-SEC-LOGIN.md), stories [`001`](stories/STORY-SEC-LOGIN-001.md) à [`004`](stories/STORY-SEC-LOGIN-004.md). Quatre limiteurs `fixed_window`, 15 minutes : 5 essais par e-mail, 30 par IP, pour le mot de passe et pour le code de login. Le cinquième code faux consomme le défi. Le code public se ferme aussi au cinquième faux. `POST /login/check` et `POST /login/totp` refusés redirigent comme un échec ordinaire. L’environnement `test` porte ces quatre limites à 10000. `login_throttling` n’est pas ajouté. Le renvoi garde 60 secondes et 3 envois. Le mot de passe de partage reste à 3 échecs et 300 secondes.

Le firewall `main` reste sur `LoginFormAuthenticator`, sans `form_login`. La colonne `login_totp_challenge.failed_attempt_count` compte les codes faux. Une migration est à passer sur la base de l'application : `Version20261209210000` (largeur du code public) et `Version20261209220000` (compteur de codes faux). La base de test est déjà migrée.

### 8. Raccourcir les jetons de téléchargement

**Fait.** 2026-12-09. [EPIC-SEC-GRANT](epics/EPIC-SEC-GRANT.md), stories [`001`](stories/STORY-SEC-GRANT-001.md) à [`003`](stories/STORY-SEC-GRANT-003.md).

| Paramètre | Défaut | Rôle |
|---|---|---|
| `APP_DOWNLOAD_GRANT_SLIDE_SECONDS` | 172800 (48 heures) | Fenêtre d'inactivité du bail |
| `APP_DOWNLOAD_GRANT_HARD_CAP_SECONDS` | 1468800 (17 jours) | Durée absolue depuis l'émission |
| `APP_DOWNLOAD_ARCHIVE_TTL_SECONDS` | 172800 (48 heures) | Archive jamais téléchargée |
| `APP_DOWNLOAD_GRANT_TTL_SECONDS` | 172800 (48 heures) | Ticket public en attente du premier usage |

Le jeton reste un HMAC. Deux plages avec le même `g` passent seulement si la seconde envoie le cookie `DLHOLD`. Passé 48 heures sans requête, la réponse est `grant_idle_expired`. Passé 17 jours depuis l'émission, la réponse est `grant_hard_expired`. Un grant déjà signé avec l'ancien plafond de 90 jours reste accepté jusqu'à cette date. 17 jours couvrent 100 Gio à 100 Kio/s plus deux pauses de 48 heures.

### 9. Fichiers temporaires et sauvegardes

**Fait.** 2026-12-10. [EPIC-SEC-PLAIN](epics/EPIC-SEC-PLAIN.md), stories [`001`](stories/STORY-SEC-PLAIN-001.md) et [`002`](stories/STORY-SEC-PLAIN-002.md).

L’extraction ZIP et l’édition de texte écrivent le clair dans `var/plain`, créé en `0700`, puis le suppriment dans le `finally` de la requête. Pas de cron et pas de délai : le téléchargement lit le `.dat` chiffré. Un crash peut laisser un fichier, lisible seulement par l’utilisateur du processus. Le README dit de copier `var/shared` sans `.env`, sans `var/plain` et sans `var/tasks`. Le clair de 24 heures pour Réessayer reste dans `var/tasks`.

---

## Architecture

Les points 10 et 11 sont retirés. Une clé de fichier enveloppée par `APP_FILE_ENCRYPTION_KEY`, et une dérivation HKDF de cette clé, laissent le processus PHP capable de tout lire. Ce n’est pas l’objectif retenu. Le GCM déjà en place reste le chiffrement serveur des fichiers actuels.

### 12. Étudier le chiffrement côté client

**Fait.** 2026-12-10. [EPIC-SEC-CLIENT](epics/EPIC-SEC-CLIENT.md), [`ETUDE-SEC-CLIENT`](etudes/ETUDE-SEC-CLIENT.md).

Le point 13 s’ouvre. Au 2026-12-10, les rangs 1 à 3 et le refus de clair sont dans le code. Le coffre Argon2id, le fragment public, l’enveloppe X25519 et le déchiffrement du téléchargement dans le navigateur sont codés. L’extraction ZIP dans le navigateur ne l’est pas : le bouton serveur reste masqué pour `zk01`.

### 13. Concevoir l'architecture zero-knowledge

**Codé.** 2026-12-10. [EPIC-SEC-ZK](epics/EPIC-SEC-ZK.md), [`ARCH-SEC-ZK`](architecture/ARCH-SEC-ZK.md).

Le format est `ZK01`. Le coffre Argon2id (19 Mio, 2 itérations) reste dans la page : le serveur ne reçoit que le sel et l’enveloppe. Le lien public ajoute `#` et la clé au moment de la copie. Un autre compte reçoit une enveloppe X25519, supprimée avec le partage. Le téléchargement et l’aperçu (512 Mio, texte 20 Mio) déchiffrent dans le navigateur. Au-dessus de 512 Mio, l’enregistrement passe par le sélecteur de fichier du navigateur. L’extraction ZIP d’un `zk01` n’est pas faite dans le navigateur. La godview ne propose ni téléchargement ni aperçu du clair.

---

## Post-audit — prod

### 14. Retirer CVF2, v1 et les fichiers encore chiffrés ainsi

**Codé.** 2026-12-10. [EPIC-SEC-LEGACY-CIPHER](epics/EPIC-SEC-LEGACY-CIPHER.md), stories [`001`](stories/STORY-SEC-LEGACY-001.md) à [`004`](stories/STORY-SEC-LEGACY-004.md). PHPUnit filet CVF3 + `testExpiredDonePurgeRemovesMetaButKeepsCipher` verts.

Objectif : après déploiement, **plus aucune** lecture `aes-256-cbc` sur `var/shared`, et **plus aucun** fichier CVF2 ni blob v1 sur disque. Les CVF3 (chiffrement serveur actuel) et les ZK01 (client) restent. La perte des anciens fichiers est **acceptée** sur la prod.

| Étape | Action |
|---|---|
| 1 | Déployer la commande `app:files:purge-legacy-cipher` (story 001–002). |
| 2 | `php bin/console app:files:purge-legacy-cipher --dry-run` et relire le compteur. |
| 3 | `php bin/console app:files:purge-legacy-cipher --execute` sur la prod. |
| 4 | Déployer le retrait du code legacy (story 003) dans le même release ou juste après, sans laisser d’interlude où de nouveaux CVF2 seraient encore lisibles. |

Hors périmètre : conversion automatique vers CVF3 ou ZK01 ; fichiers déjà illisibles avec la clé actuelle (pas de magic legacy).

---

## Ordre proposé

1. Retirer le journal restant du point 3. **Fait** le 2026-12-09.
2. Format GCM et lecture des fichiers déjà écrits avec la clé de 32 octets (point 5). **Fait** le 2026-12-09. Les fichiers écrits avec l'ancienne clé tronquée ne sont pas relus.
3. Durée des jetons (point 8, [EPIC-SEC-GRANT](epics/EPIC-SEC-GRANT.md)). **Fait** le 2026-12-09.
4. Clair temporaire et périmètre des sauvegardes (point 9, [EPIC-SEC-PLAIN](epics/EPIC-SEC-PLAIN.md)). **Fait** le 2026-12-10.
5. Étude du chiffrement côté client (point 12, [EPIC-SEC-CLIENT](epics/EPIC-SEC-CLIENT.md)). **Fait** le 2026-12-10. Le point 13 s’ouvre.
6. Conception zero-knowledge (point 13, [EPIC-SEC-ZK](epics/EPIC-SEC-ZK.md)). **Codée** le 2026-12-10, sauf l’extraction ZIP dans le navigateur.
7. Purge CVF2 / v1 en prod (point 14, [EPIC-SEC-LEGACY-CIPHER](epics/EPIC-SEC-LEGACY-CIPHER.md)). **Codée** le 2026-12-10. Lancer `--dry-run` puis `--execute` sur la prod avant ou avec le déploiement.

Un second audit, fait par quelqu'un qui n'a pas écrit ces correctifs, peut suivre. Les points 2, 5, 6, 7, 8 et 9 sont faits.

---

## Trous connus

Relevé le 2026-12-10. Ces points ne cassent pas les fichiers déjà en CVF3. Ils restent ouverts après le code des points 12, 13 et 14.

### Aperçu `zk01` hors du menu propriétaire

**Fait.** 2026-12-10. Ligne, grille, mobile et menu « partagé avec moi » utilisent `data-zk-preview` : le navigateur déchiffre. Plus de `files_preview` sur un `zk01`. La godview n’ouvre pas l’aperçu. `media-preview.js` ignore un déclencheur coffre.

### ZIP d’une sélection qui contient un `zk01`

**Fait.** 2026-12-10. Une sélection mixte ou `zk01` renvoie `archiveStatus=client_zip` ; le navigateur déchiffre et assemble un ZIP (store, plafond 512 Mio). Plus de 409 sur tout le lot. L’extraction ZIP d’un seul `zk01` reste hors navigateur : bouton masqué, `files_extract_zip` en 409.

### Édition de texte d’un `zk01`

**Fait.** 2026-12-10. Le bouton « modifier » est visible hors godview. Chargement et enregistrement déchiffrent / rechiffrent dans le navigateur avec la même clé de fichier (`POST /files/{id}/zk-content`). Le serveur ne reçoit pas le clair.

### Message d’envoi coffre fermé

**Fait.** 2026-12-10. Clé `zk.vault_locked` dans les `messages.*.yaml` ; message d’envoi via `data-msg-vault-locked` sur la modale d’upload. Le bouton « Plus tard » ferme la modale et laisse l’espace fichiers utilisable pour le reste.

### Coffre redemandé à chaque page

**Fait.** 2026-12-14. [EPIC-SEC-VAULT-KEEP](epics/EPIC-SEC-VAULT-KEEP.md), stories [`001`](stories/STORY-SEC-VAULT-KEEP-001.md) à [`003`](stories/STORY-SEC-VAULT-KEEP-003.md).

La case **Retenir sur cet appareil** garde la clé ouverte dans ce navigateur. Le secret tapé n’est pas stocké. Sans la case, chaque chargement redemande le secret. La déconnexion, via `RMCLEAR`, retire les clés `zk-vault-keep`. Rouvrir le navigateur sans se déconnecter les laisse.

### Modale coffre trop technique

**Ouvert.** 2026-12-14. [EPIC-SEC-VAULT-UX](epics/EPIC-SEC-VAULT-UX.md), stories [`001`](stories/STORY-SEC-VAULT-UX-001.md) à [`004`](stories/STORY-SEC-VAULT-UX-004.md).

La modale demande de comparer l’empreinte des scripts avant le secret. Le public doit seulement choisir un secret (12 caractères, retapé) puis ranger la clé de secours. L’empreinte passe dans une seconde fenêtre, ouverte par un lien. Ce trou passe à **Fait** avec le code de l’épic, pas avec ce lien.

### Empreinte des scripts calculée par l’instance

**Fait.** 2026-12-10. [EPIC-SEC-SCRIPT](epics/EPIC-SEC-SCRIPT.md), stories [001](stories/STORY-SEC-SCRIPT-001.md) à [004](stories/STORY-SEC-SCRIPT-004.md).

L’onglet affiche le SHA-256 des octets reçus de `hash-wasm`, `zk01.js` et `zk-vault.js`. `GET /account/zk-vault` ne renvoie pas cette empreinte. La référence est la ligne `zk-scripts` imprimée par `php bin/console app:release:zk-script-fingerprint` sur le tag, collée dans la release, lue hors du site. Le secret, le code de récupération et le bouton restent bloqués sans cette empreinte affichée et sans la case. Fermer la modale décoche. Le filet S1–S4 est `tests/Unit/Security/ZkVaultScriptFingerprintFiletTest.php`. Une personne qui coche sans lire la forge reste hors de ce contrôle.

### Rejeu encore accepté

**Fait.** 2026-12-10. Le cookie `REMEMBERME` seul ne réauthentifie pas : il faut le secret resté dans le navigateur d’origine. Le grant `g` ne rejoue pas sans le cookie `DLHOLD` dès la requête suivante. Les durées 30 jours, 48 heures et 17 jours ne changent pas.

### Purge legacy incomplète sur certains fichiers

**Fait.** 2026-12-10. [EPIC-SEC-PURGE-REST](epics/EPIC-SEC-PURGE-REST.md), stories [`001`](stories/STORY-SEC-PURGE-001.md) à [`003`](stories/STORY-SEC-PURGE-003.md).

`app:files:purge-legacy-cipher --execute` retire les ancêtres : CVF2, v1 base64 de toute taille, blob illisible, ligne dont le `.dat` manque. CVF3 et ZK01 restent. Le `--dry-run` liste les ids avant suppression. Le README, section « Legacy storage purge », donne les deux commandes. La purge OPS d’un job `done` n’efface toujours pas le `.dat` vivant.
