# Routify 1.3.0 — Stack `ai` pour les serveurs MCP de `laravel/mcp` : spécification de conception

**Date** : 2026-12-16
**Branche** : `feature/1.3-mcp-ai-stack`
**Version cible** : 1.3.0 (mineure, rétrocompatible)
**ADR associé** : 0018 (à rédiger) — stack `ai` et contrôles MCP du doctor

## 1. Pourquoi

Le package officiel `laravel/mcp` permet d'exposer des serveurs MCP depuis une application
Laravel. Ils se déclarent dans `routes/ai.php` (publié par
`php artisan vendor:publish --tag=ai-routes`) :

```php
use Laravel\Mcp\Facades\Mcp;

Mcp::web('/mcp/weather', WeatherServer::class);   // serveur HTTP
Mcp::local('weather', WeatherServer::class);      // serveur stdio, lancé par artisan mcp:start
```

`McpServiceProvider::registerRoutes()` charge ce fichier ainsi :

```php
$path = base_path('routes/ai.php');
if (! file_exists($path)) return;
if (! $this->app->runningInConsole() && $this->app->routesAreCached()) return;
Route::group([], $path);
```

Ce qu'on en retient :

1. **Un seul fichier, à un chemin fixe.** Il n'existe aucune clé de config pour le changer. Une
   application découpée en modules ne peut pas ranger les serveurs MCP d'un module à côté de ses
   autres routes.
2. **`Mcp::web()` enregistre trois routes Laravel classiques** sans nom : `POST` (le serveur), plus
   `GET` et `DELETE` qui répondent 405. Ces routes portent leurs propres middlewares
   (`ValidateOrigin`, `ReorderJsonAccept`, `ValidateMcpHeaders`, `AddWwwAuthenticateHeader`). La
   méthode retourne seulement la route `POST` : un `->middleware()` chaîné ne s'applique qu'à elle.
3. **`Mcp::local()` n'enregistre aucune route.** Il range une closure dans le tableau
   `$localServers` du singleton `Registrar`, indexé par handle. `mcp:start <handle>` la retrouve
   dans le même processus : le fichier doit donc être chargé **en console**.
4. **Le fichier est chargé sans attribut de groupe** : ni middleware, ni préfixe, ni nom.

Pour Routify, un fichier `ai.php` est donc un fichier de routes du contexte `http`. Une stack
personnalisée marche déjà avec la 1.2. En revanche, plusieurs pièges ne sont signalés nulle part :

- un middleware `web` sur la stack : la vérification CSRF rejette le `POST` du client MCP (419) ;
- un préfixe de nom sur la stack : les trois routes sans nom reçoivent toutes ce préfixe comme nom ;
- un fichier qui ne contient que des `Mcp::local()` : `routify:doctor` lève `file_without_routes`
  à tort ;
- deux modules qui déclarent le même handle local : le second écrase le premier sans prévenir ;
- `routes/ai.php` placé sous un `paths[]` : il est chargé deux fois, par `laravel/mcp` et par
  Routify ;
- `'pattern' => 'ai*.php'` attrape aussi `airlines.php` ou `airport.php`.

## 2. Périmètre

| # | Livrable |
|---|----------|
| A | Stack `ai` par défaut dans `config/routify.php`, activée seulement si `laravel/mcp` est installé |
| B | Contrôles MCP dans `routify:doctor` (cinq nouveaux codes) |
| C | Documentation : README, guide et skill Boost, CHANGELOG, `suggest` dans `composer.json` |

Hors périmètre :

- un nouveau contexte de stack (`mcp`) : le contexte `http` suffit ;
- remplacer ou désactiver le chargement de `routes/ai.php` par `laravel/mcp` ;
- un générateur de serveur MCP (`make:mcp-server` existe déjà dans `laravel/mcp`) ;
- la gestion du cache de routes Laravel (`route:cache`) : le comportement de Routify ne change pas.

## 3. A — Stack `ai` par défaut

Ajout dans `config/routify.php`, après `channels` :

