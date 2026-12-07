# Routify 1.2.0 — Prête pour les agents IA : plan d'implémentation

> **Pour les agents d'exécution :** SOUS-SKILL REQUIS : utiliser superpowers:subagent-driven-development
> (recommandé) ou superpowers:executing-plans pour exécuter ce plan tâche par tâche. Les étapes
> utilisent des cases à cocher (`- [ ]`) pour le suivi.

**Objectif :** livrer la 1.2.0 de `kirago/laravel-routify` — scan unique par chemin, cache validé
par signature de l'arborescence, `routify:list --json`, `routify:doctor` et ressources Laravel Boost.

**Architecture :** `FilesystemRouteDiscoverer` mémorise un inventaire par chemin ;
`DirectorySignature` produit une empreinte des noms d'entrées que `CachedRouteDiscoverer` stocke et
compare ; une classe `StackInventory` partagée alimente `list --json` et `doctor` ; `doctor` charge
chaque fichier HTTP dans un routeur isolé via `StackRouteRegistrar`, extrait du manager.

**Pile technique :** PHP 8.2+, Laravel 11–13 (illuminate/*), Symfony Finder 7/8, Pest 3/4,
Orchestra Testbench, Pint, PHPStan niveau 8.

**Références :**
[spécification](2026-12-01-routify-1-2-prete-pour-les-agents-conception.md),
[ADR-0015](../../adr/0015-cache-valide-par-signature-arborescence.md),
[ADR-0016](../../adr/0016-inventaire-unique-par-chemin.md),
[ADR-0017](../../adr/0017-surface-pour-agents-ia.md).

**Règles de travail :**
- Branche `feature/1.2-agent-ready` (déjà créée). Un commit par tâche.
- Messages de commit conventionnels, **sans aucune signature d'agent IA** (pas de
  `Co-Authored-By`, pas de ligne « Generated with »).
- Aucun commentaire inline dans les tableaux de `config/routify.php` : les explications vont dans
  le bloc `/* |---| … |---| */` de la section.
- Aucun tag Git.
- Commandes de vérification : `vendor/bin/pest`, `vendor/bin/pint --test`,
  `vendor/bin/phpstan analyse`. État de départ : 91 tests verts.

---

## Structure des fichiers

| Fichier | Action | Responsabilité |
|---------|--------|----------------|
| `tests/Helpers.php` | créer | arbres temporaires et fichiers de routes pour les tests |
| `tests/Pest.php` | modifier | charger les helpers, nettoyer les arbres après chaque test |
| `tests/TestCase.php` | modifier | vider le memo de signature par processus avant chaque test |
| `src/Discovery/FilesystemRouteDiscoverer.php` | modifier | inventaire unique par chemin (ADR-0016) |
| `src/Discovery/DirectorySignature.php` | créer | empreinte de l'arborescence (ADR-0015) |
| `src/Discovery/CachedRouteDiscoverer.php` | modifier | format `{files, signature}`, validation par signature |
| `src/RoutifyServiceProvider.php` | modifier | résolution de `cache.validate`, enregistrement de `doctor` |
| `config/routify.php` | modifier | clé `cache.validate` + bloc doc |
| `src/Support/StackRouteRegistrar.php` | créer | enregistrement d'un fichier dans un routeur avec les attributs de stack |
| `src/RoutifyManager.php` | modifier | délègue à `StackRouteRegistrar` |
| `src/Support/DiscoveredFile.php` | créer | value object d'un fichier découvert |
| `src/Support/StackInventory.php` | créer | fichiers d'une stack avec `matched_by` |
| `src/Commands/ListCommand.php` | modifier | `--json`, stack inconnue → code 1 |
| `src/Support/Finding.php` | créer | value object d'un constat de diagnostic |
| `src/Support/Doctor.php` | créer | toutes les vérifications de `doctor` |
| `src/Commands/DoctorCommand.php` | créer | rendu texte / JSON, codes retour |
| `resources/boost/guidelines/core.blade.php` | créer | guideline Boost |
| `resources/boost/skills/laravel-routify-development/SKILL.md` | créer | skill Boost |
| `resources/boost/skills/laravel-routify-development/references/routify-guide.md` | créer | référence détaillée du skill |
| `README.md`, `CHANGELOG.md` | modifier | documentation de la release |

---

### Tâche 0 : helpers de test partagés

**Fichiers :**
- Créer : `tests/Helpers.php`
- Modifier : `tests/Pest.php`

- [ ] **Étape 1 : créer `tests/Helpers.php`**

```php
<?php

declare(strict_types=1);

/**
 * Create a throw-away directory tree for one test. Every tree is removed
 * after the test by routifyCleanupTempTrees() (wired in tests/Pest.php).
 *
 * @param  array<int|string, string>  $files  either "relative/path.php" entries
 *                                             (content "<?php\n") or
 *                                             "relative/path.php" => content
 */
function routifyTempTree(array $files = []): string
{
    $root = str_replace('\\', '/', sys_get_temp_dir()).'/routify-tree-'.bin2hex(random_bytes(6));
    mkdir($root, 0o777, true);

    foreach ($files as $relative => $content) {
        if (is_int($relative)) {
            $relative = $content;
            $content = "<?php\n";
        }
        routifyWriteFile($root.'/'.$relative, $content);
    }

    $GLOBALS['_routify_temp_trees'][] = $root;

    return $root;
}

function routifyWriteFile(string $path, string $content = "<?php\n"): string
{
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0o777, true);
    }
    file_put_contents($path, $content);

    return str_replace('\\', '/', $path);
}

/**
 * Build the source of a route file that uses the Route facade.
 */
function routifyRouteFile(string $body): string
{
    return "<?php\n\ndeclare(strict_types=1);\n\nuse Illuminate\\Support\\Facades\\Route;\n\n".$body."\n";
}

function routifyCleanupTempTrees(): void
{
    foreach ($GLOBALS['_routify_temp_trees'] ?? [] as $root) {
        if (! is_dir($root)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $node) {
            $node->isDir() ? @rmdir($node->getPathname()) : @unlink($node->getPathname());
        }
        @rmdir($root);
    }
    $GLOBALS['_routify_temp_trees'] = [];
}
```

- [ ] **Étape 2 : remplacer `tests/Pest.php`**

```php
<?php

declare(strict_types=1);

use Kirago\Routify\Tests\TestCase;

require_once __DIR__.'/Helpers.php';

uses(TestCase::class)->in('Feature');

uses()->afterEach(function (): void {
    routifyCleanupTempTrees();
})->in('Feature', 'Unit');
```

- [ ] **Étape 3 : lancer la suite**

Run : `vendor/bin/pest`
Attendu : `91 passed`.

- [ ] **Étape 4 : commit**

```bash
git add tests/Helpers.php tests/Pest.php
git commit -m "test: shared temp-tree and route-file helpers"
```

---

### Tâche 1 : inventaire unique par chemin (ADR-0016)

**Fichiers :**
- Modifier : `src/Discovery/FilesystemRouteDiscoverer.php`
- Test : `tests/Unit/FilesystemRouteDiscovererTest.php` (ajouts en fin de fichier ; le helper
  `touchFile()` et `$this->tempDir` y existent déjà)

- [ ] **Étape 1 : écrire les tests qui échouent**

Ajouter à la fin de `tests/Unit/FilesystemRouteDiscovererTest.php` :

```php
// ---------------------------------------------------------------------------
// 1.2 — single inventory per base path (ADR-0016)
// ---------------------------------------------------------------------------

it('builds the inventory of a base path once and reuses it across calls', function (): void {
    touchFile($this->tempDir.'/Mod/Routes/api.php');
    $discoverer = new FilesystemRouteDiscoverer;

    expect($discoverer->discover($this->tempDir, 'api*.php'))->toHaveCount(1);

    // Added after the inventory was built: the same instance does not see it…
    touchFile($this->tempDir.'/Mod/Routes/api/late.php');
    expect($discoverer->discoverInFolder($this->tempDir, 'api'))->toBe([]);

    // …a new instance (= a new request) does.
    expect((new FilesystemRouteDiscoverer)->discoverInFolder($this->tempDir, 'api'))->toHaveCount(1);
});

it('never returns a file deleted after the inventory was built', function (): void {
    $file = touchFile($this->tempDir.'/Mod/Routes/api/billing.php');
    $discoverer = new FilesystemRouteDiscoverer;

    expect($discoverer->discoverInFolder($this->tempDir, 'api'))->toBe([$file]);

    unlink($file);

    expect($discoverer->discoverInFolder($this->tempDir, 'api'))->toBe([]);
});

it('still honours a pattern that does not end in .php', function (): void {
    $php = touchFile($this->tempDir.'/Mod/api.php');
    $txt = touchFile($this->tempDir.'/Mod/api.txt');

    expect((new FilesystemRouteDiscoverer)->discover($this->tempDir, 'api*'))->toBe([$php, $txt]);
});

it('keeps folder mode restricted to .php files', function (): void {
    $php = touchFile($this->tempDir.'/Mod/Routes/api/billing.php');
    touchFile($this->tempDir.'/Mod/Routes/api/readme.md');

    expect((new FilesystemRouteDiscoverer)->discoverInFolder($this->tempDir, 'api'))->toBe([$php]);
});
```

- [ ] **Étape 2 : vérifier l'échec**

Run : `vendor/bin/pest tests/Unit/FilesystemRouteDiscovererTest.php`
Attendu : FAIL sur « builds the inventory of a base path once » (la 1.1 rescanne et voit
`late.php`). Les autres nouveaux tests peuvent déjà passer (tests de parité).

- [ ] **Étape 3 : réécrire `src/Discovery/FilesystemRouteDiscoverer.php`**

```php
<?php

declare(strict_types=1);

namespace Kirago\Routify\Discovery;

use ArrayIterator;
use Kirago\Routify\Contracts\RouteDiscoverer;
use Kirago\Routify\Exceptions\RoutifyException;
use SplFileInfo;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\Iterator\FilenameFilterIterator;
use Symfony\Component\Finder\SplFileInfo as FinderFile;

final class FilesystemRouteDiscoverer implements RouteDiscoverer
{
    /**
     * Every file under each scanned base path, built by ONE Finder walk and
     * reused by every stack and both discovery modes (ADR-0016).
     *
     * @var array<string, list<FinderFile>>
     */
    private array $inventory = [];

