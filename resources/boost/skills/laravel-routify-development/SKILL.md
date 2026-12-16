---
name: laravel-routify-development
description: Use when adding, moving or debugging routes in a Laravel application that uses kirago/laravel-routify - new pages, API endpoints, webhooks, portals or sub-domains, admin or back-office areas, catch-all or slug URLs, API versions, MCP servers (laravel/mcp), scheduled commands or broadcast channels - when a route returns 404, hits the wrong page or has the wrong URL, name or middleware, or when editing config/routify.php.
license: MIT
metadata:
  author: Kirago
---

# Laravel Routify Development

## Overview
Routify registers every route file found in a folder named after a **stack**; the stack applies the middleware, URL prefix, name prefix and domain. A stack is a **perimeter**: who may reach the routes (guard, tenancy, session or not) and on which host. Choosing the perimeter is the real decision; the file itself is trivial.

## Workflow
1. **Inspect, never guess.**
   - `php artisan routify:list --json`: stacks in registration order, their attributes, their files.
   - `php artisan routify:doctor`: note the warnings that already exist. They are out of scope: report them to the developer, do not fix them unasked.
2. **Look for existing routes** with `php artisan route:list --path=<segment>` or `--name=<part>`. Extending an existing file beats creating a duplicate.
3. **Probe the target URL before writing.** Ask the router which route answers it today, on its real host:
   `php artisan tinker --execute='echo app("router")->getRoutes()->match(Illuminate\Http\Request::create("https://admin.example.test/settings"))->uri();'`
   - A "not found" exception or `{fallbackPlaceholder}` (the `Route::fallback`): the URL is free.
   - Any route: it will shadow yours, or yours will shadow it. `routify:doctor` cannot see this before your file exists, so resolve it now (see "Ordering and shadowing").
4. **Choose the placement** with the decision table below.
5. **Ask the developer** before any decision listed under "Ask first". Present your recommendation; do not edit `config/routify.php` on your own.
6. **Write the file** in `<path>/<Module>/Routes/<stack>/<resource>.php`. Write URLs, names and middleware relative to the stack.
7. **Verify.**
   - `php artisan routify:doctor`: no warning beyond those of step 1.
   - `php artisan route:list --path=...`: final URL, name and middleware.
   - Repeat the probe of step 3: your route must answer now.
   - Regenerate typed route helpers if the project has them (Wayfinder, Ziggy).

## Choosing the placement

| The new routes... | Do |
|---|---|
| fit an existing stack's audience, guard and host | file in that stack's folder |
| need one extra check (permission, feature flag, `throttle`, `signed`, `verified`) | existing stack + `->middleware()` in the file |
| must drop one stack middleware for a few routes (CSRF for a webhook, a subscription gate on the billing page) | existing stack + `->withoutMiddleware()` in the file |
| form a new perimeter: another guard, a new host or sub-domain, no session, a stateless API version, many routes sharing the same extra middleware | **new stack**: ask first |
| are a catch-all (`/{slug}`, `/{any}`) | stack registered **last**, or `Route::fallback`: ask first |
| are MCP servers (`Mcp::web()`, `Mcp::local()` of `laravel/mcp`) | the `ai` stack: `<Module>/Routes/ai.php` or `Routes/ai/*.php`, auth chained on `Mcp::web()` |

A stack per module is wrong: modules split **files**, stacks split **perimeters**.

## Ask first (critical decisions)
Stop and ask, with a recommended answer, before you:
- add, remove, rename or reorder a stack in `config/routify.php`;
- introduce a host or sub-domain, a guard, or a public route that bypasses auth or tenancy;
- create a catch-all or a URL whose first segment is a parameter;
- move or rename existing URLs or route names (bookmarks, emails, webhooks, mobile apps depend on them);
- choose where a third-party callback lands (webhook URL, OAuth redirect).

## Ordering and shadowing
- Laravel answers with the **first** registered route that matches. Routify registers stacks in `config/routify.php` order, during provider boot (before `routes/web.php`).
- A domain-less route matches **every** host. A `{tenant}.example.test` domain also matches `admin.example.test`.
- So: specific hosts before wildcard hosts, and domain stacks before domain-less stacks when they share URIs. Catch-alls go last.
- Never rely on file order inside a stack.
- `Route::fallback` is always tried last, whatever its stack.
- An existing order that breaks these rules is a finding to report; reordering stacks is an "Ask first" decision.
- When an existing route you do not own shadows your URL, propose, as an "Ask first" decision:
  1. pin or constrain the existing route (its stack `domain`, a `where()`);
  2. or choose another URI;
  3. or reorder the stacks, the last resort because it moves every route of both stacks.
- `routify:doctor` reports `route_shadowed` for these cases, including a parameterised URI (`/{slug}`, `orders/{order}`) registered before a fixed one (`/plans`, `orders/create`). Never introduce one.

## Invariant rules
- Never register module route files by hand (`bootstrap/app.php`, `routes/*.php`, providers).
- Never repeat in a file what the stack applies: middleware, `prefix`, name prefix, domain (`routify:doctor` reports `stack_attribute_repeated`).
- Only route files in a stack folder: every `.php` there is loaded.
- `cli` stacks hold schedules and Artisan closures; `broadcast` stacks hold `Broadcast::channel()`. No `Route::` there.
- Thin closures only; delegate to controllers.
- Production deploys run `php artisan routify:optimize`; a route missing only in production means that step was skipped.

## Common mistakes

| Mistake | Fix |
|---|---|
| New stack appended after a `{tenant}.` or domain-less stack sharing URIs | place it before; check with `route_shadowed` |
| Webhook in a session stack with CSRF | `->withoutMiddleware(VerifyCsrfToken::class)` + signature check + `throttle`, or a stateless stack |
| `Route::domain()` / `Route::prefix('api')` in a file | belongs to the stack |
| Hard-coded host in `config/routify.php` | derive it from `APP_URL` |
| Trusting a callback's query string (payment return, OAuth) | read the state the signed webhook stored |
| MCP server in a stack with the `web` middleware | the `ai` stack (no middleware): CSRF rejects the MCP `POST` with a 419 |
| Expecting `->middleware()` on `Mcp::web()` to cover its `GET` and `DELETE` routes | it only covers the `POST` server route; the other two only answer 405 |
| MCP servers added to `routes/ai.php` for a module | the module's `Routes/ai.php`; never add `routes/` to `paths` (loaded twice) |

## References
- `references/stack-design.md`: designing a new stack (attributes, order, host from `APP_URL`, guards, guest pages, the questions to ask).
- `references/recipes.md`: webhooks, catch-all slugs, API versions, MCP servers in a module, localized URLs, portals on sub-domains, feature-gated routes, conditional loading with `Routify::for()`, package routes, tests.
- `references/routify-guide.md`: discovery modes, contexts, cache, every `routify:doctor` code, troubleshooting.
