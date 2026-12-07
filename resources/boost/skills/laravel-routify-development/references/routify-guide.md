# Routify Guide

## Discovery modes
A file belongs to a stack in two ways; both are always active and a file matched by both is registered once.

- **Folder mode (preferred):** the file's path, relative to a configured `paths[]` entry, contains a segment named exactly after the stack, at any depth. `Billing/Routes/api/v2/orders.php` belongs to `api`; `Billing/Routes/apiary/x.php` does not.
- **Pattern mode:** the file name matches the stack's `pattern` glob (`api*.php`, `*.api.php`, …). A stack may set `pattern` to `null` and rely on folders only.

`php artisan routify:list --json` reports, for every file, `matched_by`: `folder`, `pattern` or `both`.

## Stacks
Each entry of `routify.stacks` describes one family of files:

| Key | Meaning |
|-----|---------|
| `enabled` | loaded by automatic discovery |
| `pattern` | file-name glob, or `null` |
| `middleware` | middleware applied to every route of the stack |
| `prefix` | URL prefix |
| `name` | route-name prefix (reported as `name_prefix` in JSON) |
| `domain` | domain restriction; may contain parameters such as `{tenant}.example.com` |
| `context` | `http` (default), `cli` (default for `console`) or `broadcast` (default for `channels`) |

Designing a new stack (when, attributes, order): see `stack-design.md`.

### Domain stacks
With `'domain' => '{tenant}.example.com'`, every route receives the `tenant` route parameter. Write URLs relative to the domain root (`/orders`, not `/tenant/orders`) and generate URLs with the parameter (`route('tenant.orders.index', ['tenant' => $slug])`) or with the helper the application provides.

## Contexts
- `http`: the file is included inside `Route::group()` with the stack attributes.
- `cli`: the file is `require_once`d for Artisan (`Schedule::command(...)`, `Artisan::command(...)`).
- `broadcast`: the file is `require_once`d for broadcasting (`Broadcast::channel(...)`).

## Cache
Routify caches the list of discovered files (not the routes themselves; Laravel's `route:cache` is separate and complementary).

| `routify.cache.validate` | Behaviour |
|--------------------------|-----------|
| `auto` (default) | production: no tree check, rely on `routify:optimize` at deploy; tests: tree checked once per process; elsewhere: tree checked on every request |
| `signature` | tree checked on every request |
| `none` | only files that disappeared are detected |

Commands: `routify:cache` (warm), `routify:clear` (forget), `routify:optimize` (both, for deploys).

## `routify:doctor` codes
`--json` prints them as a list; `--strict` also fails on warnings (use it in CI).

| Code | Level | Meaning and fix |
|------|-------|-----------------|
| `path_missing` | error | a `paths[]` entry does not exist: fix the config |
| `stack_invalid` | error | a stack entry is malformed: fix its keys and types |
| `file_load_failed` | error | a route file throws while loading: fix the file |
| `stack_empty` | warning | an enabled stack loads no file: check the folder name or disable the stack |
| `file_without_routes` | warning | a file in a stack folder registers nothing: move it out |
| `stack_attribute_repeated` | warning | a file re-applies the stack middleware, URL prefix or name prefix: remove it from the file |
| `duplicate_route_name` | warning | two routes share a name; `route()` resolves only the last: rename one |
| `route_shadowed` | warning | an earlier route answers the same method and URI first: no domain, same domain, or a wildcard domain covering this host; or a parameterised URI (`/{slug}`, `orders/{order}`) matching this fixed one. Change or constrain the URI, or reorder the stacks |
| `cache_stale` | warning | the cached file list differs from the disk: `routify:optimize` |
| `cache_cold` | info | the cache is enabled but empty: `routify:cache` |
| `cache_disabled_in_production` | warning | every production request scans the disk: enable the cache |

## Troubleshooting a missing or wrong route
1. `php artisan routify:list --json`: is the file listed, under the expected stack?
   - Not listed: check the folder name matches the stack key exactly, the file is under a configured path, and the stack is `enabled`.
2. `php artisan routify:doctor`: see the codes above.
3. Stale cache (`cache_stale`) or a production deploy: `php artisan routify:optimize`.
4. `php artisan route:list --name=<prefix>`: confirm the final URL, name and middleware.
5. The URL answers with the wrong page or the wrong middleware: another route matches first (`route_shadowed`). Check which route answers the real host:
   `php artisan tinker --execute='echo app("router")->getRoutes()->match(Illuminate\Http\Request::create("https://host.test/path"))->getName();'`