    public function discover(string $basePath, string $pattern): array
    {
        if (! is_dir($basePath)) {
            throw new RoutifyException(sprintf(
                'Routify cannot scan "%s": the directory does not exist. Check your routify.paths configuration.',
                $basePath,
            ));
        }

        $files = [];
        foreach (self::byName($this->inventory($basePath), $pattern) as $file) {
            $files[] = self::normalize($file->getPathname());
        }

        return self::existingSorted($files);
    }

    public function discoverInFolder(string $basePath, string $folderName): array
    {
        if (! is_dir($basePath)) {
            return [];
        }

        $files = [];
        foreach (self::byName($this->inventory($basePath), '*.php') as $file) {
            if (! $file instanceof FinderFile) {
                continue;
            }
            $relativeDir = str_replace('\\', '/', $file->getRelativePath());
            if ($relativeDir === '') {
                continue;
            }
            if (in_array($folderName, explode('/', $relativeDir), true)) {
                $files[] = self::normalize($file->getPathname());
            }
        }

        return self::existingSorted($files);
    }

    /**
     * @return list<FinderFile>
     */
    private function inventory(string $basePath): array
    {
        if (! isset($this->inventory[$basePath])) {
            $files = [];
            foreach ((new Finder)->files()->in($basePath) as $file) {
                $files[] = $file;
            }
            $this->inventory[$basePath] = $files;
        }

        return $this->inventory[$basePath];
    }

    /**
     * Same matcher as Finder::name(), so glob/regex semantics are unchanged.
     *
     * @param  list<FinderFile>  $files
     * @return iterable<SplFileInfo>
     */
    private static function byName(array $files, string $pattern): iterable
    {
        return new FilenameFilterIterator(new ArrayIterator($files), [$pattern], []);
    }

    /**
     * A file deleted after the inventory was built is never returned, so the
     * cache auto-heal of ADR-0014 stays correct when the inventory is reused.
     *
     * @param  list<string>  $files
     * @return list<string>
     */
    private static function existingSorted(array $files): array
    {
        $files = array_values(array_filter($files, 'is_file'));
        sort($files);

        return $files;
    }

    private static function normalize(string $path): string
    {
        return str_replace('\\', '/', $path);
    }
}
```

- [ ] **Étape 4 : vérifier le succès et l'absence de régression**

Run : `vendor/bin/pest`
Attendu : tous verts (91 + 4).

Run : `vendor/bin/phpstan analyse`
Attendu : `[OK] No errors`. Si PHPStan signale le générique de `FilenameFilterIterator`, ajouter
au-dessus du `return` de `byName()` : `/** @var iterable<SplFileInfo> $iterator */` sur une variable
intermédiaire `$iterator`.

- [ ] **Étape 5 : commit**

```bash
git add src/Discovery/FilesystemRouteDiscoverer.php tests/Unit/FilesystemRouteDiscovererTest.php
git commit -m "perf(discovery): build one inventory per base path, filter it per stack (ADR-0016)"
```

---

### Tâche 2 : `DirectorySignature` (ADR-0015)

**Fichiers :**
- Créer : `src/Discovery/DirectorySignature.php`
- Test : `tests/Unit/DirectorySignatureTest.php`

- [ ] **Étape 1 : écrire les tests qui échouent**

```php
<?php

declare(strict_types=1);

use Kirago\Routify\Discovery\DirectorySignature;

afterEach(function (): void {
    DirectorySignature::flushProcessMemo();
});

it('returns the missing marker for a path that does not exist', function (): void {
    expect((new DirectorySignature)->compute('/definitely/not/here-'.bin2hex(random_bytes(4))))
        ->toBe(DirectorySignature::MISSING);
});

it('is stable for an unchanged tree', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php', 'B/Routes/web.php']);

    expect((new DirectorySignature)->compute($root))
        ->toBe((new DirectorySignature)->compute($root));
});

it('changes when a file is added deep in the tree', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php']);
    $before = (new DirectorySignature)->compute($root);

    routifyWriteFile($root.'/A/Routes/api/v2/orders.php');

    expect((new DirectorySignature)->compute($root))->not->toBe($before);
});

it('changes when a file is deleted', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php', 'A/Routes/api/orders.php']);
    $before = (new DirectorySignature)->compute($root);

    unlink($root.'/A/Routes/api/orders.php');

    expect((new DirectorySignature)->compute($root))->not->toBe($before);
});

it('changes when a file is renamed', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php']);
    $before = (new DirectorySignature)->compute($root);

    rename($root.'/A/Routes/api/billing.php', $root.'/A/Routes/api/invoices.php');

    expect((new DirectorySignature)->compute($root))->not->toBe($before);
});

it('ignores a change of file content', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php']);
    $before = (new DirectorySignature)->compute($root);

    file_put_contents($root.'/A/Routes/api/billing.php', "<?php\n// edited\n");

    expect((new DirectorySignature)->compute($root))->toBe($before);
});

it('memoises per instance by default', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php']);
    $signature = new DirectorySignature;
    $before = $signature->compute($root);

    routifyWriteFile($root.'/A/Routes/api/late.php');

    expect($signature->compute($root))->toBe($before)
        ->and((new DirectorySignature)->compute($root))->not->toBe($before);
});

it('memoises per process when asked, until the process memo is flushed', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php']);
    $before = (new DirectorySignature(perProcess: true))->compute($root);

    routifyWriteFile($root.'/A/Routes/api/late.php');

    expect((new DirectorySignature(perProcess: true))->compute($root))->toBe($before);

    DirectorySignature::flushProcessMemo();

    expect((new DirectorySignature(perProcess: true))->compute($root))->not->toBe($before);
});
```

- [ ] **Étape 2 : vérifier l'échec**

Run : `vendor/bin/pest tests/Unit/DirectorySignatureTest.php`
Attendu : FAIL, `Class "Kirago\Routify\Discovery\DirectorySignature" not found`.

- [ ] **Étape 3 : créer `src/Discovery/DirectorySignature.php`**

```php
<?php

declare(strict_types=1);

namespace Kirago\Routify\Discovery;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Fingerprint of a directory tree built from the NAMES of every entry
 * (ADR-0015). Adding, deleting or renaming anything, at any depth, changes
 * it; editing a file's content does not (the cache only stores paths).
 */
final class DirectorySignature
{
    public const MISSING = 'missing';

    /** @var array<string, string> */
    private static array $processMemo = [];

    /** @var array<string, string> */
    private array $memo = [];

    /**
     * @param  bool  $perProcess  true = one walk per path for the whole PHP
     *                            process (test runs, where code does not change);
     *                            false = one walk per path per instance (= request).
     */
    public function __construct(private readonly bool $perProcess = false) {}

    public function compute(string $basePath): string
    {
        if ($this->perProcess) {
            return self::$processMemo[$basePath] ??= self::walk($basePath);
        }

        return $this->memo[$basePath] ??= self::walk($basePath);
    }

    public static function flushProcessMemo(): void
    {
        self::$processMemo = [];
    }

    private static function walk(string $basePath): string
    {
        if (! is_dir($basePath)) {
            return self::MISSING;
        }

        $root = rtrim(str_replace('\\', '/', $basePath), '/');
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($basePath, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        $entries = [];
        foreach ($iterator as $entry) {
            if (! $entry instanceof SplFileInfo) {
                continue;
            }
            $relative = substr(str_replace('\\', '/', $entry->getPathname()), strlen($root) + 1);
            $entries[] = $entry->isDir() ? $relative.'/' : $relative;
        }
        sort($entries);

        return hash('xxh128', implode("\n", $entries));
    }
}
```

- [ ] **Étape 4 : vérifier le succès**

Run : `vendor/bin/pest tests/Unit/DirectorySignatureTest.php`
Attendu : 8 passed.

- [ ] **Étape 5 : commit**

```bash
git add src/Discovery/DirectorySignature.php tests/Unit/DirectorySignatureTest.php
git commit -m "feat(cache): DirectorySignature fingerprints a tree from its entry names (ADR-0015)"
```

---

### Tâche 3 : format `{files, signature}` dans `CachedRouteDiscoverer`

**Fichiers :**
- Modifier : `src/Discovery/CachedRouteDiscoverer.php`
- Modifier : `tests/Feature/CacheTest.php`, `tests/Feature/CacheResilienceTest.php`
- Test : `tests/Unit/CachedRouteDiscovererTest.php` (ajouts ; `spyDiscoverer()` et `arrayCache()` y
  existent déjà)

- [ ] **Étape 1 : écrire les tests qui échouent**

Ajouter en tête du fichier, après les `use` existants :

```php
use Kirago\Routify\Discovery\DirectorySignature;
```

Ajouter à la fin :

```php
// ---------------------------------------------------------------------------
// 1.2 — entry format and signature validation (ADR-0015)
// ---------------------------------------------------------------------------

it('stores entries as files plus a null signature when validation is off', function (): void {
    $real = str_replace('\\', '/', __FILE__);
    $cache = arrayCache();
    $cached = new CachedRouteDiscoverer(spyDiscoverer([$real]), $cache, 'routify:files');

    $cached->discover('/tmp', 'api*.php');

    expect($cache->get(CachedRouteDiscoverer::cacheKey('routify:files', '/tmp', 'api*.php')))
        ->toBe(['files' => [$real], 'signature' => null]);
});

it('stores the current signature of the base path when validation is on', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php']);
    $real = str_replace('\\', '/', __FILE__);
    $cache = arrayCache();
    $cached = new CachedRouteDiscoverer(spyDiscoverer([$real]), $cache, 'routify:files', new DirectorySignature);

    $cached->discoverInFolder($root, 'api');

    expect($cache->get(CachedRouteDiscoverer::folderCacheKey('routify:files', $root, 'api')))
        ->toBe(['files' => [$real], 'signature' => (new DirectorySignature)->compute($root)]);
});

it('treats a 1.1-format entry (bare list) as stale and rewrites it', function (): void {
    $real = str_replace('\\', '/', __FILE__);
    $cache = arrayCache();
    $key = CachedRouteDiscoverer::cacheKey('routify:files', '/tmp', 'api*.php');
    $cache->forever($key, [$real]);
    $inner = spyDiscoverer([$real]);

    (new CachedRouteDiscoverer($inner, $cache, 'routify:files'))->discover('/tmp', 'api*.php');

    expect($inner->calls)->toBe(1)
        ->and($cache->get($key))->toBe(['files' => [$real], 'signature' => null]);
});

