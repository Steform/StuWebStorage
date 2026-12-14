# STORY-SEC-GCM-002 — Écriture par ticks sans réutilisation d'IV

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-GCM-002 |
| Epic | [EPIC-SEC-GCM](../epics/EPIC-SEC-GCM-fichiers.md) |
| Statut | **Implémenté** |
| Complexité | Élevée (environ 1 à 1,5 jour, tests inclus) |

## Histoire

En tant que job de chiffrement qui avance par ticks HTTP,

je souhaite reprendre un CVF3 interrompu en réécrivant le segment en cours au même offset,

afin que le couple clé + IV du segment ne chiffre qu’un seul corps.

## Description technique

Nouvelle méthode, sur le modèle de `encryptPlainFileToV2StorageTick` :

`encryptPlainFileToV3StorageTick(plainSource, output, state, maxPlainBytesThisTick, shouldCancel)`.

L’état renvoyé et repris a la forme :

```text
plain_done: int
cipher_offsets: list<int>
header_written: bool
file_nonce: string   # 16 hex, présent dès que l'en-tête est écrit
```

`UploadEncryptJobService` stocke déjà tout `encrypt_state`. Cette story ne change pas encore l’appelant : elle livre le tick v3 et ses tests. La bascule de l’appel est la story 004. Le champ `file_nonce` doit survivre à un `json_encode` / `json_decode` d’état, parce que c’est ainsi que la méta du job est écrite.

Règles de l’epic, section 5, appliquées ici :

- un nonce par fichier, tiré à l’écriture de l’en-tête ;
- reprise : nonce lu depuis l’état, sinon depuis les octets 16 à 23 ;
- avant d’écrire le segment `i`, `ftruncate` à l’offset de début de ce segment s’il existe déjà un segment partiel ou complet à cet index ;
- un segment déjà couvert par `plain_done` n’est pas rechiffré ;
- un tick s’arrête sur une frontière de segment : pas de chiffré sans son tag ;
- annulation (`shouldCancel` vrai) lève `file.encryption.cancelled` sans poser un segment sans tag.

Le budget `maxPlainBytesThisTick` est relevé au moins à un bloc de 4 Mio, comme le tick v2 (`max(PLAIN_CHUNK_BYTES, budget)`), pour ne pas couper un segment.

À la fin du dernier tick, le fichier est un CVF3 complet relisible par le codec de la story 001. L’index `.cvf3idx` peut être écrit ici ou laissé à la story 003. S’il est écrit ici, il suit la section 4.5 de l’epic. Le tick v2 continue d’écrire `.cvf2idx`.

## Fichiers

| Fichier | Rôle |
|---|---|
| `src/Service/File/FileEncryptionService.php` | Tick v3, troncature, nonce stable. |
| `tests/Unit/Service/File/FileEncryptionV3TickTest.php` | Reprise et IV unique. |

## Critères d'acceptation

**Given** un clair de plus d’un bloc et un budget d’un bloc,  
**When** deux ticks successifs reçoivent l’état du précédent,  
**Then** le fichier final se déchiffre, `file_nonce` est stable entre les deux états, et chaque index de segment n’a qu’un IV.

**Given** un premier tick qui a écrit l’en-tête et un segment, puis des octets supplémentaires ajoutés après ce segment pour simuler un segment partiel,  
**When** le tick suivant reprend avec `plain_done` encore sur le segment complet,  
**Then** le fichier est tronqué à l’offset du segment en cours avant l’écriture, et le résultat se déchiffre.

**Given** le même `file_nonce` et le même index,  
**When** on inspecte le fichier final,  
**Then** une seule suite `iv_len + IV + cipher + tag` existe pour cet index.

**Given** `shouldCancel` vrai au début d’un tick,  
**When** le tick s’exécute,  
**Then** l’exception est `file.encryption.cancelled` et le dernier segment complet précédent a encore son tag.

## Tests automatisés attendus

- deux ticks, nonce stable, aller-retour ;
- reprise après octets parasites en fin de fichier : un seul segment par index, clair exact ;
- annulation sans segment orphelin ;
- état sérialisé en JSON puis rechargé, le nonce hex est conservé.

## Cas limites

- `plain_done` au-delà de la taille du clair, ou nonce d’état différent de l’en-tête : `file.encryption.failed`, pas un second en-tête collé à la suite.
- Fichier de clair vide : un tick écrit l’en-tête et termine.
- Le writer v2 n’est pas appelé par ces tests.

## Dépendances

Story 001. La story 004 branche `UploadEncryptJobService` sur cette méthode.

## Definition of Done

- La reprise tronque puis réécrit.
- Un fichier produit par plusieurs ticks se déchiffre avec le codec 001.
- Le writer v2 reste le chemin des appelants de production.
