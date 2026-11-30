# ADR-0015 — Cache validé par signature de dossiers, selon l'environnement

**Statut** : Accepté
**Date** : 2026-12-01

## Contexte

L'ADR-0014 a rendu le cache de découverte auto-réparant pour les fichiers **disparus** : chaque
chemin en cache est vérifié par `is_file()`. Il reste aveugle aux fichiers **ajoutés** : une
entrée dont tous les chemins existent est jugée valide, même si un nouveau fichier de routes a
été déposé à côté.

Le projet kiramenu (105 fichiers de routes, 8 stacks) a accumulé trois contournements pour ce
seul défaut :

1. **Développement** : consigne écrite « `php artisan routify:clear` après ajout d'un fichier de
   canaux ».
2. **Tests** : `tests/bootstrap.php` calcule une empreinte de tout le code (~384 ms par processus)
   et l'injecte dans `ROUTIFY_CACHE_KEY` ; `phpunit.xml` force un store `file`. Sans store
   persistant, la suite est 2,9 × plus lente (store `array` recréé à chaque test) ; avec, un cache
   non invalidé sert des routes qui n'existent plus.
3. **E2E** : `ROUTIFY_CACHE false` imposé au vhost, faute de quoi des routes manquent.

L'ADR-0014 avait écarté la *mtime du dossier racine* : fragile, et aveugle aux changements en
profondeur. Elle anticipait aussi une option `routify.cache.validate`.

## Décision

Nous stockons avec chaque entrée de cache une **signature des dossiers** du chemin scanné, et nous
la comparons à la lecture — par défaut hors production seulement.

- `DirectorySignature::compute($basePath)` marche **tous** les dossiers sous `$basePath` (pas la
  seule racine) et hache la liste triée `"<relatif>|<mtime>"`. Ajouter, supprimer ou renommer une
  entrée modifie la `mtime` de son dossier parent, à toute profondeur. Mémoïsée par chemin : une
  marche par requête, partagée par toutes les stacks.
- Format d'entrée : `['files' => list<string>, 'signature' => ?string]`. Toute autre forme (dont
  la liste nue de la 1.1) est périmée et réécrite : migration sans action.
- La vérification `is_file()` de l'ADR-0014 reste active **dans tous les modes**.
- Option `cache.validate` :

| Valeur | Effet |
|--------|-------|
| `auto` (défaut) | `signature`, sauf en environnement `production` → `none` |
| `signature` | signature comparée à chaque lecture |
| `none` | `is_file()` seul (comportement 1.1.1) |

En production, le code ne change qu'au déploiement : `routify:optimize` reconstruit le cache, la
marche des dossiers à chaque requête serait un coût sans bénéfice.

## Alternatives envisagées

- **Désactiver le cache par défaut en local.** Simple, mais rend aux tests leur lenteur (×2,9
  mesuré) et laisse le contournement par empreinte nécessaire.
- **Signature vérifiée partout, production comprise.** Plus sûr face à un déploiement qui oublie
  `routify:optimize`, mais impose une marche de dossiers à chaque requête de production. Reste
  disponible explicitement (`validate = signature`).
- **Empreinte du contenu des fichiers.** Inutile : le cache ne stocke que des chemins ; le contenu
  d'un fichier n'en change pas la liste. Et bien plus coûteux.
- **Mtime de la seule racine.** Déjà rejetée par l'ADR-0014 : aveugle aux changements en
  profondeur.
- **Watcher de fichiers (inotify, etc.).** Dépendance système, processus supplémentaire ; hors
  d'échelle pour un package de routage.

## Conséquences

- ✅ Hors production, un fichier ajouté, supprimé ou renommé est vu au boot suivant, sans
  `routify:clear`.
- ✅ Les trois contournements de kiramenu deviennent inutiles ; le store `file` en test reste un
  bon choix et devient sûr.
- ✅ Migration des entrées 1.1 automatique.
- ⚠️ Coût hors production : une marche de dossiers par chemin et par requête — bien inférieur aux
  parcours Finder qu'elle évite, mais non nul.
- ⚠️ Sur certains volumes montés (Docker Desktop sous Windows/macOS), la `mtime` des dossiers
  peut ne pas se propager : `routify:clear` reste le recours, ou `validate = none` +
  `routify:optimize`.
- 📝 Le `CachedRouteDiscoverer` reçoit une `?DirectorySignature` (`null` = `none`) ; la résolution
  du mode est faite dans le service provider.