it('rescans when the tree signature changed since the entry was written', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php']);
    $real = str_replace('\\', '/', __FILE__);
    $cache = arrayCache();
    $inner = spyDiscoverer([$real]);

    (new CachedRouteDiscoverer($inner, $cache, 'routify:files', new DirectorySignature))->discoverInFolder($root, 'api');
    routifyWriteFile($root.'/A/Routes/api/late.php');
    (new CachedRouteDiscoverer($inner, $cache, 'routify:files', new DirectorySignature))->discoverInFolder($root, 'api');

    expect($inner->folderCalls)->toBe(2);
});

it('keeps the hit when the tree signature is unchanged', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php']);
    $real = str_replace('\\', '/', __FILE__);
    $cache = arrayCache();
    $inner = spyDiscoverer([$real]);

    (new CachedRouteDiscoverer($inner, $cache, 'routify:files', new DirectorySignature))->discoverInFolder($root, 'api');
    (new CachedRouteDiscoverer($inner, $cache, 'routify:files', new DirectorySignature))->discoverInFolder($root, 'api');

    expect($inner->folderCalls)->toBe(1);
});

it('ignores added files when signature validation is off', function (): void {
    $root = routifyTempTree(['A/Routes/api/billing.php']);
    $real = str_replace('\\', '/', __FILE__);
    $cache = arrayCache();
    $inner = spyDiscoverer([$real]);

    (new CachedRouteDiscoverer($inner, $cache, 'routify:files'))->discoverInFolder($root, 'api');
    routifyWriteFile($root.'/A/Routes/api/late.php');
    (new CachedRouteDiscoverer($inner, $cache, 'routify:files'))->discoverInFolder($root, 'api');

    expect($inner->folderCalls)->toBe(1);
});

it('extracts the file list from a well-formed entry only', function (): void {
    expect(CachedRouteDiscoverer::filesFromEntry(['files' => ['/a.php'], 'signature' => null]))->toBe(['/a.php'])
        ->and(CachedRouteDiscoverer::filesFromEntry(['/a.php']))->toBeNull()
        ->and(CachedRouteDiscoverer::filesFromEntry(null))->toBeNull()
        ->and(CachedRouteDiscoverer::filesFromEntry(['files' => 'x', 'signature' => null]))->toBeNull();
});
```

- [ ] **Étape 2 : vérifier l'échec**

Run : `vendor/bin/pest tests/Unit/CachedRouteDiscovererTest.php`
Attendu : FAIL (constructeur à 3 arguments, `filesFromEntry` inexistante, format liste nue).

- [ ] **Étape 3 : réécrire `src/Discovery/CachedRouteDiscoverer.php`**

```php
<?php

declare(strict_types=1);

namespace Kirago\Routify\Discovery;

use Illuminate\Contracts\Cache\Repository as Cache;
use Kirago\Routify\Contracts\RouteDiscoverer;

final class CachedRouteDiscoverer implements RouteDiscoverer
{
    /**
     * @param  DirectorySignature|null  $signature  null = no signature check
     *                                              (cache.validate = none)
     */
    public function __construct(
        private readonly RouteDiscoverer $inner,
        private readonly Cache $cache,
        private readonly string $keyPrefix,
        private readonly ?DirectorySignature $signature = null,
    ) {}

    public function discover(string $basePath, string $pattern): array
    {
        return $this->rememberValidated(
            self::cacheKey($this->keyPrefix, $basePath, $pattern),
            $basePath,
            fn (): array => $this->inner->discover($basePath, $pattern),
        );
    }

    public function discoverInFolder(string $basePath, string $folderName): array
    {
        return $this->rememberValidated(
            self::folderCacheKey($this->keyPrefix, $basePath, $folderName),
            $basePath,
            fn (): array => $this->inner->discoverInFolder($basePath, $folderName),
        );
    }

    public function forget(string $key): bool
    {
        return $this->cache->forget($key);
    }

    public static function cacheKey(string $keyPrefix, string $basePath, string $pattern): string
    {
        return $keyPrefix.':'.hash('xxh128', $basePath.'|'.$pattern);
    }

    public static function folderCacheKey(string $keyPrefix, string $basePath, string $folderName): string
    {
        // Distinct namespace ("folder:") so a folderName equal to a pattern
        // string cannot collide with a pattern cache entry.
        return $keyPrefix.':folder:'.hash('xxh128', $basePath.'|'.$folderName);
    }

    /**
     * The file list of a well-formed 1.2 entry, or null for anything else
     * (missing entry, 1.1 bare list, corrupted value).
     *
     * @return list<string>|null
     */
    public static function filesFromEntry(mixed $entry): ?array
    {
        if (! is_array($entry)
            || ! array_key_exists('files', $entry)
            || ! array_key_exists('signature', $entry)
            || ! is_array($entry['files'])
        ) {
            return null;
        }

        $files = [];
        foreach ($entry['files'] as $file) {
            if (! is_string($file)) {
                return null;
            }
            $files[] = $file;
        }

        return $files;
    }

    /**
     * Get-validate-or-rescan. An entry is honoured only when it is a 1.2
     * entry, every listed file still exists (ADR-0014) and — when signature
     * validation is on — the tree signature is unchanged (ADR-0015).
     *
     * The signature is computed BEFORE rescanning: if the tree moves during
     * the scan, the stored signature is the older one and the next read
     * rescans again instead of trusting a half-updated list.
     *
     * @param  callable(): list<string>  $producer
     * @return list<string>
     */
    private function rememberValidated(string $key, string $basePath, callable $producer): array
    {
        /** @var mixed $cached */
        $cached = $this->cache->get($key);
        $current = $this->signature?->compute($basePath);

        $files = self::filesFromEntry($cached);
        if ($files !== null
            && self::allExist($files)
            && ($current === null || (is_array($cached) && ($cached['signature'] ?? null) === $current))
        ) {
            return $files;
        }

        if ($cached !== null) {
            $this->cache->forget($key);
        }

        $fresh = $producer();
        $this->cache->forever($key, ['files' => $fresh, 'signature' => $current]);

        return $fresh;
    }

    /**
     * @param  list<string>  $files
     */
    private static function allExist(array $files): bool
    {
        foreach ($files as $file) {
            if (! is_file($file)) {
                return false;
            }
        }

        return true;
    }
}
```

- [ ] **Étape 4 : adapter les tests Feature au nouveau format**

Dans `tests/Feature/CacheTest.php`, test « persists every (basePath, pattern) result on first
discovery », remplacer :

```php
    expect(cache()->get($apiKey))->toBeArray()->toHaveCount(4);
```

par :

```php
    expect(cache()->get($apiKey)['files'])->toBeArray()->toHaveCount(4);
```

Dans le même fichier, test « skips the filesystem on a cache hit », remplacer :

```php
    cache()->forever($apiKey, $seeded);
```

par :

```php
    // 1.2 entry format; signature validation off so the seeded entry is honoured as-is.
    config()->set('routify.cache.validate', 'none');
    $this->app->forgetInstance(RouteDiscoverer::class);
    cache()->forever($apiKey, ['files' => $seeded, 'signature' => null]);
```

Dans `tests/Feature/CacheResilienceTest.php`, test « replaces the stale cache value with a fresh
scan », remplacer :

```php
    expect(cache()->get($folderKey, []))->not->toContain($tmp.'/routes/api/ghost.php');
```

par :

```php
    expect(cache()->get($folderKey)['files'] ?? [])->not->toContain($tmp.'/routes/api/ghost.php');
```

- [ ] **Étape 5 : vérifier le succès**

Run : `vendor/bin/pest`
Attendu : tous verts. (`routify.cache.validate` n'est pas encore lu par le provider : le décorateur
reçoit `null`, donc aucune signature — c'est attendu à ce stade.)

- [ ] **Étape 6 : commit**

```bash
git add src/Discovery/CachedRouteDiscoverer.php tests/Unit/CachedRouteDiscovererTest.php tests/Feature/CacheTest.php tests/Feature/CacheResilienceTest.php
git commit -m "feat(cache): store {files, signature} entries and validate the tree signature (ADR-0015)"
```

---

### Tâche 4 : option `cache.validate` et résolution dans le provider

**Fichiers :**
- Modifier : `src/RoutifyServiceProvider.php`, `config/routify.php`, `tests/TestCase.php`
- Test : `tests/Feature/CacheValidationModeTest.php`

- [ ] **Étape 1 : écrire les tests qui échouent**

```php
<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Kirago\Routify\Contracts\RouteDiscoverer;
use Kirago\Routify\Discovery\DirectorySignature;
use Kirago\Routify\Exceptions\InvalidConfigurationException;

/**
 * A new discoverer instance = what the next request would get.
 */
function nextRequestDiscoverer(Application $app): RouteDiscoverer
{
    $app->forgetInstance(RouteDiscoverer::class);

    return $app->make(RouteDiscoverer::class);
}

beforeEach(function (): void {
    config()->set('routify.cache.enabled', true);
    $this->root = routifyTempTree(['Shop/Routes/api/products.php']);
    config()->set('routify.paths', [$this->root]);
});

it('sees an added file on the next request with validate = signature', function (): void {
    config()->set('routify.cache.validate', 'signature');
    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(1);

    routifyWriteFile($this->root.'/Shop/Routes/api/orders.php');

    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(2);
});

it('does not see an added file with validate = none', function (): void {
    config()->set('routify.cache.validate', 'none');
    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(1);

    routifyWriteFile($this->root.'/Shop/Routes/api/orders.php');

    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(1);
});

it('validates once per process under auto while running unit tests', function (): void {
    config()->set('routify.cache.validate', 'auto');
    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(1);

    routifyWriteFile($this->root.'/Shop/Routes/api/orders.php');
    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(1);

    DirectorySignature::flushProcessMemo();
    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(2);
});

it('validates on every request under auto in a local environment', function (): void {
    config()->set('routify.cache.validate', 'auto');
    $this->app['env'] = 'local';
    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(1);

    routifyWriteFile($this->root.'/Shop/Routes/api/orders.php');

    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(2);
});

it('skips signature validation under auto in production', function (): void {
    config()->set('routify.cache.validate', 'auto');
    $this->app['env'] = 'production';
    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(1);

    routifyWriteFile($this->root.'/Shop/Routes/api/orders.php');
    DirectorySignature::flushProcessMemo();

    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(1);
});

