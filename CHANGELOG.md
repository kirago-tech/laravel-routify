# Changelog

All notable changes to `kirago/laravel-routify` are documented here.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- **`ai` stack for the MCP servers of `laravel/mcp`.** Declare `Mcp::web()` and
  `Mcp::local()` servers in a module's `Routes/ai.php` or `Routes/ai/*.php`
  instead of the single `routes/ai.php`. The stack is an `http` stack with no
  middleware, prefix nor name, matches `ai.php` exactly (not `airlines.php`),
  and is enabled only when `laravel/mcp` is installed. Local servers are
  registered in console, so `php artisan mcp:start <handle>` finds them.
- **`routify:doctor` — MCP checks**, on every `http` stack, when `laravel/mcp`
  is installed:
  - `mcp_route_behind_web` (error): an MCP server is loaded by a stack with the
    `web` middleware, whose CSRF check rejects every MCP request (419);
  - `mcp_route_named_by_stack` (warning): the three routes of an `Mcp::web()`
    server get the stack name prefix as their name (reported instead of
    `duplicate_route_name`);
  - `mcp_local_handle_duplicate` (error): two files declare the same
    `Mcp::local()` handle, and only the last one is kept;
  - `mcp_routes_file_double_loaded` (error): Routify discovers
    `routes/ai.php`, which `laravel/mcp` already loads;
  - `mcp_package_missing` (error, replaces `file_load_failed`): a file calls
    `Mcp::` while `laravel/mcp` is not installed.
- `composer.json` suggests `laravel/mcp`.

### Changed

- `routify:doctor` no longer reports `file_without_routes` for a file that only
  declares `Mcp::local()` servers.
- `routify:doctor` isolates the `laravel/mcp` registrar while it loads route
  files: the MCP servers of the application are never modified.

### Fixed

- An `http` stack with no middleware, prefix, name nor domain crashed when
  loading its files (`Router::group()` received the file path as attributes).

### Upgrade notes

- An application that published `config/routify.php` before 1.3 has no `ai`
  stack: copy the entry from the package config into `stacks`.
- Do not list `base_path('routes')` in `routify.paths`: `laravel/mcp` already
  loads `routes/ai.php`.

## [1.2.2] - 2026-12-07

### Changed

