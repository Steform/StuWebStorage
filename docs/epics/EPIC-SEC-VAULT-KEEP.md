# EPIC SEC-VAULT-KEEP — Retenir le coffre sur cet appareil

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-SEC-VAULT-KEEP |
| Statut | **Implémenté** |
| Auteur | Stephane H. |
| Date | 2026-12-14 |
| Projet | StuWebStorage (Symfony 8.1.0, PHP ≥ 8.4) |
| Checklist | [`docs/todo.md`](../todo.md) section Trous connus, « Coffre redemandé à chaque page » |
| S’appuie sur | [EPIC-SEC-ZK](./EPIC-SEC-ZK.md), [EPIC-SEC-VAULT-UX](./EPIC-SEC-VAULT-UX.md) |
| Stories | [`001`](../stories/STORY-SEC-VAULT-KEEP-001.md), [`002`](../stories/STORY-SEC-VAULT-KEEP-002.md), [`003`](../stories/STORY-SEC-VAULT-KEEP-003.md) |
| Index | [`docs/epics/README.md`](./README.md) |

Aujourd’hui la clé du coffre vit dans la mémoire de la page. Fermer le navigateur, recharger, ou ouvrir un autre onglet redemande le secret. Cette epic ajoute une case, décochée. Si la personne la coche, ce navigateur garde la clé ouverte. Le serveur ne la reçoit toujours pas.

---

## 1. Contexte

Deux secrets existent.

| Secret | Où il vit |
|---|---|
| Mot de passe du compte | Session, et remember-me du compte si la personne l’a demandé à la connexion |
| Secret du coffre | Mémoire de la page seulement. Le serveur stocke l’enveloppe, pas la clé ouverte |

Être connecté permet d’afficher les fichiers chiffrés. Sans la clé dans la page, ils restent illisibles. Le remember-me du compte ne déverrouille pas le coffre.

La personne qui veut ne plus retaper le secret accepte un cran plus faible : la clé reste dans ce navigateur. La case et une phrase le disent avant qu’elle coche.

---

## 2. Décisions

1. Case **Retenir sur cet appareil**, décochée. Phrase à côté : sur cet appareil, le coffre s’ouvrira tout seul tant que tu es connecté. Quelqu’un qui utilise ce navigateur pourra lire tes fichiers protégés sans le secret.
2. On enregistre la clé du coffre déjà ouverte (32 octets), pas le secret tapé.
3. L’endroit est `localStorage` de cette origine. Ça survit à la fermeture du navigateur.
4. La valeur est liée à l’identifiant du compte. Un autre compte sur le même navigateur ne la reprend pas.
5. Au chargement de la page Fichiers, si la clé de ce compte est là, la modale ne s’ouvre pas. La page pose la clé en mémoire et ouvre l’identité comme après un déverrouillage.
6. Sans la case, rien n’est écrit. Une valeur déjà là pour ce compte est retirée au prochain déverrouillage sans la case.
7. **Annuler** pendant la création retire la valeur. On ne garde pas la clé d’un coffre abandonné.
8. La déconnexion retire la valeur. Le signal est le cookie `RMCLEAR`, déjà posé par la déconnexion. On n’efface pas sur une page encore anonyme le temps que le remember-me du compte se restaure : sinon rouvrir le navigateur effacerait la clé avant le retour de session.
9. Godview : pas de case, pas de reprise. La page admin ne pose pas cette clé en mémoire.
10. Changer le mot de passe du compte n’efface pas cette clé. Ce n’est pas le secret du coffre. La déconnexion, oui.

---

## 3. Périmètre

| Inclus | Hors périmètre |
|---|---|
| Case, phrase, traductions | Changer Argon2id, ZK01, ou le format de l’enveloppe |
| Écrire et relire la clé ouverte dans `localStorage` | Envoyer la clé ou le secret au serveur |
| Effacer à la déconnexion et si la case est décochée | Un remember-me du coffre plus long que ce navigateur |
| Godview qui n’y touche pas | Retenir le coffre sur un autre appareil |

---

## 4. Risques

- **Script du site.** Un script de cette origine peut lire `localStorage`. C’est accepté pour qui coche, après la phrase.
- **Appareil partagé.** Tant que la personne ne se déconnecte pas, quelqu’un sur ce navigateur ouvre les fichiers protégés sans le secret.
- **Remember-me du compte.** Rouvrir le navigateur ne redemande le secret du coffre que si le compte revient tout seul, ou après une nouvelle connexion du même compte. La clé seule, sans session, ne montre pas les fichiers.
- **Filet `localStorage`.** `ZkVaultScriptFingerprintContractTest` interdit aujourd’hui tout `localStorage` dans `zk-vault.js`. La story 002 le resserre : la clé du coffre est permise, le secret tapé et l’empreinte ne le sont pas.

---

## 5. Ordre

1. [STORY-SEC-VAULT-KEEP-001](../stories/STORY-SEC-VAULT-KEEP-001.md) — la case et la phrase.
2. [STORY-SEC-VAULT-KEEP-002](../stories/STORY-SEC-VAULT-KEEP-002.md) — garder la clé et ne plus demander.
3. [STORY-SEC-VAULT-KEEP-003](../stories/STORY-SEC-VAULT-KEEP-003.md) — effacer à la déconnexion.

---

## 6. Critère de clôture

- Sans la case, chaque chargement de la page Fichiers redemande le secret.
- Avec la case, fermer le navigateur puis le rouvrir, compte toujours connecté, n’ouvre pas la modale.
- La déconnexion redemande le secret à la prochaine visite.
- Le secret tapé n’est pas dans `localStorage`. Le serveur ne reçoit toujours pas la clé ouverte.
- Le trou « Coffre redemandé à chaque page » dans `docs/todo.md` passe à **Fait** avec le code, pas avec ce document.