it('defaults to auto when the key is absent from a published 1.1 config', function (): void {
    config()->set('routify.cache', ['enabled' => true, 'key' => 'routify:files', 'store' => null]);
    $this->app['env'] = 'local';
    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(1);

    routifyWriteFile($this->root.'/Shop/Routes/api/orders.php');

    expect(nextRequestDiscoverer($this->app)->discoverInFolder($this->root, 'api'))->toHaveCount(2);
});

it('rejects an unknown validate value', function (): void {
    config()->set('routify.cache.validate', 'sometimes');

    expect(fn () => nextRequestDiscoverer($this->app))
        ->toThrow(InvalidConfigurationException::class, 'routify.cache.validate');
});
```

- [ ] **Étape 2 : vérifier l'échec**

Run : `vendor/bin/pest tests/Feature/CacheValidationModeTest.php`
Attendu : FAIL sur les cas `signature`, `auto` local, défaut et valeur inconnue.

- [ ] **Étape 3 : modifier `src/RoutifyServiceProvider.php`**

Ajouter aux `use` :

```php
use Kirago\Routify\Discovery\DirectorySignature;
use Kirago\Routify\Exceptions\InvalidConfigurationException;
```

Dans `register()`, remplacer la construction du `CachedRouteDiscoverer` par :

```php
                $discoverer = new CachedRouteDiscoverer(
                    $discoverer,
                    $cache,
                    (string) $config->get('routify.cache.key', 'routify:files'),
                    $this->signatureFor($config->get('routify.cache.validate', 'auto')),
                );
```

Ajouter la méthode privée, avant `isMaintenanceCommand()` :

```php
    /**
     * Resolve routify.cache.validate (ADR-0015). Production never walks the
     * tree; test runs walk it once per process (code does not change during
     * a run); any other environment walks it once per request.
     */
    private function signatureFor(mixed $mode): ?DirectorySignature
    {
        return match ($mode) {
            'none' => null,
            'signature' => new DirectorySignature,
            'auto' => match (true) {
                $this->app->environment('production') => null,
                $this->app->runningUnitTests() => new DirectorySignature(perProcess: true),
                default => new DirectorySignature,
            },
            default => throw new InvalidConfigurationException(sprintf(
                'routify.cache.validate must be one of: auto, signature, none; %s given.',
                is_string($mode) ? '"'.$mode.'"' : get_debug_type($mode),
            )),
        };
    }
```

- [ ] **Étape 4 : modifier `config/routify.php`**

Remplacer le bloc doc et le tableau de la section cache par :

```php
    /*
    |--------------------------------------------------------------------------
    | Cache of the discovery result
    |--------------------------------------------------------------------------
    |
    | Filesystem scans cost milliseconds per stack on every boot. Enable
    | this in production: the list of discovered files is then memoised
    | on the configured cache store. Use `php artisan routify:cache` to
    | warm it and `php artisan routify:clear` to invalidate after a deploy.
    | `php artisan routify:optimize` does both in one call — perfect for
    | CI/CD pipelines.
    |
    | A cached entry is always dropped when one of its files no longer
    | exists. `validate` decides whether Routify also detects ADDED or
    | renamed files, by comparing a fingerprint of the scanned tree (the
    | names of every entry under each path) with the one stored alongside
    | the entry:
    |
    |   - auto      : the default. No fingerprint in production (warm the
    |                 cache at deploy time with routify:optimize); once per
    |                 PHP process while running tests (code does not change
    |                 during a run); on every request anywhere else, so a
    |                 new route file is picked up locally without
    |                 routify:clear.
    |   - signature : fingerprint checked on every request, everywhere.
    |   - none      : only the missing-file check (1.1 behaviour).
    |
    | Checking the fingerprint walks the whole tree: roughly two thirds of
    | the cost of a full scan, still far cheaper than one scan per stack.
    |
    */
    'cache' => [
        'enabled' => env('ROUTIFY_CACHE', true),
        'key' => 'routify:files',
        'store' => null,
        'validate' => env('ROUTIFY_CACHE_VALIDATE', 'auto'),
    ],
```

- [ ] **Étape 5 : vider le memo par processus avant chaque test Feature**

Dans `tests/TestCase.php`, ajouter `use Kirago\Routify\Discovery\DirectorySignature;` et la méthode :

```php
    protected function setUp(): void
    {
        parent::setUp();

        // auto mode memoises the tree signature per PHP process while
        // running tests; each test starts from a clean slate.
        DirectorySignature::flushProcessMemo();
    }
```

- [ ] **Étape 6 : vérifier le succès**

Run : `vendor/bin/pest`
Attendu : tous verts.

Run : `vendor/bin/phpstan analyse`
Attendu : `[OK] No errors`.

- [ ] **Étape 7 : commit**

```bash
git add src/RoutifyServiceProvider.php config/routify.php tests/TestCase.php tests/Feature/CacheValidationModeTest.php
git commit -m "feat(cache): routify.cache.validate (auto|signature|none), auto by environment"
```

---

### Tâche 5 : extraire `StackRouteRegistrar` du manager

**Fichiers :**
- Créer : `src/Support/StackRouteRegistrar.php`
- Modifier : `src/RoutifyManager.php`
- Test : `tests/Feature/StackRouteRegistrarTest.php`

- [ ] **Étape 1 : écrire les tests qui échouent**

```php
<?php

declare(strict_types=1);

use Illuminate\Routing\Router;
use Kirago\Routify\Support\StackConfig;
use Kirago\Routify\Support\StackRouteRegistrar;

it('registers an http file with the stack middleware, prefix, name prefix and domain', function (): void {
    $root = routifyTempTree([
        'Shop/Routes/api/products.php' => routifyRouteFile("Route::get('/products', fn () => 'p')->name('products.index');"),
    ]);
    $stack = StackConfig::fromArray('api', [
        'middleware' => ['api'], 'prefix' => 'api', 'name' => 'api.', 'domain' => 'shop.test',
    ]);
    /** @var Router $router */
    $router = $this->app['router'];

    $touched = StackRouteRegistrar::register($router, $stack, $root.'/Shop/Routes/api/products.php');
    $router->getRoutes()->refreshNameLookups();

    $route = $router->getRoutes()->getByName('api.products.index');
    expect($touched)->toBeTrue()
        ->and($route)->not->toBeNull()
        ->and($route->uri())->toBe('api/products')
        ->and($route->getDomain())->toBe('shop.test')
        ->and($route->middleware())->toContain('api');
});

it('requires a cli file without touching the router', function (): void {
    $root = routifyTempTree(['Shop/Routes/console/schedule.php']);
    $stack = StackConfig::fromArray('console', []);

    expect(StackRouteRegistrar::register($this->app['router'], $stack, $root.'/Shop/Routes/console/schedule.php'))
        ->toBeFalse();
});
```

- [ ] **Étape 2 : vérifier l'échec**

Run : `vendor/bin/pest tests/Feature/StackRouteRegistrarTest.php`
Attendu : FAIL, classe introuvable.

- [ ] **Étape 3 : créer `src/Support/StackRouteRegistrar.php`**

```php
<?php

declare(strict_types=1);

namespace Kirago\Routify\Support;

use Illuminate\Routing\Router;

/**
 * Registers ONE route file the way its stack dictates. Shared by the
 * manager (application router) and routify:doctor (isolated router).
 */
final class StackRouteRegistrar
{
    /**
     * @return bool true when the router was touched (http context)
     */
    public static function register(Router $router, StackConfig $stack, string $file): bool
    {
        if ($stack->context !== StackConfig::CONTEXT_HTTP) {
            require_once $file;

            return false;
        }

        $group = $router;

        if ($stack->middleware !== []) {
            $group = $group->middleware($stack->middleware);
        }
        if ($stack->prefix !== null) {
            $group = $group->prefix($stack->prefix);
        }
        if ($stack->namePrefix !== null) {
            $group = $group->name($stack->namePrefix);
        }
        if ($stack->domain !== null) {
            $group = $group->domain($stack->domain);
        }

        $group->group($file);

        return true;
    }
}
```

- [ ] **Étape 4 : déléguer depuis `src/RoutifyManager.php`**

Ajouter `use Kirago\Routify\Support\StackRouteRegistrar;` et remplacer **tout le corps** de la
méthode privée `registerRouteFile()` par :

```php
    private function registerRouteFile(StackConfig $stack, string $file): bool
    {
        return StackRouteRegistrar::register($this->router, $stack, $file);
    }
```

- [ ] **Étape 5 : vérifier le succès**

Run : `vendor/bin/pest`
Attendu : tous verts (le comportement du manager est inchangé).

- [ ] **Étape 6 : commit**

```bash
git add src/Support/StackRouteRegistrar.php src/RoutifyManager.php tests/Feature/StackRouteRegistrarTest.php
git commit -m "refactor(manager): extract StackRouteRegistrar for reuse by routify:doctor"
```

---

### Tâche 6 : `DiscoveredFile` et `StackInventory`

**Fichiers :**
- Créer : `src/Support/DiscoveredFile.php`, `src/Support/StackInventory.php`
- Test : `tests/Unit/StackInventoryTest.php`

- [ ] **Étape 1 : écrire les tests qui échouent**

```php
<?php

declare(strict_types=1);

use Kirago\Routify\Discovery\FilesystemRouteDiscoverer;
use Kirago\Routify\Support\DiscoveredFile;
use Kirago\Routify\Support\StackConfig;
use Kirago\Routify\Support\StackInventory;

it('lists each file once with how it was matched', function (): void {
    $root = routifyTempTree([
        'Shop/Routes/api.php',              // pattern only
        'Shop/Routes/api/products.php',     // folder only
        'Shop/Routes/api/api-legacy.php',   // pattern AND folder
    ]);
    $stack = StackConfig::fromArray('api', ['pattern' => 'api*.php']);

    $files = (new StackInventory(new FilesystemRouteDiscoverer))->files($stack, [$root]);

    $byRelative = [];
    foreach ($files as $file) {
        $byRelative[$file->relative] = $file->matchedBy;
    }
    expect($byRelative)->toBe([
        'Shop/Routes/api.php' => DiscoveredFile::MATCHED_BY_PATTERN,
        'Shop/Routes/api/api-legacy.php' => DiscoveredFile::MATCHED_BY_BOTH,
        'Shop/Routes/api/products.php' => DiscoveredFile::MATCHED_BY_FOLDER,
    ]);
});

