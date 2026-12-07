# Routify 1.2.0 — Prête pour les agents IA : spécification de conception

**Date** : 2026-12-01
**Branche** : `feature/1.2-agent-ready`
**Version cible** : 1.2.0 (mineure, rétrocompatible)
**ADR associés** : [0015](../../adr/0015-cache-valide-par-signature-arborescence.md),
[0016](../../adr/0016-inventaire-unique-par-chemin.md),
[0017](../../adr/0017-surface-pour-agents-ia.md)

## 1. Pourquoi

Retour d'expérience du projet **kiramenu** (Routify 1.1.1, Laravel Boost 2.10, 105 fichiers de
routes, 10 modules, 8 stacks dont 5 personnalisées) :

1. **Règle d'agent dérivée.** `.claude/rules/laravel/routify-routes.md` est écrite à la main et a
   divergé de `config/routify.php` : middleware `verified` encore listé pour `tenant` (retiré le
   2026-10-08), vocabulaire copié d'un autre projet (« cabinet », `kiracare.*`), stacks `admin`,
   `public`, `tenant-public` absentes. Un agent qui la suit produit du code faux.
2. **Cache aveugle aux ajouts.** L'auto-heal 1.1.1 ne détecte que les fichiers *disparus*. Un
   fichier *ajouté* reste invisible tant qu'on n'a pas lancé `routify:clear` (consigne écrite dans
   `CLAUDE.local.md`). Contournements accumulés : empreinte du code dans `ROUTIFY_CACHE_KEY`
   (`tests/bootstrap.php`, ~384 ms), store `file` forcé dans `phpunit.xml`, `ROUTIFY_CACHE false`
   imposé au vhost e2e.
3. **Scan multiplié.** Chaque stack lance un parcours Finder complet par mode
   (pattern + dossier) et par chemin : jusqu'à 16 parcours de `app/Modules` par boot sans cache.
4. **Pas de diagnostic.** Rien ne signale une stack qui ne charge aucun fichier, un fichier de
   stack qui n'enregistre aucune route (risque documenté au CHANGELOG 1.1), un nom de route en
   double ou un cache périmé.

## 2. Périmètre

| # | Livrable | ADR |
|---|----------|-----|
| A | Inventaire unique par chemin dans `FilesystemRouteDiscoverer` | 0016 |
| B | Validation du cache par signature de l'arborescence, option `cache.validate` | 0015 |
| C | `routify:list --json` (schéma versionné) | 0017 |
| D | `routify:doctor` (`--json`, `--strict`) | 0017 |
| E | Guidelines + skill Laravel Boost dans `resources/boost/` | 0017 |

Hors périmètre : préfixe déduit du dossier, config locale par dossier, générateur
`routify:make`, outil MCP Boost.

## 3. A — Inventaire unique par chemin

`FilesystemRouteDiscoverer` mémorise, par `basePath` et pour la durée de vie de l'instance, la
liste de **tous** les fichiers sous ce chemin (`Symfony\Component\Finder\SplFileInfo`), obtenue
par **un seul** parcours `Finder::files()->in($basePath)`.

- `discover($basePath, $pattern)` : lève toujours `RoutifyException` si `$basePath` n'existe pas
  (contrat 1.0 inchangé). Filtre l'inventaire avec
  `Symfony\Component\Finder\Iterator\FilenameFilterIterator` construit sur `[$pattern]` — la
  classe même qu'utilise `Finder::name()`, donc sémantique glob/regex strictement identique, y
  compris pour un pattern ne finissant pas par `.php`.
- `discoverInFolder($basePath, $folderName)` : retourne `[]` si `$basePath` manque (inchangé).
  Filtre l'inventaire : extension `.php` + segment de `getRelativePath()` exactement égal à
  `$folderName` (logique 1.1 inchangée).
- Sortie : chemins normalisés `/`, triés, `list<string>` — identique à 1.1. Les chemins
  retournés sont filtrés par `is_file()` : un fichier supprimé après la constitution de
  l'inventaire (même processus) n'est jamais rendu — l'auto-heal de l'ADR-0014 reste juste.
