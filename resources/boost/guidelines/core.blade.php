{{-- Laravel Routify guidelines for AI code assistants --}}
{{-- Source: https://github.com/kirago-tech/laravel-routify | License: MIT --}}

## Routify (kirago/laravel-routify)

- Route files are discovered and registered automatically by Routify. A file is loaded when it sits in a folder named after a stack (`Routes/api/`, `Routes/web/`, or any custom stack key) under a path listed in `config/routify.php`, or when its file name matches the stack's `pattern`.
- Never register module route files by hand in `bootstrap/app.php`, `routes/*.php` or a service provider: create the file in the right stack folder instead.
- Each stack already applies its middleware, URL prefix, route-name prefix and domain. Never repeat them inside a route file.
- Adding, removing or reordering a stack in `config/routify.php` changes who can reach which URLs: propose it to the developer and wait for approval.
- Always activate the `laravel-routify-development` skill when creating, moving or debugging route files, or when editing `config/routify.php`.