it('exposes absolute path and normalised base path', function (): void {
    $root = routifyTempTree(['Shop/Routes/api/products.php']);
    $stack = StackConfig::fromArray('api', []);

    [$file] = (new StackInventory(new FilesystemRouteDiscoverer))->files($stack, [$root]);

    expect($file->path)->toBe($root.'/Shop/Routes/api/products.php')
        ->and($file->basePath)->toBe($root);
});

it('returns an empty list when nothing matches', function (): void {
    $root = routifyTempTree(['Shop/Misc/helper.php']);
    $stack = StackConfig::fromArray('admin', []);

    expect((new StackInventory(new FilesystemRouteDiscoverer))->files($stack, [$root]))->toBe([]);
});
```

- [ ] **Étape 2 : vérifier l'échec**

Run : `vendor/bin/pest tests/Unit/StackInventoryTest.php`
Attendu : FAIL, classes introuvables.

- [ ] **Étape 3 : créer `src/Support/DiscoveredFile.php`**

```php
<?php

declare(strict_types=1);

namespace Kirago\Routify\Support;

final readonly class DiscoveredFile
{
    public const MATCHED_BY_PATTERN = 'pattern';

    public const MATCHED_BY_FOLDER = 'folder';

    public const MATCHED_BY_BOTH = 'both';

    public function __construct(
        public string $path,
        public string $relative,
        public string $basePath,
        public string $matchedBy,
    ) {}
}
```

- [ ] **Étape 4 : créer `src/Support/StackInventory.php`**

```php
<?php

declare(strict_types=1);

namespace Kirago\Routify\Support;

use Kirago\Routify\Contracts\RouteDiscoverer;

/**
 * The files of one stack across the given paths, each listed once with the
 * discovery mode(s) that matched it. Used by routify:list --json and
 * routify:doctor.
 */
final class StackInventory
{
    public function __construct(private readonly RouteDiscoverer $discoverer) {}

    /**
     * @param  list<string>  $paths  existing base paths (discover() throws on a missing one)
     * @return list<DiscoveredFile>
     */
    public function files(StackConfig $stack, array $paths): array
    {
        $found = [];

        foreach ($paths as $basePath) {
            $byPattern = $stack->pattern === null ? [] : $this->discoverer->discover($basePath, $stack->pattern);
            $byFolder = $this->discoverer->discoverInFolder($basePath, $stack->name);

            $all = array_values(array_unique(array_merge($byPattern, $byFolder)));
            sort($all);

            foreach ($all as $path) {
                if (isset($found[$path])) {
                    continue;
                }

                $inPattern = in_array($path, $byPattern, true);
                $inFolder = in_array($path, $byFolder, true);

                $found[$path] = new DiscoveredFile(
                    path: $path,
                    relative: self::relative($basePath, $path),
                    basePath: self::normalize($basePath),
                    matchedBy: match (true) {
                        $inPattern && $inFolder => DiscoveredFile::MATCHED_BY_BOTH,
                        $inPattern => DiscoveredFile::MATCHED_BY_PATTERN,
                        default => DiscoveredFile::MATCHED_BY_FOLDER,
                    },
                );
            }
        }

        return array_values($found);
    }

    private static function relative(string $basePath, string $path): string
    {
        $base = self::normalize($basePath).'/';

        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }

    private static function normalize(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }
}
```

- [ ] **Étape 5 : vérifier le succès**

Run : `vendor/bin/pest tests/Unit/StackInventoryTest.php`
Attendu : 3 passed.

- [ ] **Étape 6 : commit**

```bash
git add src/Support/DiscoveredFile.php src/Support/StackInventory.php tests/Unit/StackInventoryTest.php
git commit -m "feat(support): StackInventory lists a stack's files with their matching mode"
```

---

### Tâche 7 : `routify:list --json` et stack inconnue

**Fichiers :**
- Modifier : `src/Commands/ListCommand.php`
- Test : `tests/Feature/ListJsonTest.php`

- [ ] **Étape 1 : écrire les tests qui échouent**

```php
<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

/**
 * @return array<string, mixed>
 */
function routifyListJson(array $options = []): array
{
    $exit = Artisan::call('routify:list', ['--json' => true] + $options);
    expect($exit)->toBe(0);

    return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
}

it('outputs schema 1 with paths and every stack configuration', function (): void {
    $json = routifyListJson();

    expect($json['schema'])->toBe(1)
        ->and($json['paths'])->toBe([str_replace('\\', '/', dirname(__DIR__).'/fixtures/modules')])
        ->and(array_column($json['stacks'], 'name'))->toBe(['web', 'api', 'console', 'channels']);

    $api = $json['stacks'][1];
    expect($api)->toMatchArray([
        'name' => 'api',
        'enabled' => true,
        'context' => 'http',
        'pattern' => 'api*.php',
        'middleware' => ['api'],
        'prefix' => 'api',
        'name_prefix' => 'api.',
        'domain' => null,
    ]);
});

it('reports how each file was matched', function (): void {
    $api = routifyListJson(['--stack' => 'api'])['stacks'][0];
    $matched = array_column($api['files'], 'matched_by', 'relative');

    expect($matched['ModuleA/Routes/api.php'])->toBe('pattern')
        ->and($matched['ModuleF/Routes/api/billing.php'])->toBe('folder');
});

it('reports a file matched by both modes once, as both', function (): void {
    $root = routifyTempTree(['Shop/Routes/api/api-legacy.php']);
    config()->set('routify.paths', [$root]);

    $api = routifyListJson(['--stack' => 'api'])['stacks'][0];

    expect($api['files'])->toHaveCount(1)
        ->and($api['files'][0])->toBe([
            'path' => $root.'/Shop/Routes/api/api-legacy.php',
            'relative' => 'Shop/Routes/api/api-legacy.php',
            'base_path' => $root,
            'matched_by' => 'both',
        ]);
});

it('lists disabled stacks with no files', function (): void {
    config()->set('routify.stacks.channels.enabled', false);

    $channels = routifyListJson(['--stack' => 'channels'])['stacks'][0];

    expect($channels['enabled'])->toBeFalse()
        ->and($channels['files'])->toBe([]);
});

it('fails on an unknown stack, in json and table mode', function (): void {
    expect(Artisan::call('routify:list', ['--stack' => 'nope', '--json' => true]))->toBe(1);

    $this->artisan('routify:list --stack=nope')
        ->assertFailed()
        ->expectsOutputToContain('Unknown Routify stack "nope"');
});
```

- [ ] **Étape 2 : vérifier l'échec**

Run : `vendor/bin/pest tests/Feature/ListJsonTest.php`
Attendu : FAIL (`--json` option does not exist).

- [ ] **Étape 3 : réécrire `src/Commands/ListCommand.php`**

```php
<?php

declare(strict_types=1);

namespace Kirago\Routify\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as Config;
use Kirago\Routify\Contracts\RouteDiscoverer;
use Kirago\Routify\Support\DiscoveredFile;
use Kirago\Routify\Support\StackConfig;
use Kirago\Routify\Support\StackInventory;
use Symfony\Component\Console\Output\OutputInterface;

final class ListCommand extends Command
{
    public const JSON_SCHEMA = 1;

    /** @var string */
    protected $signature = 'routify:list
        {--stack= : Restrict the listing to a single stack}
        {--json : Output machine-readable JSON (schema 1)}';

    /** @var string */
    protected $description = 'List every Routify-discovered route file, grouped by stack.';

    public function handle(RouteDiscoverer $discoverer, Config $config): int
    {
        $stacks = [];
        foreach ((array) $config->get('routify.stacks', []) as $name => $raw) {
            $stacks[] = StackConfig::fromArray((string) $name, (array) $raw);
        }
        $paths = array_values(array_filter((array) $config->get('routify.paths', []), 'is_string'));

        $filter = $this->option('stack');
        $filter = is_string($filter) && $filter !== '' ? $filter : null;

        if ($filter !== null && ! in_array($filter, array_map(fn (StackConfig $s): string => $s->name, $stacks), true)) {
            $this->components->error(sprintf('Unknown Routify stack "%s".', $filter));

            return self::FAILURE;
        }

        if ($filter !== null) {
            $stacks = array_values(array_filter($stacks, fn (StackConfig $s): bool => $s->name === $filter));
        }

        return $this->option('json')
            ? $this->renderJson($discoverer, $stacks, $paths)
            : $this->renderTable($discoverer, $stacks, $paths);
    }

    /**
     * @param  list<StackConfig>  $stacks
     * @param  list<string>  $paths
     */
    private function renderJson(RouteDiscoverer $discoverer, array $stacks, array $paths): int
    {
        $inventory = new StackInventory($discoverer);

        $payload = [
            'schema' => self::JSON_SCHEMA,
            'paths' => array_map(fn (string $p): string => rtrim(str_replace('\\', '/', $p), '/'), $paths),
            'stacks' => [],
        ];

        foreach ($stacks as $stack) {
            $files = $stack->enabled ? $inventory->files($stack, $paths) : [];

            $payload['stacks'][] = [
                'name' => $stack->name,
                'enabled' => $stack->enabled,
                'context' => $stack->context,
                'pattern' => $stack->pattern,
                'middleware' => $stack->middleware,
                'prefix' => $stack->prefix,
                'name_prefix' => $stack->namePrefix,
                'domain' => $stack->domain,
                'files' => array_map(fn (DiscoveredFile $f): array => [
                    'path' => $f->path,
                    'relative' => $f->relative,
                    'base_path' => $f->basePath,
                    'matched_by' => $f->matchedBy,
                ], $files),
            ];
        }

        $this->output->writeln(
            json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            OutputInterface::OUTPUT_RAW,
        );

        return self::SUCCESS;
    }

