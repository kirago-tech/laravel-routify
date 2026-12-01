# Designing a Stack

A stack is worth its config entry when a **group of routes shares a perimeter** that nothing else has: an audience, a guard, a host, a session policy. Reuse an existing stack whenever the perimeter is the same, even if the feature is new.

## Signals for a new stack
- A different guard or user type: `auth:courier`, `auth:partner`, `auth:sanctum` for a public API.
- A different host: `partners.example.com`, `admin.example.com`, `{tenant}.example.com`, a customer's own domain.
- A different session policy: stateless (webhooks, machine API) versus `web` (cookies, CSRF).
- A different version or contract: `api/v2` with its own name prefix.
- Guest pages of an authenticated area on the same host (login, invitation, password reset): a sibling stack with the same domain and without the auth middleware, such as `partners` and `partners-public`.
- Three or more files repeating the same extra middleware.

## Not a reason
- A new module or feature: create files in an existing stack's folder.
- One permission or feature flag: add `->middleware()` in the file.
- Exempting one or two routes from a stack middleware: use `->withoutMiddleware()` in the file.

## Attributes
```php
'partners' => [
    'enabled' => true,
    'pattern' => null,
    'middleware' => ['web', 'auth:courier'],
    'prefix' => null,
    'name' => 'partners.',
    'domain' => 'partners.'.parse_url((string) env('APP_URL'), PHP_URL_HOST),
],
```
- **`pattern => null`**: new stacks rely on folders only; a pattern can capture unrelated files.
- **`middleware`**: put them in dependency order. Authentication before what reads the user; tenant resolution before membership checks; membership before subscription or permission checks.
- **`name`**: always set a unique name prefix (`partners.`). Two stacks sharing a prefix can silently overwrite route names.
- **`domain`**:
  - A domain-less stack answers on **every** host, sub-domains included. To keep a stack on the main host only, pin it: `'domain' => parse_url((string) env('APP_URL'), PHP_URL_HOST)`.
  - Derive the host from `APP_URL`, never hard-code it.
  - A parameter (`{tenant}.host`) becomes a route parameter of every route of the stack. Generate URLs with it (`route('tenant.orders.index', ['tenant' => $slug])`), or set it once per request with `URL::defaults(['tenant' => $slug])` in the middleware that resolves it.
- **`prefix`**: use it for a path-based perimeter (`admin`, `api/v2`). Do not combine it with a dedicated sub-domain unless the developer asks.

## Order in `config/routify.php`
Stacks register in array order, and the first matching route wins. Place:
1. fixed sub-domains (`admin.host`, `partners.host`);
2. wildcard sub-domains (`{tenant}.host`);
3. the main host or domain-less stacks (`web`, `api`, `public`);
4. catch-alls last.

The order only matters between stacks whose URIs overlap; stacks that never share a URI can stay in any order. A domain-less stack placed before a domain stack captures the shared URIs on every host. Run `routify:doctor` after any change: it reports `route_shadowed` with both files.

## Questions to ask the developer
Ask before editing the config, each question with your recommendation:
- Which guard or user provider authenticates these users? Is it a new one?
- Which host? Main domain, fixed sub-domain or per-tenant sub-domain? Does it need DNS or TLS changes?
- With a shared session cookie (`SESSION_DOMAIN=.example.com`), every sub-domain shares one session: logging out or invalidating on one host affects the others. Acceptable, or a dedicated cookie?
- With a wildcard tenant host (`{tenant}.example.com`), are the fixed sub-domains (`admin`, `partners`, `api`, `www`) reserved, so that no tenant can claim them?
- Which pages must stay reachable by guests (login, invitation, password reset)?
- Does the area need tenancy, subscription or feature middleware, or must it skip them?
- What is the name prefix, and will other code (emails, frontend, mobile) generate these URLs?
- Where is the stack placed in the order, and does it shadow or get shadowed by an existing stack?

## Outside the route files
- **Unauthenticated redirects:** Laravel redirects guests to the `login` route. A second login page (`partners.login`) needs `redirectGuestsTo()` in `bootstrap/app.php`, branching on the request host or route name.
- **New guard:** define it in `config/auth.php` with its provider, model and migration **before** the stack uses `auth:<guard>`; otherwise the first request fails.
- **Middleware aliases:** register them before the stack uses them, otherwise the routes fail to boot.