- **Boost skill renamed `routify-development` → `laravel-routify-development`.**
  The folder moved to `resources/boost/skills/laravel-routify-development/`,
  following the naming convention of Laravel packages that ship a skill. The
  content is unchanged. The skill is also listed under this name on
  [skills.sh](https://skills.sh).

### Upgrade notes

- Run `php artisan boost:update` to get the renamed skill. If the old
  `routify-development` folder is still present in your agent's skills
  directory (`.claude/skills`, `.cursor/skills`, …), delete it so the agent
  does not load the same instructions twice.
- To install the skill without Boost:
  `npx skills add kirago-tech/laravel-routify --skill laravel-routify-development`.

## [1.2.1] - 2026-12-01

### Added

- **`routify:doctor` — `stack_attribute_repeated`** (warning): a route file
  re-applies its stack's middleware, URL prefix (`api/api/...`) or route-name
  prefix (`api.api....`). One finding per file, grouped by kind.
- **`routify:doctor` — `route_shadowed`** (warning): a route can never be
  reached because an earlier one answers the same method and URI first — a
  domain-less route, a route on the same domain, a wildcard domain
  (`{tenant}.example.com`) registered before a fixed one (`admin.example.com`),
  or a parameterised URI (`/{slug}`, `orders/{order}`) registered before a
  fixed one (`/plans`, `orders/create`), constraints included. Fallback routes
  are ignored.

### Changed

- **`laravel-routify-development` skill rewritten.** It now teaches the agent to
  choose a placement (existing stack, in-file middleware, `withoutMiddleware()`
  or a new stack), to probe the target URL before writing, to order stacks
  so none shadows another, and to ask the
  developer before critical decisions (stack changes, new hosts or guards,
  catch-alls, moved URLs). New references: `stack-design.md` (designing a
  stack) and `recipes.md` (webhooks, catch-all slugs, API versions, localized
  URLs, sub-domain portals, feature-gated routes, conditional loading, package
  routes, tests). The guide lists every `routify:doctor` code.
- The Boost guideline asks the agent to propose stack changes to the
  developer instead of making them.

## [1.2.0] - 2026-12-01

### Added

- **Laravel Boost resources.** `resources/boost/guidelines/core.blade.php`
  and the `laravel-routify-development` skill teach AI coding agents where to put
  route files and what never to repeat. The skill reads the live
  configuration through `routify:list --json` instead of embedding it.
  See `docs/adr/0017-surface-pour-agents-ia.md`.
- **`routify:list --json`** — machine-readable state under a versioned
  schema (`"schema": 1`): paths, every stack with its middleware, prefixes,
  domain and context, and each file with `matched_by`
  (`pattern` | `folder` | `both`).
- **`routify:doctor`** (`--json`, `--strict`) — diagnoses missing paths,
  invalid or empty stacks, route files that register no route or fail to
  load, duplicate route names, and a stale, cold or production-disabled
  cache. Exits `1` on errors (and on warnings with `--strict`). Files are
  loaded into an isolated router.
- **`routify.cache.validate`** (`auto` | `signature` | `none`, default
  `auto`, env `ROUTIFY_CACHE_VALIDATE`) — the cache now notices **added**
  and renamed files by comparing a fingerprint of the scanned tree. `auto`
  skips the check in production, runs it once per process in tests and on
  every request elsewhere. See `docs/adr/0015-cache-valide-par-signature-arborescence.md`.

### Changed

- **One filesystem scan per path.** `FilesystemRouteDiscoverer` builds one
  inventory per base path and filters it for every stack and both discovery
  modes, instead of one Finder walk per stack and mode (16 walks → 1 on an
  8-stack application). Results are unchanged. See
  `docs/adr/0016-inventaire-unique-par-chemin.md`.
- **Cache entry format.** Entries are now `['files' => [...], 'signature' => ?string]`.
  1.1 entries are detected and rewritten on first read; no action needed.
  Code that seeds the discovery cache directly must use the new format.
- `routify:list --stack=<unknown>` now fails with exit code `1` instead of
  silently listing nothing.
- Internal: the route-group registration of `RoutifyManager` moved to
  `Support\StackRouteRegistrar` (no behaviour change).

## [1.1.1] - 2026-05-27

### Fixed

- **Stale-cache lockout.** When the discovery cache referenced a route file
  that had since been renamed or deleted (e.g. after a 1.0 → 1.1 file-layout
  migration), the next boot tried to `require()` the missing path and crashed
  with `Failed to open stream` — and because boot crashed, `routify:clear`
  itself became unreachable, locking the operator out of the only command
  that could fix the state. Three independent safeguards now prevent this:
  - `CachedRouteDiscoverer` validates every cached path on read; an entry
    that lists at least one missing file is forgotten and the inner
    discoverer is consulted again. The cache is now self-healing.
  - `RoutifyManager::loadStack()` skips any path that does not exist on
    disk instead of letting Laravel's `require()` blow up the bootstrap.
  - `RoutifyServiceProvider::boot()` no longer triggers auto-discovery when
    the running Artisan command is `routify:*`, so the recovery commands
    stay reachable even if the discovery state is otherwise corrupt.

### Changed

- **Cache read contract.** `CachedRouteDiscoverer::discover()` and
  `discoverInFolder()` no longer return cached paths blindly: every path is
  validated against the disk via `is_file()` before the cached value is
  honoured. The hit-path cost is `O(n)` `is_file()` calls, negligible
  compared with the full Symfony Finder scan a miss would trigger.
  Custom code that seeded the discovery cache with synthetic paths for
  tests must seed real files instead. See `docs/adr/0014-cache-auto-heal.md`.

## [1.1.0] - 2026-05-26

### Added

- **Folder-based discovery.** A `.php` file under a `paths[]` directory whose
  relative path contains a segment exactly named after a stack key (e.g.
  `api/`, `web/`, `admin/`) is now discovered for that stack — at any depth.
  Filename-based patterns (`api*.php`, `web*.php`, …) continue to work
  unchanged; the two modes coexist, and a file matched by both is registered
  exactly once. Dropping `routes/api/billing.php` is enough — no rename
  required. See `docs/adr/0013-decouverte-par-dossier.md`.
- `RouteDiscoverer::discoverInFolder(string $basePath, string $folderName)`
  contract method, implemented by `FilesystemRouteDiscoverer` (segment-exact
  match, alphabetically sorted, empty array when `$basePath` is missing) and
  `CachedRouteDiscoverer` (namespaced cache keys via the new
  `folderCacheKey()` helper — no collision with pattern cache keys).
- `routify:list` rows now include folder-discovered files with `(by-folder)`
  in the Pattern column. `routify:cache` warms folder cache entries.
  `routify:clear` forgets them. `routify:optimize` is therefore complete
  without any signature change.

### Changed

- `StackConfig::$pattern` becomes nullable (`?string`). A stack can now be
  declared without `pattern` and rely entirely on the folder convention.
  `StackConfig::fromArray()` no longer throws when `pattern` is missing or an
  empty string — both are normalised to `null`. A non-string `pattern` still
  throws (`InvalidConfigurationException`). This is a *relaxation* of an
  existing guard, not a breaking change: every v1.0 config remains valid.

### Compatibility

- **Strict superset guarantee.** For any v1.0 configuration `C`,
  `files_loaded_by_v1.1(C) ⊇ files_loaded_by_v1.0(C)`. Every glob pattern
  configured in v1.0 (`web*.php`, `api*.php`, custom `*api*.php` …) continues
  to work identically. The v1.0 Pest suite passes unchanged.
- **Behavior notice.** A folder *under a scanned `paths[]`* whose name
  matches a declared stack key (`api/`, `web/`, …) and which contains
  non-route `.php` files will see those files newly discovered as routes.
  If you have non-route PHP under such folders, either narrow your `paths`
  config or rename the folders. This is the only case where v1.1 loads a
  file v1.0 did not.

### Requirements

- PHP `^8.2` (PHP 8.5 added to the CI matrix).
- Laravel `^11.0 || ^12.0 || ^13.0`.
- Testbench `^9.0 || ^10.0 || ^11.0` (dev).
- Symfony Finder `^7.0 || ^8.0`.

## [1.0.0] - 2026-04-26

### Added

- `Routify` facade exposing `discover()`, `discoverWeb()`, `discoverApi()`,
  `discoverConsole()`, `discoverChannels()` and `for()`.
- `RoutifyManager` orchestrator wiring the discoverer, the configured stacks
  and the route registrar; bypasses `Route::group()` for the `console` and
  `channels` stacks (`require_once` into the right context) and refreshes the
  route name lookup so `Route::has()` / `route()` see chained `->name()` calls.
- `RouteStackBuilder` fluent builder driven by a small `StackLoader` contract,
  with `in()`, `withPrefix()`, `withName()`, `withDomain()`, `withMiddleware()`,
  `matching()` and a terminal `load()`.
- `StackConfig` value object (`final readonly`) with a strict
  `fromArray()` factory and immutable witherers.
- `FilesystemRouteDiscoverer` backed by Symfony Finder, with an explicit
  base-path guard that throws `RoutifyException` instead of leaking
  `DirectoryNotFoundException`.
- `CachedRouteDiscoverer` decorator using `rememberForever` and a hashed key
  per `(basePath, pattern)` pair to avoid stack-to-stack collisions.
- `routify:list`, `routify:cache` and `routify:clear` Artisan commands.
- `RoutifyServiceProvider` merging the package config, registering the
  manager singleton, wiring the cache decorator on demand, publishing the
  config under the `routify-config` tag and triggering automatic discovery
  on boot when configured.
- `docs/adr/` directory holding twelve French-language Architecture Decision
  Records covering every structural choice shipped with 1.0.0: layered
  architecture, Symfony Finder, configurable glob patterns and stacks,
  console/channels bypass, decorator-based cache with hashed keys,
  `final readonly` value objects, extracted `StackLoader` contract, the
  `refreshNameLookups()` workaround, opt-in auto-discovery, explicit
  exception policy, the three Artisan commands and Git-tag versioning.
  Plus an index README and a 0000 template for future ADRs.
- 46 tests / 115 assertions across unit (Discovery, Support) and Feature
  (Discovery, Facade, FluentBuilder, Commands, Cache) suites via Orchestra
  Testbench and Pest 3.

### Requirements

- PHP `^8.2`
- Laravel `^11.0 || ^12.0 || ^13.0`

[Unreleased]: https://github.com/kirago-tech/laravel-routify/compare/v1.2.2...HEAD
[1.2.2]: https://github.com/kirago-tech/laravel-routify/compare/v1.2.1...v1.2.2
[1.2.1]: https://github.com/kirago-tech/laravel-routify/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/kirago-tech/laravel-routify/releases/tag/v1.2.0
[1.1.1]: https://github.com/kirago-tech/laravel-routify/releases/tag/v1.1.1
[1.1.0]: https://github.com/kirago-tech/laravel-routify/releases/tag/v1.1.0
[1.0.0]: https://github.com/kirago-tech/laravel-routify/releases/tag/v1.0.0