# ADR-0015 — Cache validé par signature de l'arborescence, selon l'environnement

**Statut** : Accepté
**Date** : 2026-12-01

## Contexte

L'ADR-0014 a rendu le cache de découverte auto-réparant pour les fichiers **disparus** : chaque
chemin en cache est vérifié par `is_file()`. Il reste aveugle aux fichiers **ajoutés** : une
entrée dont tous les chemins existent est jugée valide, même si un nouveau fichier de routes a
été déposé à côté.

Le projet kiramenu (105 fichiers de routes, 8 stacks, 2 606 fichiers sous `app/Modules`) a
accumulé trois contournements pour ce seul défaut :

1. **Développement** : consigne écrite « `php artisan routify:clear` après ajout d'un fichier de
   canaux ».
2. **Tests** : `tests/bootstrap.php` calcule une empreinte de tout le code (~384 ms par processus)
   et l'injecte dans `ROUTIFY_CACHE_KEY` ; `phpunit.xml` force un store `file`.
3. **E2E** : `ROUTIFY_CACHE false` imposé au vhost.

Mesures sur cette arborescence (moyenne de 5 passes) : un parcours Finder complet coûte 174 ms ;
une marche des dossiers relevant leur `mtime`, 113 ms ; une marche de toutes les entrées relevant
leur nom, 116 ms. Vérifier une signature n'est donc pas gratuit : c'est environ deux tiers d'un
scan.

L'ADR-0014 avait écarté la `mtime` du seul dossier racine (aveugle aux changements en
profondeur) et anticipait une option `routify.cache.validate`.

## Décision

Nous stockons avec chaque entrée de cache une **signature de l'arborescence** du chemin scanné,
calculée à partir des **noms** de toutes les entrées, et nous la comparons à la lecture. La
fréquence de vérification dépend de l'environnement.

- `DirectorySignature::compute($basePath)` relève le chemin relatif de chaque entrée (dossiers
  suffixés `/`), trie, hache en `xxh128`. Un ajout, une suppression ou un renommage, à toute
  profondeur, change la signature. Chemin absent → `'missing'`.
- Mémoïsation : par instance (une marche par chemin et par requête, partagée par toutes les
  stacks) ou, avec `perProcess: true`, statique (une marche par chemin et par processus).
- Format d'entrée : `['files' => list<string>, 'signature' => ?string]`. Toute autre forme (dont
  la liste nue de la 1.1) est périmée et réécrite : migration sans action.
- La vérification `is_file()` de l'ADR-0014 reste active **dans tous les modes**.
- Option `cache.validate` :

| Valeur | Effet |
|--------|-------|
| `auto` (défaut) | `production` → aucune signature ; tests (`runningUnitTests()`) → signature par processus ; sinon → signature par requête |
| `signature` | signature par requête, quel que soit l'environnement |
| `none` | `is_file()` seul (comportement 1.1.1) |

En production, le code ne change qu'au déploiement : `routify:optimize` reconstruit le cache. En
tests, le code ne change pas pendant l'exécution : une vérification par processus suffit, et
remplace l'empreinte de code de kiramenu pour un tiers de son coût. En local, chaque requête peut
suivre une modification : on vérifie à chaque boot.

## Alternatives envisagées

- **Signature par `mtime` des dossiers.** Même coût mesuré (113 ms contre 116 ms), mais
  `filemtime()` n'a qu'une résolution d'une seconde en PHP : un fichier ajouté dans la même
  seconde que l'écriture du cache passe inaperçu. La `mtime` des dossiers se propage aussi mal
  sur certains volumes montés (Docker Desktop). Rejetée au profit des noms, exacts.
- **Désactiver le cache hors production et scanner à chaque boot.** Correct et simple depuis
  l'ADR-0016 (un seul scan, 174 ms), mais chaque test de kiramenu paierait ce scan, là où la
  signature par processus ne coûte qu'une marche pour toute la suite.
- **Signature vérifiée à chaque requête, production comprise.** Plus sûr face à un déploiement
  qui oublie `routify:optimize`, mais ~115 ms par requête de production. Reste disponible
  explicitement (`validate = signature`).
- **Empreinte du contenu des fichiers.** Inutile : le cache ne stocke que des chemins.
- **Watcher de fichiers (inotify, etc.).** Dépendance système et processus supplémentaire ; hors
  d'échelle pour un package de routage.

## Conséquences

- ✅ En local, un fichier ajouté, supprimé ou renommé est vu au boot suivant, sans
  `routify:clear`.
- ✅ Les trois contournements de kiramenu deviennent inutiles ; le store `file` en test reste un
  bon choix et devient sûr.
- ✅ Signature exacte : pas de seuil d'une seconde, pas de dépendance au comportement des
  `mtime` du système de fichiers.
- ✅ Migration des entrées 1.1 automatique.
- ⚠️ Coût en local : une marche de l'arborescence par chemin et par requête (~115 ms pour
  2 600 fichiers).
- ⚠️ Le mode par processus suppose que le code ne change pas pendant le processus : il n'est
  choisi automatiquement qu'en tests. Les tests qui modifient l'arborescence doivent utiliser
  `validate = signature` ou appeler `DirectorySignature::flushProcessMemo()`.
- 📝 Le `CachedRouteDiscoverer` reçoit une `?DirectorySignature` (`null` = `none`) ; la résolution
  du mode est faite dans le service provider.
