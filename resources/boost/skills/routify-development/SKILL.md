---
name: routify-development
description: Create, place and debug route files in a Laravel application that uses kirago/laravel-routify, including choosing the right stack, custom stacks, console and broadcast files, and the discovery cache.
license: MIT
metadata:
  author: Kirago
---

# Routify Development

## Overview
kirago/laravel-routify discovers route files spread across modules and registers each one inside the route group of its **stack** (middleware, URL prefix, route-name prefix, domain). Adding a route means creating a file in the right place, never wiring it by hand.

## When to Activate
- Creating, moving, renaming or deleting a route file.
- A route is missing (404, `Route [x] not defined`), duplicated or has the wrong URL, name or middleware.
- Editing `config/routify.php` or deploying an application that uses Routify.

## Workflow
1. **Read the real configuration first.** Run `php artisan routify:list --json`. It prints every stack with its `middleware`, `prefix`, `name_prefix`, `domain`, `context` and the files it loads today. Never guess these values and never copy them into code or notes: they change with the project.
2. **Pick the stack** whose middleware, domain and prefixes match the routes you are adding. If none fits, add a custom stack (see the reference).
3. **Create the file** in a folder named exactly after the stack, under one of the configured `paths` (for example `app/Modules/Billing/Routes/api/invoices.php` for the `api` stack). One file per coherent resource.
4. **Write routes relative to the stack.** Add only what the stack does not already apply.
5. **Check.** Run `php artisan routify:doctor` and fix every error and warning it reports, then `php artisan route:list` to confirm the final URLs and names.

## Invariant Rules
- Do not repeat the stack middleware: if the stack applies `api`, do not write `Route::middleware('api')`.
- Do not repeat the URL prefix: in a stack whose prefix is `api`, `Route::prefix('api/...')` produces `api/api/...`.
- Do not repeat the route-name prefix: in a stack whose name prefix is `api.`, `->name('api.users.index')` produces `api.api.users.index`.
- Do not repeat the domain: a stack with a `domain` already restricts every route in its files.
- Files of `cli` stacks (`console`) contain schedules and closures for Artisan; files of `broadcast` stacks (`channels`) contain `Broadcast::channel()` calls. Neither contains `Route::` calls.
- Only route files belong in a stack folder: any `.php` file there is loaded as routes. Put helpers, tests and classes elsewhere.
- Delegate to controllers; keep route files free of business logic.

## Cache
- A newly added file is picked up automatically outside production (`routify.cache.validate = auto`).
- In production, the deploy must run `php artisan routify:optimize`. If a new route is missing in production, that step was skipped.

## Reference
Read `references/routify-guide.md` for discovery modes, custom stacks, domains, contexts, cache modes and troubleshooting.
