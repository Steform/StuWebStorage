# Index des Epics — StuWebStorage

Documentation fonctionnelle officielle du dépôt. Les **User Stories** vivent dans les fichiers Epic (`US-xx`).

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