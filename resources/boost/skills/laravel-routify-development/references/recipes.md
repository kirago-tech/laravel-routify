# Routify Recipes

Each recipe states where the routes go and what to check. Adapt stack names to what `routify:list --json` reports.

## Webhook from a third party
A server-to-server POST: no session, no user, a signature header.
- **A few webhooks.** Put them in the `web` stack and exempt them from CSRF:
  ```php
  use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken; // VerifyCsrfToken on Laravel 10

  Route::post('webhooks/payments/{provider}', PaymentWebhookController::class)
      ->withoutMiddleware(ValidateCsrfToken::class)
      ->middleware('throttle:120,1')
      ->name('webhooks.payments');
  ```
- **Many webhooks.** Ask for a stateless `webhooks` stack (`prefix => 'webhooks'`, `name => 'webhooks.'`) with an explicit middleware list such as `['throttle:webhooks', SubstituteBindings::class]`. The `api` group is not always stateless: with `statefulApi()` in `bootstrap/app.php` it starts sessions for requests from the SPA domains.
- **Always:**
  - Verify the signature over the raw body with `hash_equals` before writing anything.
  - Answer quickly and queue the work.
  - Keep the URL stable: it is configured on the provider's dashboard, so moving it is a critical decision.
- **The browser return page** (after a payment or OAuth) is a different route. It lives in the customer-facing stack, it is GET only, and it displays the state stored by the webhook, never the query string.

## Catch-all and slug URLs (`/{slug}`)
A first segment that is a parameter captures every later single-segment route on the same host.
- **Prefer a prefix** (`/r/{slug}`, `/@{slug}`). Ask the developer before going with a root slug.
- **For a root slug:**
  - Put it in a stack registered last, or in `Route::fallback`.
  - Constrain the parameter with `->where('slug', '[a-z0-9-]+')`.
  - Reserve the words used by existing routes, and reject them when users choose a slug.
- **Test** that `/login`, `/pricing` and the other fixed pages still answer. `routify:doctor` reports `route_shadowed` when the slug route captures a fixed URI registered after it.
- `Route::fallback` is always tried last, so it never competes with the slug route.

## API versions
- **An existing unversioned `api` stack is v1:** leave its URLs and names untouched, and add `api-v2` before it.
- **One folder per version, one stack per version:** `api` (`prefix => 'api/v1'`, `name => 'api.v1.'`) and `api-v2` (`prefix => 'api/v2'`, `name => 'api.v2.'`). Files live in `Routes/api/` and `Routes/api-v2/`.
- **Alternative:** a single stack with `prefix => 'api'`, and `Route::prefix('v2')->name('v2.')` groups in the files. It is acceptable when the versions share everything else.
- Never break v1 URLs or names while adding v2. Announce the end of v1 with `Deprecation` and `Sunset` headers once a date is decided.
- Token-only clients: check `statefulApi()` and `config/sanctum.php` (`stateful` domains). Use an explicit middleware list when cookies must never authenticate.

## Localized URLs (`/fr/...`, `/en/...`)
- A stack with `prefix => '{locale}'` and a middleware that:
  - validates the locale against the configured list (never a hard-coded `fr|en`);
  - calls `app()->setLocale($locale)` and `URL::defaults(['locale' => $locale])`;
  - calls `$request->route()->forgetParameter('locale')`, so controllers do not receive it as their first argument.
- An unvalidated `{locale}` is a catch-all, and the same shadowing rules apply. Also constrain it in the route pattern: `Route::pattern('locale', 'fr|en')` in a service provider, built from the configured list.
- If the `web` group already sets the locale (from the user or a cookie), decide with the developer which one wins.
- **Old unprefixed URLs** are existing URLs, so this is an "Ask first" decision:
  - keep them as redirects to the default locale: 301 for GET, 308 for POST and other methods, query string preserved;
  - keep their old route names, or update every caller (emails, frontend, typed route helpers);
  - add `hreflang` alternates if the pages are indexed.
- Keep the locale-less pages (sitemap, webhooks, health) in another stack.

## Portal on a sub-domain
See `stack-design.md`. A pair of stacks with the same domain:
- the authenticated area (`partners`);
- its guest pages (`partners-public`).

Place both before any `{tenant}.` or domain-less stack sharing URIs. Verify with `getRoutes()->match()` on the real host.

## Back-office pages restricted by a permission or a feature
Stay in the area's stack:
```php
Route::middleware(['can:viewAny,'.Invoice::class])->group(function (): void {
    Route::get('invoices', [InvoiceController::class, 'index'])->name('invoices.index');
});
```
- Per-instance authorization belongs in the controller, a FormRequest or a policy. A domain parameter (`{tenant}`) shifts the positional arguments of `can:` middleware.
- A feature flag that hides a whole file goes on a group wrapping the file.

## Conditional or manual loading
- `'enabled' => false` keeps a stack out of automatic discovery; load it yourself:
  ```php
  if (config('features.beta')) {
      Routify::for('beta')->load();
  }
  ```
- `Routify::for('api')->in(base_path('packages/billing/routes'))->withPrefix('api/billing')->load()` loads one extra path with overridden attributes.
- `routify:doctor` and `routify:list` only see enabled stacks and the configured `paths`.

## MCP server in a module (`laravel/mcp`)
- Declare the server in `<Module>/Routes/ai.php`, or in a file under `<Module>/Routes/ai/`. The `ai` stack loads it; no `routes/ai.php` entry is needed.
  ```php
  use App\Modules\Billing\Mcp\BillingServer;
  use Laravel\Mcp\Facades\Mcp;

  Mcp::web('/mcp/billing', BillingServer::class)
      ->middleware(['auth:sanctum', 'throttle:mcp']);

  Mcp::local('billing', BillingServer::class);
  ```
- Authentication goes on the server itself, chained on `Mcp::web()`. Never put `web` on the stack (CSRF 419); a session-based guard is not what MCP clients use anyway.
- Prefix the URI and the local handle with the module (`/mcp/billing`, `billing`): handles are global, and two modules using the same one is an error (`mcp_local_handle_duplicate`).
- Generate the server class with `php artisan make:mcp-server`, then move it into the module.
- Verify: `php artisan route:list --path=mcp`, `php artisan mcp:start billing`, and `php artisan routify:doctor`.
- An application that published `config/routify.php` before 1.3 has no `ai` stack: adding it is an "Ask first" decision (copy the entry from the package config).

## Routes shipped by a local package or module
- Add the package directory to `routify.paths`. It must be code under version control, never a writable directory (uploads, storage, cache).
- Symbolic links are followed, so a symlinked package works.

## Tests
- In tests, `cache.validate = auto` checks the tree once per process. Point `routify.cache.store` at a persistent store (`file`) when the suite boots the application many times.
- Assert route names and hosts in feature tests:
  - `route('partners.dashboard')` resolves;
  - a request to the real host reaches the right controller.
