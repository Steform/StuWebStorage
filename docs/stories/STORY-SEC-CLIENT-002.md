# STORY-SEC-CLIENT-002 — Intégrité du code livré

| Champ | Valeur |
|---|---|
| Identifiant | STORY-SEC-CLIENT-002 |
| Epic | [EPIC-SEC-CLIENT](../epics/EPIC-SEC-CLIENT.md) |
| Statut | **Implémenté** |
| Complexité | Moyenne (comparaison écrite, pas de code) |

## Histoire

En tant que personne qui saisit sa clé dans la page,

je souhaite savoir si le JavaScript reçu est bien celui qui a été publié,

afin qu’un serveur compromis ne puisse pas lire la clé au moment où elle est utilisée.

## Description technique

Écrire la deuxième partie du document d’étude. Partir du fait suivant : le serveur qui envoie la page peut remplacer le script. S’il envoie aussi l’empreinte dans cette page, l’empreinte suit le script. Une sous-ressource d’intégrité dont le hash est dans le HTML du même hôte ne prouve donc rien contre cet hôte.

Comparer au moins ces trois voies, pour ce dépôt :

| Voie | Question à trancher |
|---|---|
| Empreinte publiée hors de ce serveur | Qui la publie, où l’utilisateur la lit, et que se passe-t-il si ce canal et le serveur divergent |
| Client natif, hors du JavaScript servi | Ce qu’il faudrait installer, et quelles fonctions de l’inventaire il devrait porter |
| Accepter le risque | Le dire en clair : un serveur qui sert la page peut exfiltrer la clé, et le chiffrement dans le navigateur ne tient plus |

Pour chaque voie, dire ce qu’elle empêche et ce qu’elle laisse voir (taille, horaires, compte, métadonnées de l’inventaire). [EPIC-SEC-ZK](../epics/EPIC-SEC-ZK.md) a déjà retenu l’empreinte de la release, lue hors de l’instance. L’étude dit si cette voie est opérable, ou si le point 13 ne doit pas être codé. Elle ne la remplace pas par un client natif. Ne pas l’implémenter.

## Fichiers

| Fichier | Rôle |
|---|---|
| `docs/etudes/ETUDE-SEC-CLIENT.md` | Partie intégrité |
| Pages et scripts servis par l’application | Lecture seule, pour dire d’où vient le JavaScript aujourd’hui |

## Critères d'acceptation

**Given** la partie intégrité,  
**When** elle parle d’une empreinte dans la page du même hôte,  
**Then** elle dit que cette empreinte ne protège pas contre cet hôte.

**Given** les trois voies,  
**When** on lit la fin de la partie,  
**Then** elle dit si l’empreinte de la release hors de l’instance est opérable, ou si le point 13 ne doit pas être codé.

**Given** la voie retenue,  
**When** on lit ses limites,  
**Then** elles incluent les métadonnées que le serveur verrait encore.

## Cas limites

- Un CDN ou un second nom DNS contrôlé par le même hébergeur compte comme le même serveur.
- Cette story ne choisit pas de bibliothèque JavaScript.

## Dépendances

[STORY-SEC-CLIENT-001](./STORY-SEC-CLIENT-001.md), pour s’appuyer sur l’inventaire des métadonnées.

## Definition of Done

- La partie intégrité est dans le document d’étude.
- Aucun code applicatif n’a changé.
