# ADR-0017 — Surface pour agents IA : Boost, sorties JSON versionnées et `routify:doctor`

**Statut** : Accepté
**Date** : 2026-12-01

## Contexte

Les projets qui utilisent Routify sont de plus en plus modifiés par des agents de code (Claude
Code, Cursor, Copilot…). Laravel Boost (≥ 2.x) installe chez eux des *guidelines* et des *skills*
fournis par les packages dont le projet dépend directement, en lisant
`resources/boost/guidelines/` et `resources/boost/skills/`.

Le projet kiramenu montre le piège d'une règle d'agent écrite à la main : son
`routify-routes.md` recopie la configuration des stacks et a divergé du vrai
`config/routify.php` (middleware retiré encore listé, stacks absentes, vocabulaire d'un autre
projet). Un agent qui la suit écrit des routes fausses, avec assurance.

Par ailleurs, l'ADR-0011 a fixé quatre commandes (`list`, `cache`, `clear`, `optimize`), toutes à
sortie tabulaire destinée à un humain. Aucune ne permet à un agent ni à une CI de lire l'état
réel, ni de détecter une configuration douteuse.

## Décision

Nous livrons trois éléments qui forment ensemble la surface « agents » du package.

1. **Guidelines et skill Boost**, rédigés en anglais, au format de
   `spatie/laravel-medialibrary` :
   `resources/boost/guidelines/core.blade.php` (court, toujours chargé) et
   `resources/boost/skills/laravel-routify-development/` (`SKILL.md` + `references/`). Ils contiennent
   **uniquement des règles invariantes** (ne pas répéter le middleware ou les préfixes de la
   stack, déposer le fichier dans le dossier de la stack, etc.) et **jamais de valeur de
   configuration**. Pour connaître les stacks réelles, le skill impose de lancer la commande
   ci-dessous.
2. **`routify:list --json`** : état réel (chemins, stacks avec middleware, préfixes, domaine,
   fichiers et mode de correspondance) sous un format JSON portant `"schema": 1`. Le numéro
   n'augmente que sur un changement incompatible ; ajouter une clé n'en est pas un.
3. **`routify:doctor`** (`--json`, `--strict`) : constats typés (`error` / `warning` / `info`,
   avec un `code` stable) — chemin manquant, stack invalide ou vide, fichier qui n'enregistre
   aucune route, nom de route en double, fichier qui échoue au chargement, cache périmé ou absent
   en production. Code retour 1 sur erreur (ou avertissement avec `--strict`), utilisable en CI.
   Les fichiers sont chargés dans un **routeur isolé**, via la logique de groupe extraite du
   manager dans `Support\StackRouteRegistrar` : les routes de l'application ne sont jamais
   modifiées.

## Alternatives envisagées

- **Guideline Blade qui lit `config('routify')` et injecte les stacks.** Boost rend les
  guidelines à l'installation : la valeur serait figée jusqu'au prochain `boost:update` — c'est
  exactement la dérive observée dans kiramenu. Une commande lue au moment du besoin est toujours
  juste.
- **Outil MCP exposé à Boost.** Plus intégré, mais lie le package à l'API interne de Boost ; une
  commande Artisan sert aussi la CI et les humains. Réévaluable plus tard sans casser la commande.
- **Analyse statique des fichiers de routes pour `doctor`.** Fragile (closures, inclusions,
  helpers) ; charger réellement dans un routeur isolé donne la vérité.
- **Ne rien livrer, laisser chaque projet écrire sa règle.** C'est la situation qui a produit la
  dérive.

## Conséquences

- ✅ Un projet sous Boost obtient les règles Routify par `boost:install` / `boost:update`, sans les
  rédiger ni les maintenir.
- ✅ La configuration réelle n'est écrite qu'à un seul endroit, `config/routify.php`.
- ✅ `doctor` rend détectable en CI le risque documenté au CHANGELOG 1.1 (fichier non-route dans
  un dossier de stack).
- ⚠️ Le schéma JSON devient un contrat public : tout changement incompatible exige
  `"schema": 2` et une entrée au CHANGELOG.
- ⚠️ `doctor` exécute le code des fichiers de routes HTTP (une fois chacun) : un fichier à effets
  de bord à l'inclusion les produira. Les stacks `cli` et `broadcast` ne sont pas chargées pour
  cette raison.
- 📝 L'ADR-0011 reste valable ; la famille de commandes passe à cinq (`doctor` en plus) et
  `list` gagne une sortie machine.