```php
'ai' => [
    'enabled' => class_exists(\Laravel\Mcp\Server\Registrar::class),
    'pattern' => 'ai.php',
    'middleware' => [],
    'prefix' => null,
    'name' => null,
    'domain' => null,
],
```

Choix et raisons :

- **`enabled` dépend de la présence du package.** Sans `laravel/mcp`, un fichier `ai.php` lèverait
  `Class "Laravel\Mcp\Facades\Mcp" not found` au boot. La valeur se calcule à la lecture de la
  config ; elle est figée par `config:cache`, ce qui convient (installer un package impose de
  toute façon de régénérer le cache).
- **`pattern` exact `ai.php`** plutôt que `ai*.php`, pour ne pas charger `airlines.php`. La
  convention par dossier (`Routes/ai/*.php`) reste active comme pour toute stack.
- **`middleware => []`** : `laravel/mcp` pose déjà ses middlewares ; `web` casserait le `POST`
  (CSRF), `api` ajouterait du throttling non voulu. L'authentification se chaîne dans le fichier :
  `Mcp::web(...)->middleware('auth:sanctum')`.
- **`name => null`** : un préfixe de nom donnerait le même nom aux trois routes de chaque serveur.
- **`prefix => null`** : les URI restent celles écrites dans le fichier, comme avec `routes/ai.php`.
  Un préfixe reste possible (par exemple `mcp`) et ne casse rien.
- **Contexte `http` par défaut** : aucun changement dans `StackConfig::resolveContext()`.

`StackConfig`, `StackRouteRegistrar` et `RoutifyManager` ne changent pas. Les applications qui ont
déjà publié `config/routify.php` ne reçoivent pas la stack : elles l'ajoutent à la main (note dans
le CHANGELOG et le README).

**Chargement en console.** Routify découvre ses stacks au boot, y compris en console (sauf pendant
ses propres commandes de réparation, `RoutifyServiceProvider` ligne 77). Les `Mcp::local()` sont
donc enregistrés quand `artisan mcp:start` s'exécute. Un test d'intégration le vérifie (§6).

## 4. B — Contrôles MCP dans `routify:doctor`

Tous les contrôles ci-dessous ne s'exécutent que si `laravel/mcp` est installé, sauf
`mcp_package_missing`. Ils portent sur **toutes** les stacks `http`, pas seulement sur `ai` : une
équipe peut appeler sa stack autrement.

### 4.1 Isoler le `Registrar` pendant l'inspection

`Doctor::inspectHttpFile()` charge chaque fichier dans un routeur isolé en remplaçant la façade
`Route` (`Route::swap`). Il fait de même pour `laravel/mcp` : pour toute la durée de `diagnose()`,
il lie un `Registrar` neuf dans le conteneur et remplace la façade `Mcp`, puis restaure les
originaux dans un `finally`. Ainsi :

- l'inspection n'écrase pas les serveurs locaux déjà enregistrés par l'application ;
- le doctor sait quels handles locaux chaque fichier a ajoutés, en comparant
  `Registrar::servers()` avant et après le chargement du fichier.

`inspectHttpFile()` mémorise, par fichier, les handles locaux ajoutés et les détecte même quand
le fichier n'enregistre aucune route.

### 4.2 Nouveaux codes

| Code | Niveau | Déclencheur | Correction proposée |
|------|--------|-------------|---------------------|
| `mcp_route_behind_web` | error | une route MCP (sa liste de middlewares contient `ValidateMcpHeaders`) est chargée par une stack dont le middleware contient `web` | retirer `web` de la stack, ou déplacer le fichier dans la stack `ai` |
| `mcp_route_named_by_stack` | warning | une route MCP reçoit un nom qui vaut exactement le préfixe de nom de sa stack | mettre `name => null` sur la stack |
| `mcp_local_handle_duplicate` | error | deux fichiers déclarent le même handle `Mcp::local()` | renommer un des handles |
| `mcp_routes_file_double_loaded` | error | un fichier découvert par Routify a le même chemin réel que `base_path('routes/ai.php')` | retirer `routes/` de `paths[]`, ou déplacer le fichier |
| `mcp_package_missing` | error | une stack activée charge un fichier qui appelle `Mcp::` alors que `laravel/mcp` est absent | `composer require laravel/mcp`, ou désactiver la stack |

