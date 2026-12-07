# EPIC HTTP-ERR — Pages d'erreur HTTP centralisées

| Champ | Valeur |
|---|---|
| Identifiant | EPIC-HTTP-ERR |
| Statut | **Proposé** |
| Auteur | Stephane H. |
| Date | 2026-12-06 |
| Projet | StuWebStorage (Symfony 8.1 / PHP 8.4 / Twig / Bootstrap 5.3) |
| S’appuie sur | `ROLE_ADMIN` (`config/packages/security.yaml`), thème clair/sombre et titre de site (`templates/base.html.twig`, `storage_site_title()`), page maintenance (`templates/maintenance/index.html.twig`) comme référence visuelle autonome, journalisation Monolog (`config/packages/monolog.yaml`) |
| Lié à | `JsonApiExceptionSubscriber` (réponses JSON XHR, aujourd’hui sans diagnostic admin), `DownloadHttpErrorSubscriber` / `DownloadHttpErrorLogger` (canal `download`, à conserver), `EPIC-PERM` et `EPIC-DB-LONGOPS` (500 / 503 déjà rencontrés sans page dédiée) |
| Index | [`docs/epics/README.md`](./README.md) |

---

## 0. Pourquoi

Aujourd’hui une erreur HTTP non rattrapée tombe sur la page d’erreur générique du framework. Elle n’est pas alignée sur l’identité visuelle, elle ne distingue pas un visiteur d’un administrateur, et elle ne donne pas à l’administrateur de quoi comprendre l’incident sans ouvrir les journaux du serveur.

Les réponses JSON (`JsonApiExceptionSubscriber`) masquent le détail technique pour tout le monde, y compris `ROLE_ADMIN`. Les erreurs de téléchargement sont journalisées à part (`DownloadHttpErrorSubscriber`) sans page ni identifiant unique exposé à l’administrateur dans l’interface.

Il manque un système **centralisé** : une page adaptée à chaque code courant, une page de secours, une confidentialité absolue hors administration, un diagnostic technique complet pour l’administrateur, et une journalisation corrélée par un identifiant d’erreur.

---

## 1. Vision

> Toute erreur HTTP courante (et toute erreur inattendue) produit une page — ou une réponse API — soignée et compréhensible. Un utilisateur non administrateur n’y voit aucun détail technique. Un administrateur, reconnu **côté serveur**, y voit un diagnostic complet, horodaté, identifié, exploitable sans ouvrir les logs. Les secrets sont masqués dans tous les cas. La page reste affichable même si l’application est en panne critique.

---

## 2. Principes figés

### P1 — Un seul point d’entrée

Toutes les erreurs HTTP non converties par un contrôleur en réponse métier passent par un gestionnaire central (`framework.error_controller` + subscriber de journalisation). Pas de deuxième charte d’erreur dans un contrôleur, un subscriber ou un template isolé.

Les réponses métier déjà assumées (flash + redirect, JSON `status: error` volontaire d’un contrôleur, page maintenance) ne sont pas réécrites par cet épic. Le gestionnaire central ne s’applique qu’aux erreurs HTTP et exceptions non rattrapées, ainsi qu’aux statuts d’erreur explicitement laissés au kernel.

`DownloadHttpErrorSubscriber` continue d’écrire le canal `download`. Il ne remplace pas la page ni le diagnostic. L’identifiant d’erreur HTTP-ERR est ajouté à son contexte lorsqu’il journalise la même requête, pour pouvoir recouper les deux journaux.

### P2 — La distinction administrateur est décidée sur le serveur

Le diagnostic technique n’est construit et sérialisé que si `AuthorizationCheckerInterface::isGranted('ROLE_ADMIN')` est vrai au moment du rendu. Un paramètre d’URL, un en-tête, un cookie forgé, un flag JavaScript ou un champ de formulaire ne peuvent pas l’activer.

Le template public ne reçoit pas le diagnostic « masqué en CSS » ou dans un commentaire HTML, un attribut `data-*`, un JSON embarqué ou un script. Les clés de diagnostic sont absentes du modèle de vue.