- Le contrat `RouteDiscoverer` ne change pas. Aucune méthode publique ajoutée.

**Critère** : la suite Pest 1.1 passe sans modification ; un test prouve qu'un seul parcours est
fait pour N appels (compteur via sous-classe de test ou via l'observation du memo).

## 4. B — Cache validé par signature de l'arborescence

### 4.1 Mesures qui fondent la décision

Sur `kiramenu/app/Modules` (2 606 fichiers, moyenne de 5 passes, poste Windows) :

| Opération | Durée |
|-----------|-------|
| Un parcours Finder complet | 174 ms |
| 1.1 sans cache : jusqu'à 16 parcours | ~2,8 s |
| Marche des dossiers, signature par `mtime` | 113 ms |
| Marche de toutes les entrées, signature par noms | 116 ms |

La signature par noms coûte autant que celle par `mtime`, mais elle est **exacte** : `filemtime()`
n'a qu'une résolution d'une seconde en PHP (un ajout dans la même seconde que l'écriture du cache
passerait inaperçu) et la `mtime` des dossiers se propage mal sur certains volumes montés. Elle
est retenue.

### 4.2 `DirectorySignature`

Nouvelle classe `Kirago\Routify\Discovery\DirectorySignature` (`final`) :

```php
public function __construct(bool $perProcess = false)
public function compute(string $basePath): string
public static function flushProcessMemo(): void
```

- Parcourt **toutes les entrées** sous `$basePath` (`RecursiveDirectoryIterator`, `SKIP_DOTS`,
  liens symboliques non suivis), relève leur chemin relatif normalisé `/` (dossiers suffixés `/`),
  trie, hache en `xxh128`.
- `$basePath` inexistant → constante `'missing'`.
- Mémoïsation par `basePath` :
  - `perProcess = false` : memo d'instance → une marche par chemin **et par requête**, partagée
    par toutes les stacks ;
  - `perProcess = true` : memo **statique** → une marche par chemin **et par processus**. Réservé
    aux tests, où le code ne change pas pendant l'exécution. `flushProcessMemo()` le vide (tests du
    package).

### 4.3 Format d'entrée de cache

```php
['files' => list<string>, 'signature' => ?string]
```

Lecture (`rememberValidated`) :

1. Entrée absente ou pas au format ci-dessus (dont le format 1.1 = liste nue) → périmée.
2. Un chemin de `files` n'existe plus (`is_file`) → périmée. **Toujours actif**, quel que soit
   le mode (garde-fou ADR-0014 conservé).
3. Signature active et `signature` ≠ `compute($basePath)` → périmée.
4. Périmée → `forget`, rescan via l'inner, réécriture `{files, signature courante ou null}`.

La migration depuis 1.1 est donc automatique : la première lecture réécrit l'entrée.

### 4.4 Configuration

```php
'cache' => [
    'enabled' => env('ROUTIFY_CACHE', true),
    'key' => 'routify:files',
    'store' => null,
    'validate' => env('ROUTIFY_CACHE_VALIDATE', 'auto'),
],
```

| Valeur | Effet |
|--------|-------|
| `auto` (défaut) | `production` → aucune signature ; tests (`runningUnitTests()`) → signature **par processus** ; sinon → signature **par requête** |
| `signature` | signature par requête, quel que soit l'environnement |
| `none` | seule la vérification `is_file` (comportement 1.1.1) |

Valeur inconnue → `InvalidConfigurationException` à la résolution du discoverer.
Le `RoutifyServiceProvider` résout le mode et passe une `?DirectorySignature` au
`CachedRouteDiscoverer` (`null` = `none`). L'explication va dans le bloc `/* |---| */` de la
section cache, aucun commentaire inline dans le tableau.

### 4.5 Effets attendus

- Local : un fichier ajouté, supprimé ou renommé est vu au boot suivant (~115 ms de vérification
  sur 2 600 fichiers, contre ~2,8 s de scans en 1.1 sans cache).
