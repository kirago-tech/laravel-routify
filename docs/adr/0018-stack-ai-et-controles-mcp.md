# ADR-0018 — Stack `ai` pour les serveurs MCP et contrôles MCP du doctor

**Statut** : Accepté
**Date** : 2026-12-16

## Contexte

Le package officiel `laravel/mcp` déclare ses serveurs dans un seul fichier, `routes/ai.php`,
chargé par `McpServiceProvider` sans aucun attribut de groupe. Une application découpée en
modules ne peut pas ranger les serveurs MCP d'un module à côté de ses autres routes.

Deux façons de déclarer un serveur :

- `Mcp::web($uri, $server)` enregistre trois routes Laravel sans nom (`POST` pour le serveur,
  `GET` et `DELETE` qui répondent 405), avec leurs propres middlewares (`ValidateOrigin`,
  `ValidateMcpHeaders`…). Il ne retourne que la route `POST`.
- `Mcp::local($handle, $server)` n'enregistre aucune route : il range le serveur dans le
  singleton `Registrar`, où `artisan mcp:start <handle>` le retrouve dans le même processus.

Un fichier `ai.php` est donc un fichier de routes `http` ordinaire, mais il a ses pièges :
un middleware `web` (CSRF → 419), un préfixe de nom (les trois routes reçoivent le même nom),
deux modules avec le même handle local (le second écrase le premier), `routes/ai.php` placé sous
`paths[]` (chargé deux fois), et un fichier sans route mais avec des serveurs locaux, que le
doctor prenait pour un fichier vide.

Pendant l'implémentation, nous avons aussi constaté qu'une stack `http` sans aucun attribut
plantait : `StackRouteRegistrar` appelait `Router::group($file)`, qui attend un tableau
d'attributs en premier argument. La stack `ai` est exactement ce cas.

## Décision

1. **Une stack `ai` par défaut**, en contexte `http`, activée seulement si `laravel/mcp` est
   installé :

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

   Le motif exact `ai.php` (et non `ai*.php`) évite de charger `airlines.php`. Aucun middleware,
   préfixe ni nom : `laravel/mcp` pose ses propres middlewares, et l'authentification se chaîne
   sur `Mcp::web()` dans le fichier. Aucun nouveau contexte (`mcp`) : le contexte `http` suffit,
   y compris pour `Mcp::local()`, puisque Routify charge ses stacks au boot en console.

2. **`StackRouteRegistrar` appelle `Router::group([], $file)`** quand la stack n'a aucun
   attribut.

3. **Le doctor isole le `Registrar`** comme il isole déjà le routeur : pour chaque fichier, il
   lie un `Registrar` neuf (`Mcp::swap()`), charge le fichier, lit ses handles locaux dans
   `servers()`, puis remet la racine d'origine de la façade. Un `Registrar` par fichier donne
   directement les handles du fichier, sans comparer d'états avant et après.

4. **Cinq codes de doctor**, sur **toutes** les stacks `http` (une équipe peut nommer sa stack
   autrement) : `mcp_route_behind_web`, `mcp_route_named_by_stack`,
   `mcp_local_handle_duplicate`, `mcp_routes_file_double_loaded`, `mcp_package_missing`. Une
   route est « MCP » quand sa liste de middlewares contient `ValidateMcpHeaders` ; les routes
   `GET` et `DELETE` de même URI dans le même fichier le sont aussi. `mcp_route_named_by_stack`
   remplace `duplicate_route_name` pour ces routes, pour ne pas signaler deux fois le même
   problème.

## Alternatives envisagées

- **Un contexte `mcp`** qui appellerait `require` sans `Route::group()` : rien ne le justifie,
  `Route::group()` sans attribut est neutre pour `Mcp::web()` comme pour `Mcp::local()`.
- **Désactiver le chargement de `routes/ai.php` par `laravel/mcp`** : impossible sans toucher à
  son provider, et inutile ; le doctor signale le double chargement.
- **Un `Registrar` unique pour tout `diagnose()`**, avec une comparaison de `servers()` avant et
  après chaque fichier (option de la spécification) : plus de code pour le même résultat.
- **Contrôles limités à la stack nommée `ai`** : les pièges viennent du contenu des fichiers, pas
  du nom de la stack.

## Conséquences

- ✅ Les serveurs MCP d'un module vivent dans le module, sans entrée dans `routes/ai.php`.
- ✅ Les pièges connus sont signalés par `routify:doctor`, donc par la CI avec `--strict`.
- ✅ Les stacks `http` personnalisées sans attribut fonctionnent (correction d'un bug de la 1.2).
- ⚠️ `servers()` n'est pas un contrat documenté de `laravel/mcp` : si la méthode disparaît, le
  doctor saute le contrôle des handles au lieu d'échouer.
- ⚠️ `laravel/mcp` 1.2+ exige Laravel 12.41 ; en `require-dev` (`^1.0`), la matrice Laravel 11
  résout la 1.0 ou la 1.1, et `prefer-lowest` relève le plancher de test à 11.45.3 et 12.41.1.
- 📝 Une application qui a publié `config/routify.php` avant la 1.3 n'a pas la stack `ai` :
  elle l'ajoute à la main.
- 📝 `enabled` est calculé à la lecture de la config et figé par `config:cache` : installer
  `laravel/mcp` impose de régénérer ce cache, ce qui est déjà le cas.
