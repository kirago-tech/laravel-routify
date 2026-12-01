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

### Adding a custom stack
Add an entry to `config/routify.php`, then create files in a folder named after its key:

```php
'admin' => [
    'enabled' => true,
    'pattern' => null,
    'middleware' => ['web', 'auth', 'can:access-admin'],
    'prefix' => 'admin',
    'name' => 'admin.',
    'domain' => null,
],
```

`app/Modules/Reports/Routes/admin/exports.php` is then registered under `/admin/...` with names `admin.*`.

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

## Troubleshooting a missing or wrong route
1. `php artisan routify:list --json`: is the file listed, under the expected stack?
   - Not listed: check the folder name matches the stack key exactly, the file is under a configured path, and the stack is `enabled`.
2. `php artisan routify:doctor`: reports missing paths, invalid stacks, empty stacks, files that register no route or fail to load, duplicate route names and a stale cache.
3. Stale cache (`cache_stale`) or a production deploy: `php artisan routify:optimize`.
4. `php artisan route:list --name=<prefix>`: confirm the final URL, name and middleware; a doubled prefix (`api/api`, `api.api.`) means the file repeats what the stack already applies.
