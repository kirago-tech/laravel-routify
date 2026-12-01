# ADR-0016 — Un seul parcours du système de fichiers par chemin

**Statut** : Accepté
**Date** : 2026-12-01

## Contexte

`FilesystemRouteDiscoverer` (ADR-0002) lance un parcours Symfony Finder complet à **chaque** appel :
`discover()` une fois par stack ayant un `pattern`, `discoverInFolder()` une fois par stack, le
tout multiplié par le nombre d'entrées de `paths[]`. Avec les 8 stacks de kiramenu, un boot sans
cache parcourt jusqu'à 16 fois `app/Modules` pour produire des listes qui sont toutes des
sous-ensembles du même ensemble de fichiers.

Ce coût pèse sur le premier boot, sur chaque boot quand le cache est désactivé, et sur chaque
reconstruction déclenchée par la validation de l'ADR-0015.

## Décision

Nous parcourons chaque chemin **une seule fois** par instance du discoverer, puis nous filtrons en
mémoire.

- `FilesystemRouteDiscoverer` mémorise par `basePath` la liste de **tous** les fichiers
  (`Symfony\Component\Finder\SplFileInfo`) issue de `Finder::files()->in($basePath)`.
- `discover()` filtre cet inventaire avec
  `Symfony\Component\Finder\Iterator\FilenameFilterIterator` construit sur `[$pattern]` — la
  classe qu'utilise `Finder::name()`. La sémantique glob/regex est donc strictement identique, y
  compris pour un pattern qui ne finit pas par `.php` (raison pour laquelle l'inventaire contient
  tous les fichiers, pas seulement les `.php`).
- `discoverInFolder()` filtre l'inventaire sur l'extension `.php` et un segment de chemin relatif
  égal au nom du dossier, comme en 1.1.
- Les chemins retournés sont filtrés par `is_file()` : un fichier supprimé après la constitution
  de l'inventaire, dans le même processus, n'est jamais rendu. L'auto-heal de l'ADR-0014 reste
  donc juste même quand l'inventaire est réutilisé.
- Le contrat `RouteDiscoverer`, les erreurs (`RoutifyException` sur chemin manquant pour
  `discover()`, `[]` pour `discoverInFolder()`), le tri et la normalisation des chemins sont
  inchangés.

## Alternatives envisagées

- **Une méthode `discoverAll()` dans le contrat.** Plus explicite, mais casse les implémentations
  tierces de `RouteDiscoverer` pour un gain que le memo interne obtient sans rien changer.
- **Réimplémenter le glob (`fnmatch`, `Glob::toRegex`).** Risque de divergence subtile avec
  `Finder::name()` (détection des regex, casse) ; réutiliser `FilenameFilterIterator` élimine ce
  risque.
- **Inventaire des seuls `.php`.** Plus léger, mais changerait le résultat d'un pattern comme
  `api*` qui, en 1.1, peut retourner des fichiers non PHP.

## Conséquences

- ✅ Un parcours par chemin au lieu d'un par (stack × mode).
- ✅ Aucun changement de contrat ni de résultat ; la suite 1.1 passe telle quelle.
- ⚠️ L'inventaire vit aussi longtemps que l'instance (singleton du conteneur). Dans un processus
  long (Octane, worker), un fichier ajouté après le premier scan n'est pas vu par cette instance —
  sans effet pratique, les routes n'étant enregistrées qu'au boot, mais à garder en tête pour un
  usage programmatique du discoverer.
- 📝 Les tests qui créent des fichiers puis rappellent le même discoverer doivent instancier un
  nouveau discoverer.
