# EPIC SEC-VAULT-UX — Modale coffre en deux étapes, empreinte en option

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-SEC-VAULT-UX |
| Statut | **Proposé** |
| Auteur | Stephane H. |
| Date | 2026-12-14 |
| Projet | StuWebStorage (Symfony 8.1.0, PHP ≥ 8.4) |
| Checklist | [`docs/todo.md`](../todo.md) section Trous connus, « Modale coffre trop technique » |
| S’appuie sur | [EPIC-SEC-ZK](./EPIC-SEC-ZK.md), [EPIC-SEC-SCRIPT](./EPIC-SEC-SCRIPT.md) |
| Stories | [`001`](../stories/STORY-SEC-VAULT-UX-001.md), [`002`](../stories/STORY-SEC-VAULT-UX-002.md), [`003`](../stories/STORY-SEC-VAULT-UX-003.md), [`004`](../stories/STORY-SEC-VAULT-UX-004.md) |
| Index | [`docs/epics/README.md`](./README.md) |

La modale `#zk-vault-modal` demande aujourd’hui de comparer l’empreinte des scripts à la release avant de pouvoir saisir le secret. C’est le bon contrôle pour quelqu’un qui tient le dépôt. Ce n’est pas le parcours du public. Cette epic met devant : choisir un secret, puis ranger la clé de secours. L’empreinte reste, dans une seconde fenêtre, jamais obligatoire.

---

## 1. Contexte

Deux parcours existent déjà.

| Situation | Aujourd’hui |
|---|---|
| Pas de coffre | Secret, code de récupération et bouton sur le même écran, bloqués par la case d’empreinte ([STORY-SEC-SCRIPT-003](../stories/STORY-SEC-SCRIPT-003.md)) |
| Coffre déjà créé | Même écran pour ouvrir, même blocage |

Le secret du coffre n’est pas le mot de passe du compte. La clé de secours n’est montrée qu’une fois à la création. Le serveur ne reçoit toujours pas le secret en clair.

Les textes parlent d’intégrité, de release, de hash. Le public n’a pas à comprendre ça pour protéger ses fichiers.

---

## 2. Décisions

1. Création en deux étapes, une seule action visible à la fois.
2. Étape 1 : choisir un secret, le retaper. Au moins 12 caractères. Les deux champs doivent être identiques. Le bouton **Continuer** reste inactif sinon. Un texte court recommande lettres, chiffres et un signe. Ce n’est pas un refus automatique au-delà des 12 caractères et de l’égalité.
3. **Plus tard** existe seulement à l’étape 1. Il ferme sans créer le coffre.
4. Étape 2 : la clé de secours en clair, un bouton **Copier**, une case « je l’ai rangée ». **Terminer** reste inactif sans la case. Pas de **Plus tard**. **Annuler** abandonne la création et n’enregistre pas le coffre.
5. Ouverture d’un coffre déjà créé : un champ secret et **Ouvrir**. Le lien **Je l’ai perdu** montre le champ de la clé de secours. La modale reste tant que l’ouverture n’a pas réussi, sauf **Plus tard**.
6. L’empreinte des scripts reçus et la case de comparaison quittent l’écran principal. Un lien **Vérifier cette page (optionnel)** ouvre une seconde modale. Le secret n’attend plus cette case. Le calcul navigateur et la commande `app:release:zk-script-fingerprint` restent ceux de [EPIC-SEC-SCRIPT](./EPIC-SEC-SCRIPT.md).
7. Chaque étape a un lien **Aide** vers une page du site, `target="_blank"`. La page explique en quelques phrases, sans mode d’emploi de forge dans la modale.
8. Godview : toujours pas de modale coffre.
9. `POST /account/zk-vault` refuse toujours le secret en clair. Le changement est dans la page.

---

## 3. Périmètre

| Inclus | Hors périmètre |
|---|---|
| Deux étapes à la création | Changer Argon2id, ZK01, ou le format de la clé de secours |
| Ouverture et « je l’ai perdu » | Rendre l’empreinte obligatoire à nouveau |
| Seconde modale d’empreinte, non bloquante | Fetch de la forge par l’application |
| Pages d’aide et traductions | Godview qui déchiffre |

---

## 4. Risques

- **Script remplacé.** Sans comparaison, une personne peut donner son secret à un JavaScript modifié. C’est accepté pour le public. La seconde modale reste là pour qui veut vérifier.
- **Clé non notée.** La case ne prouve pas que la clé a été copiée. Elle empêche seulement de finir sans l’avoir vue et sans l’avoir confirmée.
- **Filet SEC-SCRIPT-003.** Les tests qui exigent la case avant le secret doivent être réécrits dans la story 004. Le filet qui interdit à PHP de publier `scriptSha256` reste.

---

## 5. Ordre

1. [STORY-SEC-VAULT-UX-001](../stories/STORY-SEC-VAULT-UX-001.md) — étape secret.
2. [STORY-SEC-VAULT-UX-002](../stories/STORY-SEC-VAULT-UX-002.md) — étape clé de secours.
3. [STORY-SEC-VAULT-UX-003](../stories/STORY-SEC-VAULT-UX-003.md) — ouvrir un coffre déjà créé.
4. [STORY-SEC-VAULT-UX-004](../stories/STORY-SEC-VAULT-UX-004.md) — vérification optionnelle, pages d’aide, filet.

001 peut partir seule sur l’écran de création. 002 s’enchaîne après Continuer. 003 est l’autre entrée de la même modale. 004 retire le blocage d’empreinte du chemin principal.

---

## 6. Critère de clôture

- Créer un coffre se fait sans lire une empreinte.
- La clé de secours est montrée avant la fin, et **Terminer** attend la case.
- Ouvrir un coffre se fait avec le secret, ou avec la clé de secours si on l’a perdue.
- L’empreinte est dans une seconde modale, ouverte seulement par un lien.
- Le trou « Modale coffre trop technique » dans `docs/todo.md` passe à **Fait** avec le code, pas avec ce document.
