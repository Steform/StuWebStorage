# Index des Epics — StuWebStorage

Documentation fonctionnelle officielle du dépôt. Les **User Stories** vivent dans les fichiers Epic (`US-xx`), sauf **SEC-MFA**, **SEC-SESSION**, **SEC-GCM**, **SEC-REPLAY**, **SEC-LOGIN**, **SEC-GRANT**, **SEC-PLAIN**, **SEC-CLIENT**, **SEC-ZK**, **SEC-LEGACY-CIPHER**, **SEC-SCRIPT**, **SEC-PURGE-REST**, **SEC-VAULT-UX** et **SEC-VAULT-KEEP** dont les stories sont dans [`docs/stories/`](../stories/).

Référence technique d’audit (mission Centre des opérations, livrables E0–E6) : [`operation-center-audit/`](../../operation-center-audit/).

## Epics par domaine

| Epic | Fichier | Rôle |
|------|---------|------|
| **OPS** | [EPIC-OPS-centre-operations.md](./EPIC-OPS-centre-operations.md) | Centre nav, Famille B, 4b, active/historique, hors download listing, **header mobile collapse** |
| **OPS-LIVE** | [EPIC-OPS-LIVE-centre-multi-operations.md](./EPIC-OPS-LIVE-centre-multi-operations.md) | Ouvrir le bon lot (`manifestViewEntries`), barres + poll centre ouvert, plafond `APP_UPLOAD_MAX_CONCURRENT_BATCHES` (déf. 5) |
| **OPS-PURGE** | [EPIC-OPS-purge-all.md](./EPIC-OPS-purge-all.md) | Tout arrêter / supprimer (non-`done`) |
| **ENC** | [EPIC-ENC-progression-chiffrement.md](./EPIC-ENC-progression-chiffrement.md) | Job `file_encrypt`, ticks, chaîne après finalize |
| **ENC-RETRY** | [EPIC-ENC-RETRY-reprise-chiffrement.md](./EPIC-ENC-RETRY-reprise-chiffrement.md) | Échec chiffrement : clair gardé 24 h, bouton Réessayer (pas Reprendre), purge lazy sans cron |
| **ETA** | [EPIC-ETA-temps-restant-transfert.md](./EPIC-ETA-temps-restant-transfert.md) | `transfer-eta.js` |
| **DL100** | [EPIC-DL100-telechargement-100go.md](./EPIC-DL100-telechargement-100go.md) | Téléchargement natif / chantier gros volumes (**hors** centre OPS) — livré, voir bilan |
| **DL100 (bilan)** | [EPIC-DL100-bilan.md](./EPIC-DL100-bilan.md) | Suivi du chantier DL-100 |
| **DL110** | [EPIC-DL110-moteur-unique-100go.md](./EPIC-DL110-moteur-unique-100go.md) | **Proposé.** Suite : un moteur `RangeStreamResponder`, index CVF2 obligatoire jusqu’à 100 Gio, bail de grant, ZIP public virtuel (US-01 … US-06) |
| **UP-504** | [EPIC-UP-504-chunks-gateway.md](./EPIC-UP-504-chunks-gateway.md) | Passerelle chunks |
| **UP-504b** | [EPIC-UP-504b-fallback-restart.md](./EPIC-UP-504b-fallback-restart.md) | Reprise upload |
| **UP-BATCH** | [EPIC-UP-BATCH-envoi-groupe.md](./EPIC-UP-BATCH-envoi-groupe.md) | **Livré.** US-01 à US-10. Un geste Envoyer / drop = une opération `upload_batch`. Contrat : [`docs/upload/`](../upload/README.md) |
| **DB-LONGOPS** | [EPIC-DB-LONGOPS-mysql-gone-away.md](./EPIC-DB-LONGOPS-mysql-gone-away.md) | Connexion MySQL longues opérations |
| **PERM** | [EPIC-PERM-droits-runtime.md](./EPIC-PERM-droits-runtime.md) | Droits `var/` runtime |
| **TXT-CREATE** | [EPIC-TXT-CREATE-nouveau-fichier-texte.md](./EPIC-TXT-CREATE-nouveau-fichier-texte.md) | **Proposé.** Menu Action → modale nom → fichier `.txt` vide chiffré (Famille A) |
| **HTTP-ERR** | [EPIC-HTTP-ERR-pages-erreur.md](./EPIC-HTTP-ERR-pages-erreur.md) | **Proposé.** Pages d’erreur HTTP centralisées : message public sans détail technique, diagnostic complet `ROLE_ADMIN`, secrets masqués (US-01 … US-07) |
| **SEC-MFA** | [EPIC-SEC-MFA-REMEMBER-ME.md](./EPIC-SEC-MFA-REMEMBER-ME.md) | **Implémenté.** Le cookie Remember Me n’est émis qu’après le code e-mail. Stories : [`STORY-SEC-MFA-001`](../stories/STORY-SEC-MFA-001.md) … [`006`](../stories/STORY-SEC-MFA-006.md) |
| **SEC-SESSION** | [EPIC-SEC-SESSION-PASSWORD.md](./EPIC-SEC-SESSION-PASSWORD.md) | **Implémenté.** Après un changement ou une réinitialisation de mot de passe, sessions et cookies remember-me antérieurs sont révoqués. Stories : [`STORY-SEC-SESSION-001`](../stories/STORY-SEC-SESSION-001.md) … [`005`](../stories/STORY-SEC-SESSION-005.md) |
| **SEC-GCM** | [EPIC-SEC-GCM-fichiers.md](./EPIC-SEC-GCM-fichiers.md) | **Implémenté.** Nouveaux fichiers en AES-256-GCM (CVF3, un tag par segment). Lecture CVF2 et v1 conservée jusqu’à [SEC-LEGACY-CIPHER](./EPIC-SEC-LEGACY-CIPHER.md). Stories : [`STORY-SEC-GCM-001`](../stories/STORY-SEC-GCM-001.md) … [`006`](../stories/STORY-SEC-GCM-006.md) |
| **SEC-REPLAY** | [EPIC-SEC-REPLAY.md](./EPIC-SEC-REPLAY.md) | **Implémenté.** Un secret déjà consommé ne se rejoue pas. Depuis le 2026-12-10, `REMEMBERME` seul ne se rejoue pas, et le grant `g` exige `DLHOLD` dès la requête suivante. Stories : [`STORY-SEC-REPLAY-001`](../stories/STORY-SEC-REPLAY-001.md) … [`003`](../stories/STORY-SEC-REPLAY-003.md) |
| **SEC-LOGIN** | [EPIC-SEC-LOGIN.md](./EPIC-SEC-LOGIN.md) | **Implémenté.** Plafond des essais de mot de passe, de code de login et de code public. Stories : [`STORY-SEC-LOGIN-001`](../stories/STORY-SEC-LOGIN-001.md) … [`004`](../stories/STORY-SEC-LOGIN-004.md) |
| **SEC-GRANT** | [EPIC-SEC-GRANT.md](./EPIC-SEC-GRANT.md) | **Implémenté.** Bail 48 heures, plafond 17 jours, archive et ticket public alignés. Depuis le 2026-12-10, la requête suivante exige `DLHOLD`. Stories : [`STORY-SEC-GRANT-001`](../stories/STORY-SEC-GRANT-001.md) … [`003`](../stories/STORY-SEC-GRANT-003.md) |
| **SEC-PLAIN** | [EPIC-SEC-PLAIN.md](./EPIC-SEC-PLAIN.md) | **Implémenté.** Clair d’extraction et d’édition sous `var/plain` en `0700`, effacé dans la requête. Pas de cron. Stories : [`STORY-SEC-PLAIN-001`](../stories/STORY-SEC-PLAIN-001.md) et [`002`](../stories/STORY-SEC-PLAIN-002.md) |
| **SEC-CLIENT** | [EPIC-SEC-CLIENT.md](./EPIC-SEC-CLIENT.md) | **Implémenté.** Étude et contrat de code (rang 1–3 + ZK). [`ETUDE-SEC-CLIENT`](../etudes/ETUDE-SEC-CLIENT.md). Stories : [`STORY-SEC-CLIENT-001`](../stories/STORY-SEC-CLIENT-001.md) … [`003`](../stories/STORY-SEC-CLIENT-003.md) |
| **SEC-ZK** | [EPIC-SEC-ZK.md](./EPIC-SEC-ZK.md) | **Implémenté.** ZK01, coffre Argon2id, partage X25519, déchiffrement navigateur. [`ARCH-SEC-ZK`](../architecture/ARCH-SEC-ZK.md). Stories : [`STORY-SEC-ZK-001`](../stories/STORY-SEC-ZK-001.md) … [`004`](../stories/STORY-SEC-ZK-004.md) |
| **SEC-LEGACY-CIPHER** | [EPIC-SEC-LEGACY-CIPHER.md](./EPIC-SEC-LEGACY-CIPHER.md) | **Proposé.** Purge prod des CVF2 / v1 et retrait du code CBC hérité. Stories : [`STORY-SEC-LEGACY-001`](../stories/STORY-SEC-LEGACY-001.md) … [`004`](../stories/STORY-SEC-LEGACY-004.md) |
| **SEC-SCRIPT** | [EPIC-SEC-SCRIPT.md](./EPIC-SEC-SCRIPT.md) | **Implémenté.** L’empreinte des scripts du coffre est celle des octets reçus, comparée à la release lue hors de l’instance. Stories : [`STORY-SEC-SCRIPT-001`](../stories/STORY-SEC-SCRIPT-001.md) … [`004`](../stories/STORY-SEC-SCRIPT-004.md) |
| **SEC-PURGE-REST** | [EPIC-SEC-PURGE-REST.md](./EPIC-SEC-PURGE-REST.md) | **Implémenté.** La purge retire le v1 de toute taille, CVF2, les blobs illisibles et les lignes dont le `.dat` manque. CVF3 et ZK01 restent. Stories : [`STORY-SEC-PURGE-001`](../stories/STORY-SEC-PURGE-001.md) … [`003`](../stories/STORY-SEC-PURGE-003.md) |
| **SEC-VAULT-UX** | [EPIC-SEC-VAULT-UX.md](./EPIC-SEC-VAULT-UX.md) | **Proposé.** Modale coffre : choisir un secret, ranger la clé de secours. L’empreinte des scripts est une seconde fenêtre, non obligatoire. Stories : [`STORY-SEC-VAULT-UX-001`](../stories/STORY-SEC-VAULT-UX-001.md) … [`004`](../stories/STORY-SEC-VAULT-UX-004.md) |
| **SEC-VAULT-KEEP** | [EPIC-SEC-VAULT-KEEP.md](./EPIC-SEC-VAULT-KEEP.md) | **Implémenté.** Case « Retenir sur cet appareil » : la clé ouverte reste dans ce navigateur, effacée à la déconnexion. Stories : [`STORY-SEC-VAULT-KEEP-001`](../stories/STORY-SEC-VAULT-KEEP-001.md) … [`003`](../stories/STORY-SEC-VAULT-KEEP-003.md) |