- Tests : une vérification par processus, au lieu de l'empreinte de code de kiramenu (~384 ms) ;
  `tests/bootstrap.php` et le `ROUTIFY_CACHE_KEY` dynamique deviennent inutiles, le store `file`
  de `phpunit.xml` reste conseillé.
- Production : aucun surcoût ; `routify:optimize` au déploiement.

## 5. C — `routify:list --json`

Signature : `routify:list {--stack=} {--json}`. Sans `--json`, tableau inchangé.

```json
{
  "schema": 1,
  "paths": ["/abs/app/Modules"],
  "stacks": [
    {
      "name": "tenant",
      "enabled": true,
      "context": "http",
      "pattern": null,
      "middleware": ["web", "auth:user", "tenant"],
      "prefix": null,
      "name_prefix": "tenant.",
      "domain": "{tenant}.example.test",
      "files": [
        {
          "path": "/abs/app/Modules/Sales/Presentation/Routes/tenant/orders.php",
          "relative": "Sales/Presentation/Routes/tenant/orders.php",
          "base_path": "/abs/app/Modules",
          "matched_by": "folder"
        }
      ]
    }
  ]
}
```

- Toutes les stacks, désactivées comprises (`enabled: false`, `files: []`).
- `matched_by` ∈ `pattern` | `folder` | `both` — un fichier n'apparaît qu'une fois par stack.
- `--stack=` filtre ; stack inconnue → message d'erreur, code 1 (aussi en mode table : c'est
  aujourd'hui un « No files » silencieux, corrigé).
- Sortie JSON sur stdout seule (`JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES`), aucun autre texte.
- `schema` n'augmente que sur un changement incompatible ; l'ajout de clés n'en est pas un.

## 6. D — `routify:doctor`

Signature : `routify:doctor {--json} {--strict}`.

### 6.1 Extraction préalable

La construction du groupe HTTP de `RoutifyManager::registerRouteFile()` est extraite dans
`Kirago\Routify\Support\StackRouteRegistrar` (`final`) :

```php
public static function register(Router $router, StackConfig $stack, string $file): bool
```

Le manager l'appelle ; comportement inchangé. `doctor` l'appelle sur un routeur **isolé**.

### 6.2 Vérifications

| Niveau | Code | Condition |
|--------|------|-----------|
| error | `path_missing` | une entrée de `paths[]` n'est pas un dossier |
| error | `stack_invalid` | `StackConfig::fromArray()` lève |
| error | `file_load_failed` | charger un fichier HTTP lève une exception (message rapporté) |
| warning | `stack_empty` | stack activée, zéro fichier trouvé |
| warning | `file_without_routes` | fichier d'une stack `http` qui n'enregistre aucune route |
| warning | `duplicate_route_name` | même nom final enregistré plus d'une fois (fichiers listés) |
| warning | `cache_stale` | cache activé, entrée en cache ≠ scan frais pour un couple (chemin, stack, mode) |
| warning | `cache_disabled_in_production` | `production` et `cache.enabled = false` |
| info | `cache_cold` | cache activé, entrée absente (pas encore chauffé) |

- Chargement : pour chaque fichier de stack `http`, un `Router` neuf
  (`new Router($app['events'], $app)`), `StackRouteRegistrar::register()`, puis
  `refreshNameLookups()` ; compte et noms lus sur ce routeur. Les routes de l'application ne sont
  jamais touchées. Les stacks `cli`/`broadcast` ne sont pas chargées (effets de bord
  `require_once`).
- Pas de double chargement : `doctor` est une commande `routify:*`, donc l'auto-discovery du
  boot est déjà court-circuitée (ADR-0014).
- `cache_stale` compare les entrées brutes du store (clés via `cacheKey()` /
  `folderCacheKey()`) au résultat d'un `FilesystemRouteDiscoverer` neuf.

### 6.3 Sortie et code retour

- Texte : une ligne par constat via `$this->components` (`error` / `warn` / `info`), puis un
  résumé. Aucun constat → `Routify configuration looks healthy.`
