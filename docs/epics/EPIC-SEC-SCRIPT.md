# EPIC SEC-SCRIPT — Empreinte des scripts du coffre, lue hors de l’instance

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-SEC-SCRIPT |
| Statut | **Implémenté** |
| Auteur | Stephane H. |
| Date | 2026-12-10 |
| Projet | StuWebStorage (Symfony 8.1.0, PHP ≥ 8.4) |
| Checklist | [`docs/todo.md`](../todo.md) section Trous connus, « Empreinte des scripts » |
| S’appuie sur | [EPIC-SEC-CLIENT](./EPIC-SEC-CLIENT.md), [EPIC-SEC-ZK](./EPIC-SEC-ZK.md), [`ETUDE-SEC-CLIENT`](../etudes/ETUDE-SEC-CLIENT.md) §4.5, [`ARCH-SEC-ZK`](../architecture/ARCH-SEC-ZK.md) §4 |
| Stories | [`001`](../stories/STORY-SEC-SCRIPT-001.md), [`002`](../stories/STORY-SEC-SCRIPT-002.md), [`003`](../stories/STORY-SEC-SCRIPT-003.md), [`004`](../stories/STORY-SEC-SCRIPT-004.md) |
| Index | [`docs/epics/README.md`](./README.md) |

La story 001 retire le hash calculé par l’instance. L’onglet affiche le SHA-256 des octets reçus. La story 002 publie la même empreinte avec la release : `php bin/console app:release:zk-script-fingerprint` sur le tag, ligne collée dans la description de la forge. La story 003 bloque le secret, le code de récupération et le bouton tant que cette empreinte n’est pas affichée et que la case n’est pas cochée. Fermer la modale décoche. La story 004 fige ce contrat dans `tests/Unit/Security/ZkVaultScriptFingerprintFiletTest.php`. Une personne qui coche sans lire la forge peut encore donner son secret à un script remplacé.

---

## 1. Contexte

Le coffre et la clé de fichier vivent dans la page. Les scripts qui les voient sont :

| Fichier | Rôle |
|---|---|
| `public/js/vendor/hash-wasm-argon2-4.12.0.js` | Argon2id |
| `public/js/zk01.js` | Clé de fichier, segments, enveloppes |
| `public/js/zk-vault.js` | Saisie du secret, ouverture du coffre |

AES-256-GCM et X25519 passent par WebCrypto. Ils ne sont pas dans ce lot.

L’étude (§4.5) et l’architecture (§4) disent : l’empreinte de référence est celle de la **release du dépôt**, lue **hors de l’instance**. Une empreinte écrite dans la page du même hôte ne prouve pas le script. La comparaison avec la forge est manuelle. Tant que l’onglet n’affiche pas l’empreinte des octets reçus à côté du secret, la saisie est refusée.

`files-space.js`, `text-file-editor.js` et `files-archive-flow.js` appellent `window.Zk01`. Ils ne reçoivent pas le secret ni la clé de coffre. Ils ne font pas partie du lot. Un script ajouté plus tard qui lit le secret ou la clé de fichier entre dans le lot et dans l’empreinte de release.

---

## 2. Décisions

1. PHP ne calcule plus d’empreinte de ces scripts. `scriptFingerprint()` disparaît. `GET /account/zk-vault` ne contient plus `scriptSha256`.
2. Le navigateur hash les octets qu’il a réellement chargés, dans l’ordre du tableau ci-dessus, concaténés, SHA-256 hexadécimal. C’est cette valeur qui s’affiche à côté du secret. Elle n’est pas fournie par le serveur.
3. La valeur attendue n’est pas dans le HTML, ni dans le JSON de l’instance, ni dans un fichier servi par l’application. Elle est publiée avec la release du dépôt (story 002). La page dit de la lire sur la forge, pas sur ce site. Un lien dans la page n’est pas une preuve : le serveur peut le réécrire.
4. Le secret, le code de récupération et le bouton de création ou d’ouverture restent désactivés tant que cette empreinte n’est pas affichée **et** que la personne n’a pas coché qu’elle l’a comparée à la release lue hors de l’instance. La case n’est pas cochée par défaut. Elle n’est pas mémorisée d’une visite à l’autre.
5. Ce n’est pas un contrôle automatique. Une personne qui coche sans regarder la forge peut encore donner son secret à un script remplacé. Une page remplacée peut aussi cacher la case. L’épic ferme le mensonge actuel (l’instance qui présente son propre hash comme référence). Elle ne prétend pas empêcher quelqu’un qui ne compare pas.
6. Sous-ressource d’intégrité (`integrity` dans le HTML du même hôte), CDN du même hébergeur, second nom DNS : hors de cette epic. L’étude les a déjà écartés.

---

## 3. Périmètre

| Inclus | Hors périmètre |
|---|---|
| Retrait du hash PHP et du champ JSON | Signature du binaire PHP, SRI, client natif |
| Hash navigateur des trois scripts reçus | Étendre le lot à `files-space.js` |
| Publication de l’empreinte avec la release | Fetch automatique de la forge par l’application |
| Case de comparaison, saisie bloquée sans elle | Mémoriser « déjà comparé » |
| Filet de tests qui interdit le retour du hash serveur | Réécrire l’étude ou l’architecture : elles sont déjà justes |

---

## 4. Risques

- **Page entièrement remplacée.** La personne qui ne sort pas de l’onglet ne voit que ce que le serveur décide d’afficher. La parade reste la lecture de la release ailleurs.
- **Cache.** Un script en cache et un script fraîchement servi ne doivent pas être mélangés. Le hash porte sur les réponses reçues pour cette page, pas sur un fichier lu par PHP.
- **Ordre.** Un changement d’ordre de concaténation change l’empreinte de release. L’ordre est celui du tableau de la section 1.

---

## 5. Ordre

1. [STORY-SEC-SCRIPT-001](../stories/STORY-SEC-SCRIPT-001.md) — le navigateur hash ce qu’il a reçu. PHP ne hash plus.
2. [STORY-SEC-SCRIPT-002](../stories/STORY-SEC-SCRIPT-002.md) — l’empreinte de référence sort avec la release, hors de l’instance.
3. [STORY-SEC-SCRIPT-003](../stories/STORY-SEC-SCRIPT-003.md) — pas de secret sans empreinte affichée et sans comparaison confirmée.
4. [STORY-SEC-SCRIPT-004](../stories/STORY-SEC-SCRIPT-004.md) — filet de tests et clôture de la checklist.

La story 003 dépend des deux premières : sans hash local et sans endroit où lire la référence, la case n’a rien à comparer.

---

## 6. Critère de clôture

- Aucune réponse de l’application ne contient le SHA-256 de ces scripts.
- La modale affiche le SHA-256 calculé dans l’onglet sur les octets reçus.
- Sans cette valeur, ou sans la case, le secret ne part pas.
- La release du dépôt publie la même empreinte, calculée sur le même lot et le même ordre.
- `docs/todo.md`, trou « Empreinte des scripts », est **Fait** le 2026-12-10. Le filet est `ZkVaultScriptFingerprintFiletTest`.