## Mission Centre des opérations — clôture documentaire

| Arbitrage | Où dans la doc |
|-----------|----------------|
| Q1 / T5 — pas de download au centre | EPIC-OPS §3.2, **US-16** ; US-07 annulée |
| Q2 / Q4 — actif / historique, pas Masquer | EPIC-OPS **US-14**, §4.2 |
| Header mobile — panneau OPS = chrome burger | EPIC-OPS **US-19**, §4.3 |
| T1 / A1 — `chunk_upload` + `file_encrypt` | EPIC-OPS §8, **US-17** ; EPIC-ENC §5 |
| T2 — refresh / merge | EPIC-OPS §5.4 |
| Q5 / T4 — rétention 24 h, purge meta | EPIC-OPS §5.3, **US-18** ; EPIC-OPS-PURGE P4 |
| Purge globale utilisateur | EPIC-OPS-PURGE |

**Hors périmètre mission OPS** : chantier 100 Go → [`08-chantier-futur-transferts-100go.md`](../../operation-center-audit/08-chantier-futur-transferts-100go.md).

## Conventions

- Statut Epic : **Implémenté** / **Proposé** dans l’en-tête tableau.
- Critères US : cases `[x]` = livré et couvert par contrats ou livrables audit sauf mention contraire.
- Règles Cursor associées : `.cursor/rules/operations-center.mdc`, `crypto-progress-eta.mdc`, `transfer-eta.mdc`.