    /**
     * Unchanged 1.1 table output.
     *
     * @param  list<StackConfig>  $stacks
     * @param  list<string>  $paths
     */
    private function renderTable(RouteDiscoverer $discoverer, array $stacks, array $paths): int
    {
        $rows = [];
        foreach ($stacks as $stack) {
            if (! $stack->enabled) {
                continue;
            }

            foreach ($paths as $path) {
                if ($stack->pattern !== null) {
                    foreach ($discoverer->discover($path, $stack->pattern) as $file) {
                        $rows[] = self::row($stack, $path, $file, $stack->pattern);
                    }
                }
                foreach ($discoverer->discoverInFolder($path, $stack->name) as $file) {
                    $rows[] = self::row($stack, $path, $file, '(by-folder)');
                }
            }
        }

        if ($rows === []) {
            $this->components->warn('No Routify route files discovered.');

            return self::SUCCESS;
        }

        $this->table(['Stack', 'Path', 'File', 'Pattern', 'Middleware', 'Prefix'], $rows);

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private static function row(StackConfig $stack, string $path, string $file, string $pattern): array
    {
        return [
            $stack->name,
            $path,
            ltrim(str_replace([$path, '\\'], ['', '/'], $file), '/'),
            $pattern,
            $stack->middleware === [] ? '-' : implode(', ', $stack->middleware),
            $stack->prefix ?? '-',
        ];
    }
}
```

- [ ] **Étape 4 : vérifier le succès**

Run : `vendor/bin/pest`
Attendu : tous verts, y compris les tests 1.1 de `CommandsTest.php` (sortie tableau inchangée).

- [ ] **Étape 5 : commit**

```bash
git add src/Commands/ListCommand.php tests/Feature/ListJsonTest.php
git commit -m "feat(commands): routify:list --json (schema 1), fail on unknown stack"
```

---

### Tâche 8 : `Finding` et le service `Doctor`

**Fichiers :**
- Créer : `src/Support/Finding.php`, `src/Support/Doctor.php`
- Test : `tests/Feature/DoctorTest.php`

- [ ] **Étape 1 : écrire les tests qui échouent**

```php
<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Kirago\Routify\Contracts\RouteDiscoverer;
use Kirago\Routify\Support\Doctor;
use Kirago\Routify\Support\Finding;

/**
 * @param  array<string, array<string, mixed>>|null  $stacks
 */
function doctorConfigure(string $root, ?array $stacks = null): void
{
    config()->set('routify.paths', [$root]);
    config()->set('routify.stacks', $stacks ?? [
        'web' => ['pattern' => null, 'middleware' => ['web']],
        'api' => ['pattern' => null, 'middleware' => ['api'], 'prefix' => 'api', 'name' => 'api.'],
    ]);
}

/**
 * @return list<Finding>
 */
function doctorRun(): array
{
    return app(Doctor::class)->diagnose();
}

/**
 * @param  list<Finding>  $findings
 */
function doctorFinding(array $findings, string $code): ?Finding
{
    foreach ($findings as $finding) {
        if ($finding->code === $code) {
            return $finding;
        }
    }

    return null;
}

function healthyTree(): string
{
    return routifyTempTree([
        'Shop/Routes/web/home.php' => routifyRouteFile("Route::get('/', fn () => 'home')->name('home');"),
        'Shop/Routes/api/products.php' => routifyRouteFile("Route::get('/products', fn () => 'p')->name('products.index');"),
    ]);
}

it('reports nothing on a healthy configuration', function (): void {
    doctorConfigure(healthyTree());

    expect(doctorRun())->toBe([]);
});

it('reports a configured path that does not exist as an error', function (): void {
    $root = healthyTree();
    doctorConfigure($root);
    config()->set('routify.paths', [$root, $root.'/nope']);

    $finding = doctorFinding(doctorRun(), 'path_missing');

    expect($finding?->level)->toBe(Finding::ERROR);
});

it('reports an invalid stack as an error', function (): void {
    doctorConfigure(healthyTree(), [
        'web' => ['pattern' => null, 'middleware' => ['web']],
        'bad' => ['middleware' => 'web'],
    ]);

    $finding = doctorFinding(doctorRun(), 'stack_invalid');

    expect($finding?->level)->toBe(Finding::ERROR)
        ->and($finding?->stack)->toBe('bad');
});

it('warns about an enabled stack that loads no file', function (): void {
    doctorConfigure(healthyTree(), [
        'web' => ['pattern' => null, 'middleware' => ['web']],
        'admin' => ['pattern' => null, 'middleware' => ['web']],
    ]);

    $finding = doctorFinding(doctorRun(), 'stack_empty');

    expect($finding?->level)->toBe(Finding::WARNING)
        ->and($finding?->stack)->toBe('admin');
});

it('warns about an http stack file that registers no route', function (): void {
    $root = healthyTree();
    routifyWriteFile($root.'/Shop/Routes/api/helpers.php', "<?php\n\n// not a route file\n");
    doctorConfigure($root);

    $finding = doctorFinding(doctorRun(), 'file_without_routes');

    expect($finding?->level)->toBe(Finding::WARNING)
        ->and($finding?->file)->toBe('Shop/Routes/api/helpers.php');
});

it('reports a file that throws while loading as an error', function (): void {
    $root = healthyTree();
    routifyWriteFile($root.'/Shop/Routes/web/broken.php', "<?php\n\nthrow new RuntimeException('boom');\n");
    doctorConfigure($root);

    $finding = doctorFinding(doctorRun(), 'file_load_failed');

    expect($finding?->level)->toBe(Finding::ERROR)
        ->and($finding?->message)->toContain('boom');
});

it('warns about a route name registered twice, listing both files', function (): void {
    $root = healthyTree();
    routifyWriteFile($root.'/Blog/Routes/api/posts.php', routifyRouteFile("Route::get('/posts', fn () => 'x')->name('products.index');"));
    doctorConfigure($root);

    $finding = doctorFinding(doctorRun(), 'duplicate_route_name');

    expect($finding?->level)->toBe(Finding::WARNING)
        ->and($finding?->message)->toContain('api.products.index')
        ->and($finding?->files)->toBe(['Blog/Routes/api/posts.php', 'Shop/Routes/api/products.php']);
});

it('never touches the application router', function (): void {
    doctorConfigure(healthyTree());
    $router = app('router');
    $before = count($router->getRoutes()->getRoutes());

    doctorRun();

    expect(count(app('router')->getRoutes()->getRoutes()))->toBe($before)
        ->and(Route::getFacadeRoot())->toBe($router);
});

it('reports a cold cache as info', function (): void {
    doctorConfigure(healthyTree());
    config()->set('routify.cache.enabled', true);

    $finding = doctorFinding(doctorRun(), 'cache_cold');

    expect($finding?->level)->toBe(Finding::INFO);
});

it('warns about a cached discovery that no longer matches the filesystem', function (): void {
    $root = healthyTree();
    doctorConfigure($root);
    config()->set('routify.cache.enabled', true);
    config()->set('routify.cache.validate', 'none');
    $this->app->forgetInstance(RouteDiscoverer::class);
    $this->artisan('routify:cache')->assertSuccessful();

    routifyWriteFile($root.'/Shop/Routes/api/orders.php', routifyRouteFile("Route::get('/orders', fn () => 'o')->name('orders.index');"));

    $finding = doctorFinding(doctorRun(), 'cache_stale');

    expect($finding?->level)->toBe(Finding::WARNING)
        ->and($finding?->stack)->toBe('api');
});

it('warns when the cache is disabled in production', function (): void {
    doctorConfigure(healthyTree());
    $this->app['env'] = 'production';

    $finding = doctorFinding(doctorRun(), 'cache_disabled_in_production');

    expect($finding?->level)->toBe(Finding::WARNING);
});

it('serialises a finding without null keys', function (): void {
    $finding = new Finding(Finding::WARNING, 'stack_empty', 'msg', stack: 'admin');

    expect($finding->toArray())->toBe([
        'level' => 'warning',
        'code' => 'stack_empty',
        'message' => 'msg',
        'stack' => 'admin',
    ]);
});
```

- [ ] **Étape 2 : vérifier l'échec**

Run : `vendor/bin/pest tests/Feature/DoctorTest.php`
Attendu : FAIL, classes introuvables.

- [ ] **Étape 3 : créer `src/Support/Finding.php`**

```php
<?php

declare(strict_types=1);

namespace Kirago\Routify\Support;

final readonly class Finding
{
    public const ERROR = 'error';

    public const WARNING = 'warning';

    public const INFO = 'info';

    /**
     * @param  list<string>  $files
     */
    public function __construct(
        public string $level,
        public string $code,
        public string $message,
        public ?string $stack = null,
        public ?string $file = null,
        public array $files = [],
    ) {}

    /**
     * @return array<string, string|list<string>>
     */
    public function toArray(): array
    {
        $data = ['level' => $this->level, 'code' => $this->code, 'message' => $this->message];

        if ($this->stack !== null) {
            $data['stack'] = $this->stack;
        }
        if ($this->file !== null) {
            $data['file'] = $this->file;
        }
        if ($this->files !== []) {
            $data['files'] = $this->files;
        }

        return $data;
    }
}
```

- [ ] **Étape 4 : créer `src/Support/Doctor.php`**

```php
<?php

declare(strict_types=1);

namespace Kirago\Routify\Support;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Kirago\Routify\Discovery\CachedRouteDiscoverer;
use Kirago\Routify\Discovery\FilesystemRouteDiscoverer;
use Kirago\Routify\Exceptions\InvalidConfigurationException;
use Throwable;

/**
 * Every check behind `routify:doctor` (ADR-0017). Reads the real filesystem
 * through a fresh, uncached discoverer, and loads http route files into an
 * ISOLATED router: the application router is never modified.
 */
final class Doctor
{
    public function __construct(
        private readonly Application $app,
        private readonly Config $config,
        private readonly CacheFactory $cache,
    ) {}

    /**
     * @return list<Finding>
     */
    public function diagnose(): array
    {
        [$paths, $findings] = $this->checkPaths();
        [$stacks, $stackFindings] = $this->checkStacks();
        $findings = [...$findings, ...$stackFindings];

        $discoverer = new FilesystemRouteDiscoverer;
        $inventory = new StackInventory($discoverer);

        /** @var array<string, list<string>> $routeNames name => files declaring it */
        $routeNames = [];

        foreach ($stacks as $stack) {
            if (! $stack->enabled) {
                continue;
            }

            $files = $inventory->files($stack, $paths);

            if ($files === []) {
                $findings[] = new Finding(
                    Finding::WARNING,
                    'stack_empty',
                    sprintf('Stack "%s" is enabled but no route file was discovered for it.', $stack->name),
                    stack: $stack->name,
                );

                continue;
            }

            if ($stack->context !== StackConfig::CONTEXT_HTTP) {
                continue;
            }

            foreach ($files as $file) {
                $finding = $this->inspectHttpFile($stack, $file, $routeNames);
                if ($finding !== null) {
                    $findings[] = $finding;
                }
            }
        }

        ksort($routeNames);
        foreach ($routeNames as $name => $owners) {
            if (count($owners) > 1) {
                sort($owners);
                $findings[] = new Finding(
                    Finding::WARNING,
                    'duplicate_route_name',
                    sprintf('Route name "%s" is registered %d times; route() will only resolve the last one.', $name, count($owners)),
                    files: $owners,
                );
            }
        }

        if ($this->config->get('routify.cache.enabled')) {
            $findings = [...$findings, ...$this->checkCache($stacks, $paths, $discoverer)];
        } elseif ($this->app->environment('production')) {
            $findings[] = new Finding(
                Finding::WARNING,
                'cache_disabled_in_production',
                'The discovery cache is disabled in production: every request scans the filesystem. Set ROUTIFY_CACHE=true and run php artisan routify:optimize on deploy.',
            );
        }

        return $findings;
    }

