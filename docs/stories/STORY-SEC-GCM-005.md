# STORY-SEC-GCM-005 — Lire encore le CVF2 et le blob v1

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-GCM-005 |
| Epic | [EPIC-SEC-GCM](../epics/EPIC-SEC-GCM-fichiers.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne (environ 0,5 à 1 jour, tests inclus) |

## Histoire

En tant que lecteur de fichiers déjà sur le disque,

je souhaite déchiffrer un CVF2 et un blob v1 produits avec la clé courante de 32 octets,

afin que le passage à GCM ne rende pas illisibles les fichiers écrits après le durcissement de la clé.

## Description technique

Le reader v2 reste dans `FileEncryptionService` : magic `CVF2`, `aes-256-cbc`, segments et index `.cvf2idx` inchangés. `decrypt()` lit encore un blob v1 (IV CBC collé au chiffré, base64).

Le writer de ces formats n’est plus celui de la production (story 004). Les tests de cette story construisent leurs fixtures eux-mêmes : un petit writer de test dans `tests/`, ou des octets fixes, avec la clé de test. Ce writer de test n’est pas branché sur les contrôleurs.

Ce qui est lu :

- CVF2 chiffré avec les 32 octets de la clé de test, y compris un fichier à deux segments et une plage Range ;
- blob v1 chiffré avec la même clé ;
- index `.cvf2idx` encore chargé seulement pour un magic `CVF2`.

Ce qui n’est pas lu :

- une clé de 40 caractères, ou toute clé qui n’est pas 32 octets bruts ou 64 hex. `FileEncryptionKey::parse()` refuse déjà. Cette story ne rajoute pas de troncature.
- un CVF2 vérifié par un tag GCM. Le format ancien n’a pas de tag. Le tester comme « intègre » serait faux. Aucun test ne présente le CRC-32 ou `content_sha256` comme un MAC.

Pas de commande de migration, pas de réécriture paresseuse à la lecture. Ouvrir un CVF2 le déchiffre. Cela n’écrit pas un CVF3 à la place.

`UserHardDeleteVaultService` n’est pas migré ici.

## Fichiers

| Fichier | Rôle |
|---|---|
| `src/Service/File/FileEncryptionService.php` | Readers v1 et v2 conservés. |
| `tests/Unit/Service/File/FileEncryptionLegacyReadTest.php` | Fixtures v1 et CVF2, clé de test. |
| `tests/Unit/Service/File/FileEncryptionKeyTest.php` | La clé invalide reste refusée. |

## Critères d'acceptation

**Given** un fixture CVF2 de deux segments écrit avec la clé de test,  
**When** `streamDecryptStorageToHandle` et une plage sur le second segment s’exécutent,  
**Then** le clair est exact et `isV2StorageFormat()` est vrai.

**Given** un blob v1 base64 écrit avec la clé de test,  
**When** `decrypt()` s’exécute,  
**Then** le clair est exact.

**Given** la chaîne de 40 caractères autrefois acceptée par OpenSSL,  
**When** `FileEncryptionKey::parse()` s’exécute,  
**Then** il lève `InvalidArgumentException`.

**Given** un CVF2 ouvert en lecture,  
**When** l’appel revient,  
**Then** aucun fichier `CVF3` n’a été écrit à côté.

## Tests automatisés attendus

- aller-retour lecture CVF2 complet et en plage, fixture local au test ;
- aller-retour lecture v1 ;
- clé de 40 caractères refusée (le test existant de `FileEncryptionKeyTest` suffit s’il est encore vert) ;
- absence de réécriture : le répertoire du fixture ne gagne pas de magic `CVF3`.

## Cas limites

- CVF2 tronqué ou JSON d’index illisible : les exceptions actuelles (`file.encryption.invalid_payload`, `file.encryption.index_corrupt`) restent.
- Fichier vide CVF2 (en-tête, `plain_total` 0) : clair vide.
- Un `.cvf3idx` posé à côté d’un CVF2 est ignoré par le reader v2.

## Dépendances

Story 003 pour le Range. Se referme après la story 004, quand le writer CBC de production a disparu et que ce reader doit encore passer.

## Definition of Done

- Les fixtures v1 et CVF2 de la clé courante se lisent.
- Aucune troncature de clé n’est réintroduite.
- La lecture n’écrit pas de CVF3 de remplacement.