Détails :

- **Fichier sans route mais avec des serveurs locaux.** `file_without_routes` n'est plus levé
  quand le fichier a ajouté au moins un handle local.
- **`mcp_package_missing`** se détecte sur l'exception de chargement : si `file_load_failed` porte
  un message `Class "Laravel\Mcp\...` not found`, le doctor émet `mcp_package_missing` à la place,
  avec la même stack et le même fichier.
- **`mcp_route_named_by_stack`** est un cas particulier de `duplicate_route_name` (déjà levé) : le
  doctor n'émet que le code MCP pour ces routes, pour ne pas signaler deux fois le même problème.
- Ordre des findings : les codes MCP suivent `duplicate_route_name` et `route_shadowed`, avant les
  contrôles du cache.

## 5. C — Documentation

- **README** : section « Serveurs MCP (`laravel/mcp`) » — stack `ai`, exemple de module,
  authentification chaînée, avertissement sur `routes/ai.php` et `paths[]`, ajout manuel pour une
  config déjà publiée.
- **`resources/boost/skills/laravel-routify-development/`** :
  - `references/routify-guide.md` : les cinq nouveaux codes dans le tableau du doctor ;
  - `references/recipes.md` : recette « Serveur MCP dans un module » ;
  - `SKILL.md` : la stack `ai` dans « Choosing the placement », et dans « Common mistakes » le
    middleware `web` et le `->middleware()` chaîné qui ne couvre que le `POST`.
- **`composer.json`** : `"suggest": { "laravel/mcp": "Discover MCP servers (ai.php) in every module" }`.
- **CHANGELOG** : entrée 1.3.0.
- **ADR 0018** : la stack `ai` reste en contexte `http` ; les contrôles MCP du doctor portent sur
  toutes les stacks.

## 6. Tests

- **Stack par défaut** : `ai` est présente, en contexte `http`, sans middleware, préfixe ni nom ;
  `enabled` suit `class_exists`.
- **Découverte** : `Modules/Billing/Routes/ai.php` et `Modules/Billing/Routes/ai/tools.php` sont
  chargés ; `airlines.php` ne l'est pas.
- **Intégration `laravel/mcp`** (si le package est installable sur la matrice, sinon tests ignorés
  avec `skip` quand la classe est absente) :
  - `Mcp::web()` dans un fichier de module produit les routes `POST/GET/DELETE` attendues ;
  - `Mcp::local()` dans un fichier de module est retrouvé par
    `Registrar::getLocalServer($handle)` en console.
- **Doctor** : un test par code, plus :
  - un fichier ne contenant que `Mcp::local()` ne lève pas `file_without_routes` ;
  - après `diagnose()`, le `Registrar` et la façade `Mcp` de l'application sont restaurés.

## 7. Risques et questions ouvertes

1. **Compatibilité de `laravel/mcp` avec la matrice** (Laravel 11 à 13). À vérifier avant
   d'ajouter le package en `require-dev`. S'il ne s'installe pas sur Laravel 11, les tests
   d'intégration sont ignorés sur cette version.
2. **API interne du `Registrar`.** `servers()` et `getLocalServer()` ont été lus dans le code
   actuel de `laravel/mcp` mais ne sont pas un contrat documenté. Le doctor doit dégrader
   proprement (pas de contrôle des handles) si ces méthodes changent.
3. **Dossier `ai` utilisé pour autre chose.** La convention par dossier charge tout fichier PHP
   sous un segment `ai` (par exemple `Modules/Chat/Services/ai/Prompt.php`). C'est vrai pour toute
   stack depuis la 1.1 ; `file_without_routes` le signale déjà. À mentionner dans le README.
4. **Cache de routes Laravel.** Routify ne consulte pas `routesAreCached()`. Les routes
   `Mcp::web()` ont une closure pour action ; `route:cache` doit pouvoir la sérialiser
   (`laravel/serializable-closure`). Pas de changement prévu, mais un test manuel `route:cache` +
   requête MCP + `mcp:start` est à faire avant la release.
