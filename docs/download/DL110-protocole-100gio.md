# Protocole 100 Gio — DL110 US-06

Le transfert réel de **107 374 182 400 octets** n’est **pas** validé. Aucun rapport de succès n’est présent dans `tests/e2e/reports/`. Cette page décrit seulement comment le produire. Elle ne le constate pas.

## Lancement

```bash
DL110_LARGE=1 php tests/e2e/bin/dl110-large-100gib.php
```

Sans `DL110_LARGE=1`, le script s’arrête avec le code **2** et n’écrit aucun rapport. La suite PHPUnit saute `testRealHundredGibTransferIsOptIn` pour la même raison.

## Disque

Il faut au moins **268 435 456 000 octets** libres (250 Gio : clair + CVF2 + fichier repris). Si la variable est posée et que le disque est insuffisant, le script s’arrête avec le code **1**, affiche le nombre d’octets libres et le minimum requis, et **ne calcule aucun hash**.

Un fichier sparse (`--sparse` ou `DL110_SPARSE=1`) est refusé. La preuve exige un clair réellement écrit, chiffré par `encryptPlainFileToV2Storage`, puis repris avec `curl -C -` à l’offset **107 266 808 218** (100 Gio − 100 Mio).

## Rapport attendu

Chemin : `tests/e2e/reports/dl110-100gib.json`

Il n’est écrit qu’après égalité des SHA-256 et journalisation de `extra.range_start` égal à l’offset de reprise. Format :

```json
{
  "protocol": "DL110-US-06",
  "validated": true,
  "plain_bytes": 107374182400,
  "cut_offset": 107266808218,
  "sha256_plain": "<hex>",
  "sha256_resumed": "<hex>",
  "encrypt_engine": "encryptPlainFileToV2Storage",
  "range_start_logged": 107266808218,
  "sparse_accepted": false,
  "finished_at": "2026-11-27T00:00:00+00:00"
}
```

`validated` ne peut être `true` que dans ce fichier, produit par le script. Tant que le fichier est absent, le critère « transfert réel 100 Gio » de l’épic reste ouvert.