- `--json` : `{"schema": 1, "status": "ok|warning|error", "checks": [{"level", "code",
  "message", "stack"?, "file"?, "files"?}]}`.
- Code 1 si au moins une `error`, ou une `warning` avec `--strict`. Sinon 0.

## 7. E — Laravel Boost

Boost (≥ 2.x) découvre `resources/boost/guidelines/` et `resources/boost/skills/` dans les
**dépendances directes** du projet (`PackageRegistry::boostPath()`). Format calqué sur
`spatie/laravel-medialibrary`. Rédaction en anglais (public international du package).

```
resources/boost/
├── guidelines/core.blade.php
└── skills/laravel-routify-development/
    ├── SKILL.md
    └── references/routify-guide.md
```

**`core.blade.php`** (~10 lignes, toujours chargé) : ce qu'est Routify ; ne jamais enregistrer
des routes de module à la main (`bootstrap/app.php`, provider) ; déposer le fichier dans le
dossier de la stack ; activer le skill `laravel-routify-development` pour tout travail sur les routes.

**`SKILL.md`** (frontmatter `name`, `description`, `license: MIT`, `metadata.author: Kirago`) :
quand l'activer ; **workflow** : 1) `php artisan routify:list --json` pour connaître les stacks
*réelles* (middleware, préfixes, domaines) — ne jamais les deviner ni les recopier ; 2) choisir la
stack ; 3) créer le fichier ; 4) `php artisan routify:doctor` ; règles invariantes : ne pas
répéter middleware / préfixe d'URL / préfixe de nom de la stack, ne pas écrire `api/` ni `api.`
dans une stack `api`, `console`/`channels` sans `Route::`.

**`references/routify-guide.md`** : pattern vs dossier, stacks personnalisées et domaines,
contextes `cli`/`broadcast`, cache par environnement (`validate`, `routify:optimize` au
déploiement), dépannage « route introuvable » (`list --json` → `doctor` → `routify:clear`).

Le skill ne contient **aucune** valeur de configuration d'un projet donné : c'est la leçon du
point 1.

## 8. Rétrocompatibilité

- Contrats `RouteDiscoverer`, `StackLoader`, façade : inchangés.
- Toute configuration 1.1 reste valide ; `cache.validate` absent ⇒ `auto` (via `mergeConfigFrom`).
- Entrées de cache 1.1 : réécrites à la première lecture, sans action.
- Changement observable : hors production, un fichier ajouté est vu sans `routify:clear` (c'est
  l'objectif). `routify:list --stack=inconnue` renvoie désormais 1.

## 9. Tests (Pest, écrits avant le code)

- **A** : un seul parcours par chemin ; parité des résultats `discover` / `discoverInFolder`
  avec 1.1 sur les fixtures ; pattern non-`.php` toujours honoré ; chemin manquant (throw / `[]`).
- **B** : `DirectorySignature` change à l'ajout, la suppression, le renommage (profondeur > 1),
  stable sinon, `'missing'`, memo d'instance vs memo par processus (+ `flushProcessMemo()`) ;
  cache : fichier ajouté vu en mode `signature`, ignoré en `none` ; format 1.1 migré ; `is_file`
  actif en `none` ; résolution `auto` selon l'environnement (production / tests / local) ;
  valeur invalide → exception.
- **C** : schéma JSON, `matched_by` = `both`, stacks désactivées, filtre, stack inconnue → 1.
- **D** : chaque code de constat sur une fixture dédiée ; routeur applicatif intact après
  `doctor` ; codes retour avec et sans `--strict` ; sortie `--json`.
- **E** : présence et frontmatter valide de `SKILL.md`, `core.blade.php` compilable par Blade.

## 10. Documentation

README (sections cache, commandes, « AI agents / Laravel Boost »), CHANGELOG `[Unreleased]`
(Added / Changed), bloc doc de la section cache de `config/routify.php`, index
`docs/adr/README.md` (0015, 0016, 0017).