Si le composant de sécurité est indisponible, ou si le rôle ne peut pas être vérifié, le rendu est **public**. On n’affiche jamais le diagnostic par défaut.

### P3 — Confidentialité absolue hors administration

Pour toute personne non authentifiée ou authentifiée sans `ROLE_ADMIN`, la page et la réponse API contiennent uniquement :

- le code HTTP ;
- un titre et un message clairs, rédigés pour un humain, adaptés à ce code ;
- les actions prévues pour ce code ;
- sur les erreurs serveur (5xx) et la page de secours, une **référence opaque** (l’identifiant d’erreur), sans classe, fichier, ligne, ni signification technique.

Interdit dans le HTML, le JavaScript, les en-têtes de réponse et le corps JSON : trace d’exception, chemin de fichier, nom de classe, message d’exception brut, requête SQL, nom de table, hôte, version de PHP ou de Symfony, nom du serveur, contenu de `APP_ENV` au-delà de ce que le message public dit déjà, DSN, et toute information d’infrastructure.

La référence opaque ne contient ni chemin, ni identifiant utilisateur, ni horodatage lisible. C’est un identifiant aléatoire, le même que dans le journal.

### P4 — Transparence technique maximale pour l’administrateur

Lorsque `ROLE_ADMIN` est confirmé côté serveur, le diagnostic affiché (HTML ou JSON) comprend, sans troncature de l’exception :