    /**
     * @return array{0: list<string>, 1: list<Finding>}
     */
    private function checkPaths(): array
    {
        $existing = [];
        $findings = [];

        foreach ((array) $this->config->get('routify.paths', []) as $path) {
            if (! is_string($path)) {
                continue;
            }
            if (! is_dir($path)) {
                $findings[] = new Finding(
                    Finding::ERROR,
                    'path_missing',
                    sprintf('Configured path "%s" does not exist.', $path),
                );

                continue;
            }
            $existing[] = $path;
        }

        return [$existing, $findings];
    }

    /**
     * @return array{0: list<StackConfig>, 1: list<Finding>}
     */
    private function checkStacks(): array
    {
        $raw = $this->config->get('routify.stacks', []);

        if (! is_array($raw)) {
            return [[], [new Finding(Finding::ERROR, 'stack_invalid', 'routify.stacks must be an array.')]];
        }

        $stacks = [];
        $findings = [];

        foreach ($raw as $name => $config) {
            try {
                $stacks[] = StackConfig::fromArray((string) $name, (array) $config);
            } catch (InvalidConfigurationException $e) {
                $findings[] = new Finding(Finding::ERROR, 'stack_invalid', $e->getMessage(), stack: (string) $name);
            }
        }

        return [$stacks, $findings];
    }

    /**
     * Load one http file into an isolated router. Route files use the Route
     * facade, so the facade is pointed at the isolated router for the time
     * of the load and restored afterwards.
     *
     * @param  array<string, list<string>>  $routeNames
     */
    private function inspectHttpFile(StackConfig $stack, DiscoveredFile $file, array &$routeNames): ?Finding
    {
        $router = new Router($this->app->make(Dispatcher::class), $this->app);
        $original = Route::getFacadeRoot();

        Route::swap($router);
        try {
            StackRouteRegistrar::register($router, $stack, $file->path);
        } catch (Throwable $e) {
            return new Finding(
                Finding::ERROR,
                'file_load_failed',
                sprintf('%s could not be loaded: %s', $file->relative, $e->getMessage()),
                stack: $stack->name,
                file: $file->relative,
            );
        } finally {
            Route::swap($original);
        }

        $routes = $router->getRoutes()->getRoutes();

        if ($routes === []) {
            return new Finding(
                Finding::WARNING,
                'file_without_routes',
                sprintf('%s is loaded by stack "%s" but registers no route. Move it out of the stack folder if it is not a route file.', $file->relative, $stack->name),
                stack: $stack->name,
                file: $file->relative,
            );
        }

        foreach ($routes as $route) {
            $name = $route->getName();
            if ($name !== null) {
                $routeNames[$name][] = $file->relative;
            }
        }

        return null;
    }

    /**
     * @param  list<StackConfig>  $stacks
     * @param  list<string>  $paths
     * @return list<Finding>
     */
    private function checkCache(array $stacks, array $paths, FilesystemRouteDiscoverer $discoverer): array
    {
        $store = $this->cache->store(self::nullableString($this->config->get('routify.cache.store')));
        $prefix = (string) $this->config->get('routify.cache.key', 'routify:files');
        $findings = [];

        foreach ($stacks as $stack) {
            if (! $stack->enabled) {
                continue;
            }

            $stale = false;
            $cold = false;

            foreach ($paths as $path) {
                $checks = [];
                if ($stack->pattern !== null) {
                    $checks[] = [
                        CachedRouteDiscoverer::cacheKey($prefix, $path, $stack->pattern),
                        $discoverer->discover($path, $stack->pattern),
                    ];
                }
                $checks[] = [
                    CachedRouteDiscoverer::folderCacheKey($prefix, $path, $stack->name),
                    $discoverer->discoverInFolder($path, $stack->name),
                ];

                foreach ($checks as [$key, $fresh]) {
                    $entry = $store->get($key);
                    if ($entry === null) {
                        $cold = true;
                    } elseif (CachedRouteDiscoverer::filesFromEntry($entry) !== $fresh) {
                        $stale = true;
                    }
                }
            }

            if ($stale) {
                $findings[] = new Finding(
                    Finding::WARNING,
                    'cache_stale',
                    sprintf('Cached discovery for stack "%s" no longer matches the filesystem. Run php artisan routify:optimize.', $stack->name),
                    stack: $stack->name,
                );
            } elseif ($cold) {
                $findings[] = new Finding(
                    Finding::INFO,
                    'cache_cold',
                    sprintf('No cached discovery for stack "%s" yet. Run php artisan routify:cache.', $stack->name),
                    stack: $stack->name,
                );
            }
        }

        return $findings;
    }

    private static function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
```

- [ ] **Étape 5 : vérifier le succès**

Run : `vendor/bin/pest tests/Feature/DoctorTest.php`
Attendu : 13 passed.

Run : `vendor/bin/phpstan analyse`
Attendu : `[OK] No errors`. Si PHPStan rejette `Route::swap($original)` (type `mixed`), ajouter
`/** @var Router $original */` au-dessus de l'affectation de `$original`.

- [ ] **Étape 6 : commit**

```bash
git add src/Support/Finding.php src/Support/Doctor.php tests/Feature/DoctorTest.php
git commit -m "feat(support): Doctor diagnoses paths, stacks, route files and cache (ADR-0017)"
```

---

### Tâche 9 : commande `routify:doctor`

**Fichiers :**
- Créer : `src/Commands/DoctorCommand.php`
- Modifier : `src/RoutifyServiceProvider.php`
- Test : `tests/Feature/DoctorCommandTest.php`

- [ ] **Étape 1 : écrire les tests qui échouent**

```php
<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

beforeEach(function (): void {
    // The 1.1 fixtures have no channels file: disable that stack so the
    // fixture configuration is fully healthy.
    config()->set('routify.stacks.channels.enabled', false);
});

it('says the configuration is healthy and exits 0', function (): void {
    $this->artisan('routify:doctor')
        ->assertSuccessful()
        ->expectsOutputToContain('Routify configuration looks healthy.');
});

it('exits 0 on warnings only, 1 with --strict', function (): void {
    config()->set('routify.stacks.channels.enabled', true);

    $this->artisan('routify:doctor')
        ->assertSuccessful()
        ->expectsOutputToContain('no route file was discovered');

    $this->artisan('routify:doctor --strict')->assertFailed();
});

it('exits 1 when an error is found', function (): void {
    config()->set('routify.paths', [dirname(__DIR__).'/fixtures/modules', '/definitely/missing/path']);

    $this->artisan('routify:doctor')
        ->assertFailed()
        ->expectsOutputToContain('does not exist');
});

it('outputs schema 1 json with a status and the checks', function (): void {
    config()->set('routify.stacks.channels.enabled', true);

    $exit = Artisan::call('routify:doctor', ['--json' => true]);
    $json = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($exit)->toBe(0)
        ->and($json['schema'])->toBe(1)
        ->and($json['status'])->toBe('warning')
        ->and($json['checks'][0])->toMatchArray([
            'level' => 'warning',
            'code' => 'stack_empty',
            'stack' => 'channels',
        ]);
});
```

- [ ] **Étape 2 : vérifier l'échec**

Run : `vendor/bin/pest tests/Feature/DoctorCommandTest.php`
Attendu : FAIL, `The command "routify:doctor" does not exist.`

- [ ] **Étape 3 : créer `src/Commands/DoctorCommand.php`**

```php
<?php

declare(strict_types=1);

namespace Kirago\Routify\Commands;

use Illuminate\Console\Command;
use Kirago\Routify\Support\Doctor;
use Kirago\Routify\Support\Finding;
use Symfony\Component\Console\Output\OutputInterface;

final class DoctorCommand extends Command
{
    public const JSON_SCHEMA = 1;

    /** @var string */
    protected $signature = 'routify:doctor
        {--json : Output machine-readable JSON (schema 1)}
        {--strict : Exit with a failure code on warnings too}';

    /** @var string */
    protected $description = 'Diagnose the Routify configuration, the discovered route files and the discovery cache.';

