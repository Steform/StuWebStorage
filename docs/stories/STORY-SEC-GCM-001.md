# STORY-SEC-GCM-001 — Codec CVF3, aller-retour et segment altéré

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-GCM-001 |
| Epic | [EPIC-SEC-GCM](../epics/EPIC-SEC-GCM-fichiers.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne (environ 1 jour, tests inclus) |

## Histoire

En tant que service de chiffrement,

je souhaite écrire et relire un fichier au format CVF3 (AES-256-GCM, un tag par segment),

afin qu’un segment modifié soit rejeté avant d’être rendu en clair.

## Description technique

Le format est celui de l’epic, section 4. Cette story l’implémente pour un fichier entier, en une passe. Elle ne branche pas encore les ticks HTTP, le Range, ni les quatre appelants.

Point d’entrée prévu, à côté du writer v2 qui reste en place jusqu’à la story 004 :

- écriture : méthode capable de produire un `.dat` CVF3 à partir d’un clair en mémoire ou d’un fichier clair court ;
- lecture : méthode capable de rendre le clair, ou de lever `file.encryption.invalid_payload`.

Le cipher OpenSSL est la chaîne `aes-256-gcm`. L’IV fait 12 octets : les 8 octets de `file_nonce` puis l’index de segment sur 4 octets gros-boutiste. Le tag fait 16 octets. L’AAD est la suite de 29 octets décrite dans l’epic. La clé est celle déjà parsée par `FileEncryptionKey` (32 octets). Pas de `hash('sha256', ...)` comme dans `PublicSharePasswordVault`.

Taille de bloc : `FileEncryptionService::PLAIN_CHUNK_BYTES` (4194304). Le dernier segment porte la longueur réelle dans l’AAD et dans `cipher_len`.

Fichier vide : en-tête de 32 octets, aucun segment.

Cette story ne modifie pas `encryptPlainFileToV2Storage`, `encryptPlainFileToV2StorageTick`, ni `CIPHER` utilisé par le writer v2. Les appelants continuent d’écrire du CVF2 jusqu’à la story 004.

## Fichiers

| Fichier | Rôle |
|---|---|
| `src/Service/File/FileEncryptionService.php` | Écriture et lecture CVF3 en une passe. Le writer CBC v2 reste. |
| `tests/Unit/Service/File/FileEncryptionV3CodecTest.php` | Aller-retour et altérations. |

`UserHardDeleteVaultService` et `PublicSharePasswordVault` ne sont pas modifiés.

## Critères d'acceptation

**Given** la clé de test de 32 octets et le clair `platform-file`,  
**When** le service écrit un CVF3 puis le relit,  
**Then** le clair relu est identique, le magic est `CVF3`, la version est `1`, le corps commence à l’offset 32, et l’IV du segment 0 est le nonce de l’en-tête suivi de `00 00 00 00`.

**Given** un clair de longueur 4194304 et un clair de longueur 4194305,  
**When** chacun est chiffré puis déchiffré,  
**Then** le premier tient en un segment, le second en deux, et les deux clairs reviennent intacts.

**Given** un CVF3 valide,  
**When** un octet du chiffré est inversé, ou le tag est raccourci, ou le nonce d’en-tête est modifié, ou deux segments sont échangés,  
**Then** la lecture lève `file.encryption.invalid_payload` et n’a écrit aucun octet de clair du segment invalide.

**Given** un clair vide,  
**When** il est chiffré puis déchiffré,  
**Then** le fichier fait 32 octets et le clair relu est vide.

**Given** deux chiffrements du même clair,  
**When** on compare les en-têtes,  
**Then** les deux `file_nonce` diffèrent.

## Tests automatisés attendus

Classe `tests/Unit/Service/File/FileEncryptionV3CodecTest.php` :

- aller-retour court, vide, 4 Mio, 4 Mio + 1 ;
- IV du segment 0 ;
- quatre altérations (octet, tag, nonce, échange) ;
- nonces distincts.

Les fixtures restent dans le répertoire temporaire du test.

## Cas limites

- `openssl_encrypt` qui échoue lève `file.encryption.failed`, pas un fichier sans tag.
- Une clé qui n’est pas de 32 octets est encore refusée par `FileEncryptionKey::parse()` avant le cipher.
- Le chemin du fichier et un identifiant de ligne ne sont pas dans l’AAD.

## Dépendances

Aucune. Les stories 002 et 003 s’appuient sur ce codec.

## Definition of Done

- Le format de l’epic section 4 est celui écrit sur disque par le nouveau chemin.
- Un segment altéré ne produit pas de clair.
- Le writer CVF2 et ses appelants sont encore ceux du dépôt au début de la story.