- le code HTTP et le message d’erreur exact ;
- l’exception complète : classe, message, et la chaîne des causes (`getPrevious()`) jusqu’au bout ;
- la stack trace intégrale de chaque maillon de cette chaîne, sans troncature ;
- l’URL et la méthode HTTP de la requête ;
- les paramètres de requête et les données utiles de la requête (query, corps parsé, attributs de route, fichiers résumés par nom, taille et type MIME) ;
- l’environnement et le contexte d’exécution (environnement applicatif, version PHP, version Symfony, locale, identifiant utilisateur, rôles) ;
- l’horodatage précis de l’erreur (date, heure, fuseau, résolution à la milliseconde) ;
- l’identifiant unique de l’erreur, identique à celui du journal ;
- la requête, les traitements et les composants impliqués (nom de route, contrôleur, frames de l’espace `App\`) ;
- toute autre information technique déjà disponible sur l’exception ou la requête et utile pour identifier l’origine (code d’exception, fichier et ligne du point de levée, en-têtes non sensibles, adresse IP, user-agent).

Ce diagnostic est la lecture de travail de l’administrateur. Il ne remplace pas le journal : il le rend inutile pour le cas courant.

### P5 — Les secrets sont masqués partout, y compris pour l’administrateur

Mots de passe, jetons, cookies, clés API, secrets, données d’authentification et équivalents sont remplacés automatiquement par un masque fixe avant tout affichage et avant toute écriture de journal.

Le masquage s’applique au message d’exception, à la stack trace (arguments de frames), aux paramètres, au corps, aux en-têtes, aux attributs et au contexte d’environnement. Il est récursif sur les tableaux et les objets normalisés.

Aucun secret ne reste en clair « parce que l’administrateur en a besoin ». L’administrateur voit la présence du champ et le masque, pas la valeur.

### P6 — Une page par code courant, et une page de secours

Chaque code listé a un titre, un message et des actions qui lui sont propres (FR et EN). Tout autre statut 4xx ou 5xx utilise la page de secours : le **vrai** code HTTP est conservé, le message est générique et sûr (famille client ou serveur), sans prétendre que c’était un 500 si ce n’en est pas un.

Une exception qui n’est pas une erreur HTTP devient un **500** et la page de secours.

### P7 — La page tient quand l’application est en panne critique

Le rendu nominal ne dépend ni de la base de données, ni du centre d’opérations, ni de la navigation connectée. Il ne réutilise pas `base.html.twig` tel quel, parce que ce layout interroge l’utilisateur, le thème et des composants métier.

Si le rendu Twig ou le conteneur échoue à son tour, une page HTML autonome, statique, en dur, est renvoyée. Elle ne contient que le message public de secours. Elle ne tente pas le diagnostic, même si la personne était administrateur : la vérification de rôle n’est plus fiable.

### P8 — Journaliser avant d’afficher

Chaque erreur prise en charge reçoit un identifiant unique **avant** le rendu. Le journal (canal dédié) contient le diagnostic déjà masqué (P5) et cet identifiant. Si le rendu de la page échoue, la ligne de journal existe quand même.

Les 5xx sont journalisées au niveau error. Les 4xx le sont au niveau info, avec le même schéma, pour qu’un 403 ou un 429 reste retrouvable par son identifiant.

### P9 — Réponses non mises en cache partagé

Toute réponse d’erreur porte `Cache-Control: private, no-store`. Une réponse administrateur ne doit pas pouvoir être réutilisée par un cache intermédiaire pour un autre visiteur.

### P10 — 418 est une page de catalogue, pas un flux produit

Le code 418 a une page dédiée, au cas où il serait renvoyé. Aucune route métier ne l’émet volontairement. Le message reste sobre et ne décrit pas l’infrastructure.

---

## 3. Périmètre

| Inclus | Exclu |
|---|---|
| Pages HTML 400, 401, 403, 404, 405, 408, 409, 413, 418, 422, 429, 500, 501, 502, 503, 504 | Réécriture des flashs et redirects métier déjà gérés dans les contrôleurs |
| Page de secours pour tout autre statut et pour l’exception inattendue | Page profiler Symfony en environnement `dev` (elle peut rester pour le développeur sur la machine de dev ; la page HTTP-ERR est celle de `prod` et de `test`) |
| Diagnostic complet réservé à `ROLE_ADMIN`, décidé côté serveur | Accès au diagnostic par un rôle moindre (`ROLE_USER`, `ROLE_SHARE_*`) |
| Masquage automatique des secrets dans la page, le JSON et les journaux | Affichage en clair d’un secret « pour debug » |
| Journal corrélé par identifiant d’erreur | Remplacement du canal `download` existant |
| Parité JSON : même politique de confidentialité et de diagnostic | Nouveau format d’erreur pour les endpoints qui répondent déjà un JSON métier explicite |
| Page de secours autonome si Twig ou le conteneur est en panne | Dépendance à la base pour afficher l’erreur |
| i18n FR / EN | Traduction d’autres locales |
| Contrats automatiques de non-fuite et de complétude admin | Consultation des fichiers de log comme parcours nominal de l’administrateur |

---

## 4. Conception cible

### 4.1 Catalogue public

Le message public ne nomme jamais la base, le framework, un fichier, un hôte ou une exception. Les actions sont des liens ou des boutons réels. « Retour » utilise l’historique du navigateur et reste disponible sans JavaScript via le lien d’accueil. « Réessayer » recharge la même URL. « Connexion » pointe vers `app_login`. « Accueil » pointe vers `app_home`.

| Code | Sens du message public | Actions |
|---|---|---|
| 400 | La requête n’a pas pu être traitée | Accueil, retour |
| 401 | Une connexion est nécessaire | Connexion, accueil |
| 403 | L’accès à cette ressource n’est pas autorisé | Accueil, retour |
| 404 | La page ou la ressource est introuvable | Accueil, retour |
| 405 | Cette action n’est pas disponible de cette façon | Accueil, retour |
| 408 | La requête a pris trop de temps | Réessayer, accueil |
| 409 | L’action entre en conflit avec l’état actuel | Retour, accueil |
| 413 | Le contenu envoyé est trop volumineux | Retour, accueil |
| 418 | La requête a reçu une réponse protocolaire sans contenu utile | Accueil |
| 422 | Les informations envoyées n’ont pas pu être acceptées | Retour, accueil |
| 429 | Trop de tentatives : il faut patienter | Accueil (pas de bouton qui relance immédiatement) |
| 500 | Un problème inattendu est survenu | Réessayer, accueil, référence opaque |
| 501 | Cette fonction n’est pas disponible | Accueil, retour |
| 502 | Le service est momentanément injoignable | Réessayer, accueil, référence opaque |
| 503 | Le service est momentanément indisponible | Réessayer, accueil, référence opaque |
| 504 | Le délai d’attente a été dépassé | Réessayer, accueil, référence opaque |
| Secours | Problème inattendu, code réel conservé s’il est connu | Réessayer, accueil, référence opaque sur la famille 5xx |

### 4.2 Page publique

Page autonome, Bootstrap 5.3, icônes Bootstrap Icons, thème clair ou sombre déjà porté par la requête quand il est connu, sinon thème clair. En-tête de marque (titre du site, icône) sur le modèle de la page maintenance, sans menu fichiers, sans centre d’opérations, sans modales.

Bloc unique : code, titre, message, actions, et référence opaque sur les 5xx. Rien d’autre dans le code source.

### 4.3 Diagnostic administrateur

Même page publique, plus un panneau technique rendu **uniquement** si le rôle a été vérifié côté serveur. Le panneau reprend chaque élément de P4, dans cet ordre, avec la stack trace en texte intégral (police monospace, pas de `substr`, pas de limite de frames).

Les frames de l’espace `App\` sont visuellement distinguées pour repérer le composant impliqué, sans retirer les frames du framework.

### 4.4 Masquage

Un composant unique normalise une valeur avant affichage et avant journalisation. Clés et motifs masqués, insensibles à la casse, sur le nom du champ **et** sur les en-têtes connus :

`password`, `passwd`, `pwd`, `secret`, `token`, `access_token`, `refresh_token`, `id_token`, `api_key`, `apikey`, `authorization`, `cookie`, `set-cookie`, `csrf`, `_csrf_token`, `remember_me`, `totp`, `otp`, `session`, `php_session`, `credentials`, `dsn`, `database_url`, `app_secret`, `private_key`, `encryption_key`.

Valeur remplacée par `[redacted]`. Un en-tête `Cookie` ou `Authorization` est masqué en entier. Les arguments de stack trace qui ressemblent à ces clés le sont aussi. `APP_SECRET` et le DSN ne sont jamais recopiés dans le contexte d’environnement.

### 4.5 Journal

Canal Monolog `http_error`. Une ligne par erreur, identifiant en tête, statut, méthode, URL, classe d’exception, message déjà masqué, stack déjà masquée, utilisateur (id et rôles seulement). Fichier de log dédié en `prod`, `dev` et `test`, sur le modèle des canaux `bug_report` et `download`.

### 4.6 API

Si le client demande JSON (`Accept: application/json` ou `X-Requested-With: XMLHttpRequest`), la même décision de rôle s’applique.

Corps non administrateur : `status`, `code`, `message` (le message public traduit), et `error_id` sur les 5xx. Aucune clé `exception`, `trace`, `file`, `previous` ou équivalent.

Corps administrateur : le même socle, plus l’objet `diagnostic` complet (P4), déjà masqué (P5).

`JsonApiExceptionSubscriber` délègue à ce contrat au lieu d’inventer un second payload. Il ne court-circuite plus les `HttpException` sans appliquer la politique HTTP-ERR.

### 4.7 Secours critique

Fichier HTML autonome, sans Twig et sans service. Le front controller, ou un filet autour du error controller, le renvoie tel quel si le rendu nominal lève à son tour. Code HTTP conservé quand il est déjà connu, sinon 500. Contenu strictement public.

### 4.8 Composants (noms cibles)

| Composant | Rôle |
|---|---|
| `App\Controller\HttpErrorController` | Error controller Symfony. Choisit la page, n’injecte le diagnostic que pour `ROLE_ADMIN` |
| `App\Service\Http\HttpErrorCatalog` | Code → titre, message, actions, famille 4xx/5xx, secours |
| `App\Service\Http\HttpErrorDiagnostics` | Assemble le diagnostic complet depuis la requête et le throwable |
| `App\Service\Http\SensitiveDataRedactor` | Masque récursif, utilisé par le diagnostic et le journal |
| `App\Service\Http\HttpErrorIdGenerator` | Identifiant opaque unique |
| `App\Service\Audit\HttpErrorLogger` | Écrit le canal `http_error` |
| `templates/http_error/error.html.twig` | Page publique + emplacement du panneau admin |
| `templates/http_error/_diagnostic.html.twig` | Panneau admin, inclus seulement si le diagnostic est non null |
| `public/http-error-fallback.html` | Secours critique |
| Clés `http_error.*` | Traductions FR et EN |

---

## 5. Stories

Ordre d’implémentation recommandé. Chaque story reprend les exigences du cahier des charges ; aucune ne les assouplit.

| Ordre | Story | Bloque |
|---|---|---|
| 1 | **US-01** — Catalogue, pages publiques, actions | US-02, US-06 |
| 2 | **US-02** — Diagnostic administrateur, garde serveur | US-03, US-05 |
| 3 | **US-03** — Masquage des secrets | US-04, US-05 |
| 4 | **US-04** — Journal et identifiant | US-07 |
| 5 | **US-05** — Parité des réponses API | US-07 |
| 6 | **US-06** — Secours en erreur critique | US-07 |
| 7 | **US-07** — Contrats de confidentialité et de complétude | — |

### US-01 — Pages publiques adaptées à chaque code

Utilisateur non administrateur (anonyme ou connecté sans `ROLE_ADMIN`).

- [x] Une page existe pour 400, 401, 403, 404, 405, 408, 409, 413, 418, 422, 429, 500, 501, 502, 503 et 504, avec un titre et un message propres à ce code, en français et en anglais.
- [x] Le message est compréhensible sans vocabulaire technique. Il ne révèle aucun détail technique, aucune trace, aucun chemin de fichier, aucune information sur le serveur, la base de données ou l’infrastructure.
- [x] Une page de secours couvre tout autre code HTTP et toute erreur inattendue. Le code réel est conservé lorsqu’il est connu. Une exception sans statut HTTP devient un 500.
- [x] La page est soignée et cohérente avec l’identité visuelle : Bootstrap, icônes, thème clair/sombre, marque du site, carte centrée du même esprit que la page maintenance. Elle ne charge pas la navigation métier ni le centre d’opérations.
- [x] Des actions pertinentes sont proposées selon le code : retour à l’accueil, réessayer, revenir à la page précédente, aller à la connexion. Le 429 ne propose pas de relancer tout de suite.
- [x] Les 5xx et la page de secours de la famille serveur affichent uniquement une référence opaque, sans expliquer ce qu’elle contient.
- [x] Le code source HTML, les scripts et les en-têtes de cette réponse ne contiennent aucune information sensible, même indirectement.
- [x] `Cache-Control: private, no-store` est présent.

### US-02 — Diagnostic complet réservé à l’administrateur

Personne connectée avec `ROLE_ADMIN`, vérification exclusivement serveur.

- [x] La décision « administrateur ou non » est prise par `isGranted('ROLE_ADMIN')` dans le error controller. Aucun contrôle uniquement frontend.
- [x] Le panneau affiche le code HTTP et le message d’erreur exact.
- [x] Le panneau affiche l’exception complète : classe, message, et chaque cause chaînée.
- [x] Le panneau affiche la stack trace intégrale de chaque maillon, sans troncature et sans limite de frames.
- [x] Le panneau affiche l’URL et la méthode HTTP.
- [x] Le panneau affiche les paramètres de requête et les données utiles (query, corps parsé, attributs de route, fichiers par nom / taille / type).
- [x] Le panneau affiche l’environnement et le contexte d’exécution (environnement, PHP, Symfony, locale, id utilisateur, rôles).
- [x] Le panneau affiche l’horodatage précis (milliseconde et fuseau).
- [x] Le panneau affiche l’identifiant unique de l’erreur, le même que celui du journal.
- [x] Le panneau identifie la requête, les traitements et les composants impliqués (route, contrôleur, frames `App\`).
- [x] Le panneau inclut les autres données techniques déjà disponibles et utiles (fichier et ligne du lever, code d’exception, en-têtes non sensibles, adresse IP, user-agent).
- [x] Un non-administrateur ne reçoit pas ce panneau : les données ne sont pas dans le modèle Twig, donc absentes du HTML, du JavaScript et de la réponse réseau.
- [x] Si le rôle ne peut pas être vérifié, le diagnostic n’est pas produit.

### US-03 — Masquage automatique des données sensibles

Tous les publics, y compris l’administrateur, et tous les canaux (page, JSON, journal).

- [x] Mots de passe, jetons, cookies, clés API, secrets, données d’authentification et champs équivalents (P5, liste du §4.4) sont remplacés par `[redacted]` avant rendu et avant journalisation.
- [x] Le masquage est récursif (tableaux, objets normalisés, causes chaînées, arguments de stack).
- [x] `Cookie`, `Authorization`, `APP_SECRET` et le DSN ne sortent jamais en clair.
- [x] Le masquage ne retire pas le reste du diagnostic : l’administrateur voit encore la structure, les clés et les valeurs non sensibles.

### US-04 — Journalisation serveur et identifiant unique

- [x] Chaque erreur gérée par le système reçoit un identifiant opaque unique avant le rendu.
- [x] Une ligne est écrite sur le canal `http_error`, avec cet identifiant, le statut, la méthode, l’URL, la classe, le message masqué et la stack masquée.
- [x] Les 5xx sont au niveau error, les 4xx au niveau info.
- [x] La ligne est écrite même si le rendu de la page échoue ensuite.
- [x] L’identifiant affiché à l’administrateur est celui de la ligne de journal, pour retrouver l’entrée sans fouiller à l’aveugle.
- [x] Le subscriber de téléchargement existant n’est pas retiré ; l’identifiant HTTP-ERR est ajouté à son contexte quand les deux voient la même requête.

### US-05 — Même politique sur les réponses API

- [x] Une requête qui attend du JSON reçoit du JSON, avec le même code HTTP, pas une page HTML.
- [x] Le corps non administrateur ne contient que le statut, le code, le message public et, sur les 5xx, l’identifiant opaque. Pas de trace, pas de classe, pas de fichier, pas de détail d’infrastructure.
- [x] Le corps administrateur ajoute le diagnostic complet de US-02, déjà masqué par US-03.
- [x] La garde est serveur. Inspecter la requête réseau d’un non-administrateur ne révèle pas le diagnostic.
- [x] `JsonApiExceptionSubscriber` utilise ce contrat et n’émet plus un payload parallèle sans identifiant ni diagnostic admin.

### US-06 — La page fonctionne encore en erreur critique

- [x] Le rendu nominal ne lit pas la base et n’étend pas le layout métier complet.
- [x] Si le error controller ou Twig lève à son tour, la réponse est `public/http-error-fallback.html` (ou équivalent inline servi depuis le front controller).
- [x] Cette réponse de secours reste publique : aucun diagnostic, même pour un administrateur, tant que le rôle ne peut plus être vérifié de façon fiable.
- [x] Le code HTTP reste celui de l’erreur d’origine quand il est connu, sinon 500.
- [x] US-04 a déjà journalisé l’erreur primaire avant cet échec de rendu.

### US-07 — Contrats automatiques

- [x] Contrat fonctionnel : pour chaque code du catalogue, un non-administrateur reçoit la page correspondante, le bon message, les bonnes actions, et le code source ne contient aucune des chaînes interdites (classe d’exception de test, chemin `src/`, `Stack trace`, DSN, jeton de test).
- [x] Contrat fonctionnel : le même scénario avec `ROLE_ADMIN` contient la classe, le message exact, la stack intégrale, l’URL, la méthode, l’identifiant, l’horodatage et le contrôleur.
- [x] Contrat unitaire du redacteur : chaque clé sensible de la liste §4.4 sort en `[redacted]`, y compris imbriquée et dans un en-tête `Authorization`.
- [x] Contrat JSON : le payload non administrateur n’a pas de clé `diagnostic` ; le payload admin l’a, et le secret de test y est masqué.
- [x] Contrat de repli : un error controller qui lève produit la page autonome, sans fragment de l’exception secondaire.
- [x] Les contrats existants de `DownloadHttpErrorSubscriber` restent verts.

---

## 6. Matrice scénarios

| Scénario | Attendu |
|---|---|
| Visiteur anonyme, URL inconnue | Page 404 publique, accueil et retour, zéro détail technique dans le HTML |
| Utilisateur connecté non admin, accès interdit | Page 403 publique, pas de panneau, pas de trace dans la réponse |
| Administrateur, exception 500 avec cause chaînée | Page 500 + diagnostic complet, stack des deux maillons, identifiant, horodatage |
| Administrateur, query `token` et en-tête `Authorization` | Diagnostic présent, valeurs `[redacted]` |
| Non-admin, `Accept: application/json` | JSON public uniquement |
| Admin, même requête JSON | JSON + `diagnostic` masqué |
| Code 415 (hors catalogue) | Page de secours, statut 415, message générique sûr |
| Exception hors `HttpException` | 500, page de secours, journal error |
| Twig en panne pendant le rendu d’erreur | HTML autonome public, journal de l’erreur primaire déjà écrit |
| Rôle impossible à vérifier | Page publique, jamais le diagnostic |
| 418 renvoyé par un test | Page 418 dédiée, sobre |
| Erreur sur une route de téléchargement | Page ou JSON HTTP-ERR + ligne `download` existante enrichie de l’identifiant |

---

## 7. Hors scope

- Traduire le message brut de l’exception pour l’administrateur (il voit le message exact, pas une réécriture).
- Masquer l’identifiant utilisateur ou les rôles dans le diagnostic admin (ce ne sont pas des secrets d’authentification).
- Remplacer les pages d’erreur du profiler en `dev`.
- Un écran d’administration qui liste l’historique des erreurs (l’identifiant suffit à ouvrir le journal).
- Émettre volontairement un 418 depuis une route métier.
- Modifier le wording des erreurs métier déjà renvoyées en flash ou en JSON explicite par un contrôleur.

---

## 8. Dépendances techniques (code actuel)

| Composant | Rôle pour cet épic |
|---|---|
| `config/packages/framework.yaml` | Point où brancher `error_controller` |
| `config/packages/security.yaml` | `ROLE_ADMIN` est la seule porte du diagnostic |
| `config/packages/monolog.yaml` | Ajouter le canal `http_error` sur le modèle `bug_report` |
| `src/EventSubscriber/JsonApiExceptionSubscriber.php` | À aligner sur le contrat JSON (US-05), sans second format |
| `src/EventSubscriber/DownloadHttpErrorSubscriber.php` | Conservé ; reçoit l’identifiant HTTP-ERR |
| `templates/maintenance/index.html.twig` | Référence visuelle d’une page autonome de marque |
| `templates/base.html.twig` | À ne pas étendre : trop de dépendances métier |
| `HomeController` `app_home`, `SecurityUiController` `app_login` | Cibles des actions Accueil et Connexion |

---

## 9. Definition of Done (épic)

- [x] Les sept stories cochées.
- [x] Entrée **HTTP-ERR** dans [`docs/epics/README.md`](./README.md).
- [x] Un administrateur identifie classe, message, cause, stack intégrale, requête et identifiant de journal depuis la page, sans ouvrir les logs pour le cas courant.
- [x] Un non-administrateur, en lisant le HTML, le JavaScript ou la réponse API, n’obtient aucun de ces éléments.
- [x] Aucun mot de passe, jeton, cookie, clé ou secret n’apparaît en clair, y compris dans le diagnostic administrateur.
- [x] La page de secours autonome répond encore lorsque le rendu Twig échoue.