    public function handle(Doctor $doctor): int
    {
        $findings = $doctor->diagnose();

        $errors = count(array_filter($findings, fn (Finding $f): bool => $f->level === Finding::ERROR));
        $warnings = count(array_filter($findings, fn (Finding $f): bool => $f->level === Finding::WARNING));
        $infos = count($findings) - $errors - $warnings;

        $status = match (true) {
            $errors > 0 => 'error',
            $warnings > 0 => 'warning',
            default => 'ok',
        };

        if ($this->option('json')) {
            $this->output->writeln(json_encode([
                'schema' => self::JSON_SCHEMA,
                'status' => $status,
                'checks' => array_map(fn (Finding $f): array => $f->toArray(), $findings),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        } else {
            $this->renderText($findings, $errors, $warnings, $infos);
        }

        return $errors > 0 || ($warnings > 0 && $this->option('strict'))
            ? self::FAILURE
            : self::SUCCESS;
    }

    /**
     * @param  list<Finding>  $findings
     */
    private function renderText(array $findings, int $errors, int $warnings, int $infos): void
    {
        if ($findings === []) {
            $this->components->info('Routify configuration looks healthy.');

            return;
        }

        foreach ($findings as $finding) {
            $message = $finding->stack !== null
                ? sprintf('[%s] %s', $finding->stack, $finding->message)
                : $finding->message;

            if ($finding->files !== []) {
                $message .= ' ('.implode(', ', $finding->files).')';
            }

            match ($finding->level) {
                Finding::ERROR => $this->components->error($message),
                Finding::WARNING => $this->components->warn($message),
                default => $this->components->info($message),
            };
        }

        $this->line(sprintf('%d error(s), %d warning(s), %d info.', $errors, $warnings, $infos));
    }
}
```

- [ ] **Étape 4 : enregistrer la commande dans `src/RoutifyServiceProvider.php`**

Ajouter `use Kirago\Routify\Commands\DoctorCommand;` et compléter la liste :

```php
            $this->commands([
                ListCommand::class,
                CacheCommand::class,
                ClearCommand::class,
                OptimizeCommand::class,
                DoctorCommand::class,
            ]);
```

- [ ] **Étape 5 : vérifier le succès**

Run : `vendor/bin/pest`
Attendu : tous verts.

- [ ] **Étape 6 : commit**

```bash
git add src/Commands/DoctorCommand.php src/RoutifyServiceProvider.php tests/Feature/DoctorCommandTest.php
git commit -m "feat(commands): routify:doctor with --json and --strict"
```

---

### Tâche 10 : ressources Laravel Boost

**Fichiers :**
- Créer : `resources/boost/guidelines/core.blade.php`
- Créer : `resources/boost/skills/laravel-routify-development/SKILL.md`
- Créer : `resources/boost/skills/laravel-routify-development/references/routify-guide.md`
- Test : `tests/Feature/BoostResourcesTest.php`

- [ ] **Étape 1 : écrire les tests qui échouent**

```php
<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;

function boostPath(string $relative): string
{
    return dirname(__DIR__, 2).'/resources/boost/'.$relative;
}

it('ships a guideline that Blade can render and that points to the skill', function (): void {
    $rendered = Blade::render((string) file_get_contents(boostPath('guidelines/core.blade.php')));

    expect($rendered)->toContain('Routify')
        ->and($rendered)->toContain('laravel-routify-development');
});

it('ships a skill whose frontmatter Boost can read', function (): void {
    $skill = (string) file_get_contents(boostPath('skills/laravel-routify-development/SKILL.md'));

    expect($skill)->toStartWith("---\n")
        ->and($skill)->toMatch('/^name: laravel-routify-development$/m')
        ->and($skill)->toMatch('/^description: .{40,}$/m')
        ->and($skill)->toContain('routify:list --json')
        ->and($skill)->toContain('routify:doctor');
});

it('ships the reference the skill points to', function (): void {
    expect(is_file(boostPath('skills/laravel-routify-development/references/routify-guide.md')))->toBeTrue();
});
```

- [ ] **Étape 2 : vérifier l'échec**

Run : `vendor/bin/pest tests/Feature/BoostResourcesTest.php`
Attendu : FAIL, fichiers absents.

- [ ] **Étape 3 : créer `resources/boost/guidelines/core.blade.php`**

```markdown
{{-- Laravel Routify guidelines for AI code assistants --}}
{{-- Source: https://github.com/kirago-tech/laravel-routify | License: MIT --}}

## Routify (kirago/laravel-routify)

- Route files are discovered and registered automatically by Routify. A file is loaded when it sits in a folder named after a stack (`Routes/api/`, `Routes/web/`, or any custom stack key) under a path listed in `config/routify.php`, or when its file name matches the stack's `pattern`.
- Never register module route files by hand in `bootstrap/app.php`, `routes/*.php` or a service provider: create the file in the right stack folder instead.
- Each stack already applies its middleware, URL prefix, route-name prefix and domain. Never repeat them inside a route file.
- Always activate the `laravel-routify-development` skill when creating, moving or debugging route files, or when editing `config/routify.php`.
```

- [ ] **Étape 4 : créer `resources/boost/skills/laravel-routify-development/SKILL.md`**

```markdown
---
name: laravel-routify-development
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
```

- [ ] **Étape 5 : créer `resources/boost/skills/laravel-routify-development/references/routify-guide.md`**

````markdown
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
````

- [ ] **Étape 6 : vérifier le succès**

Run : `vendor/bin/pest tests/Feature/BoostResourcesTest.php`
Attendu : 3 passed.

Run : `git check-ignore -v resources/boost/skills/laravel-routify-development/SKILL.md`
Attendu : aucune sortie (le fichier n'est pas ignoré) ; `.gitattributes` n'exclut pas `resources/`,
il sera donc présent dans l'archive Composer.

- [ ] **Étape 7 : commit**

```bash
git add resources/boost tests/Feature/BoostResourcesTest.php
git commit -m "feat(boost): ship Routify guidelines and laravel-routify-development skill for Laravel Boost"
```

---

### Tâche 11 : README et CHANGELOG

**Fichiers :**
- Modifier : `README.md`, `CHANGELOG.md`

- [ ] **Étape 1 : README — section « Artisan commands »**

Remplacer le bloc de commandes par :

```bash
php artisan routify:list                # tabular view of every discovered file
php artisan routify:list --stack=api    # restrict to one stack
php artisan routify:list --json         # machine-readable state (schema 1), for CI and AI agents
php artisan routify:doctor              # diagnose configuration, route files and cache
php artisan routify:doctor --strict     # fail on warnings too (CI)
php artisan routify:cache               # warm the discovery cache
php artisan routify:clear               # invalidate the discovery cache
php artisan routify:optimize            # clear + cache in one call
```

Puis ajouter après le paragraphe existant qui suit ce bloc :

```markdown
`routify:doctor` reports, with stable codes (`--json`): missing paths
(`path_missing`), invalid stacks (`stack_invalid`), files that throw while
loading (`file_load_failed`), enabled stacks with no file (`stack_empty`),
stack files that register no route (`file_without_routes`), duplicate route
names (`duplicate_route_name`), a stale or cold cache (`cache_stale`,
`cache_cold`) and a cache disabled in production
(`cache_disabled_in_production`). It exits with `1` on errors — and on
warnings with `--strict`. Route files are loaded into an isolated router; your
application routes are never touched.
```

- [ ] **Étape 2 : README — validation du cache**

Dans la section « Production deployment », juste avant `### CI/CD via Composer scripts`, ajouter :

```markdown
### How the cache notices new files

Every cached entry stores a fingerprint of the scanned tree (the names of all
its entries). `routify.cache.validate` decides when it is checked:

| Value | Behaviour |
|-------|-----------|
| `auto` (default) | production: never — warm the cache at deploy with `routify:optimize`; tests: once per PHP process; anywhere else: on every request, so a new route file shows up locally without `routify:clear` |
| `signature` | on every request, everywhere |
| `none` | only files that disappeared are detected (1.1 behaviour) |

Checking the fingerprint walks the whole tree (about two thirds of the cost of
one scan). Since 1.2 a cold discovery scans each path **once** for all stacks,
instead of once per stack and per discovery mode.
```

- [ ] **Étape 3 : README — section agents IA**

Juste avant `## Security considerations`, ajouter :

````markdown
## AI agents (Laravel Boost)

Routify ships [Laravel Boost](https://github.com/laravel/boost) resources:
a short guideline and a `laravel-routify-development` skill that teach coding agents
(Claude Code, Cursor, Copilot, Codex…) to create route files in the right stack
folder and never to repeat the stack's middleware or prefixes. Install or
refresh them with:

```bash
php artisan boost:install   # first time, select kirago/laravel-routify
php artisan boost:update    # after upgrading Routify
```

The skill contains no project-specific values: it tells the agent to read the
live configuration with `php artisan routify:list --json` and to check its work
with `php artisan routify:doctor`, so it can never drift from your
`config/routify.php`.

---
````

- [ ] **Étape 4 : CHANGELOG — entrée `[Unreleased]`**

Sous `## [Unreleased]`, insérer :

```markdown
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
```

- [ ] **Étape 5 : commit**

```bash
git add README.md CHANGELOG.md
git commit -m "docs(1.2): README sections for doctor, --json, cache validation and Boost; changelog"
```

---

### Tâche 12 : vérification finale et mesure

- [ ] **Étape 1 : suite complète, style, analyse statique**

Run : `vendor/bin/pest`
Attendu : tous verts (91 de départ + ~45 nouveaux).

Run : `vendor/bin/pint --test`
Attendu : pas de fichier à corriger. Sinon `vendor/bin/pint`, relancer la suite, puis
`git commit -am "style: pint"`.

Run : `vendor/bin/phpstan analyse`
Attendu : `[OK] No errors`.

- [ ] **Étape 2 : mesurer le gain sur kiramenu (lecture seule)**

Créer `<scratchpad>/bench-discovery.php` (hors du dépôt) :

```php
<?php

require $argv[1].'/vendor/autoload.php';

use Kirago\Routify\Discovery\FilesystemRouteDiscoverer;

$base = $argv[2];
$stacks = [
    'web' => 'web*.php', 'api' => '*.api.php', 'console' => 'console*.php', 'channels' => 'channels*.php',
    'tenant' => null, 'admin' => null, 'public' => null, 'tenant-public' => null,
];

$start = hrtime(true);
$discoverer = new FilesystemRouteDiscoverer;
$count = 0;
foreach ($stacks as $name => $pattern) {
    if ($pattern !== null) {
        $count += count($discoverer->discover($base, $pattern));
    }
    $count += count($discoverer->discoverInFolder($base, $name));
}
printf("files: %d, cold discovery of 8 stacks: %.1f ms\n", $count, (hrtime(true) - $start) / 1e6);
```

Run : `php <scratchpad>/bench-discovery.php "E:/apps/Kirago/Packages/laravel-routify" "E:/apps/Kirago/kiramenu/app/Modules"`
Attendu : de l'ordre de 200 ms (contre ~2,8 s estimées en 1.1). Reporter le chiffre dans le
résumé de la PR.

- [ ] **Étape 3 : relire la spécification contre le diff**

Run : `git diff main --stat`
Vérifier que chaque section 3 à 10 de la spécification a son code, ses tests et sa documentation.

- [ ] **Étape 4 : pousser et ouvrir la PR (après accord de l'utilisateur)**

```bash
git push -u origin feature/1.2-agent-ready
gh pr create --base main --title "Routify 1.2.0 — prête pour les agents IA" --body-file <scratchpad>/pr-body.md
```

Le corps de PR résume les cinq livrables, la mesure de l'étape 2 et les liens vers les ADR,
**sans signature d'agent IA**. Aucun tag n'est créé.
