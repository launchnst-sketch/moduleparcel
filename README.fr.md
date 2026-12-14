# ModuleParcel

[English](README.md) · [Code source](https://github.com/launchnst-sketch/moduleparcel) · v0.1.0 · [MIT](LICENSE)

Vérifiez le ZIP d’un module PrestaShop avant de le publier. ModuleParcel repère par exemple un second dossier à la racine, un fichier principal manquant ou un écart entre la version du module et celle de la livraison. Il lit le ZIP en local, sans l’extraire, exécuter le code du module ni démarrer de boutique.

## Premier essai

Utilisez PHP 8.1 ou plus récent en ligne de commande avec les extensions `zip`, `tokenizer` et `SimpleXML`. Le vérificateur tient dans un fichier PHP et fonctionne sans Composer.

```sh
git clone https://github.com/launchnst-sketch/moduleparcel.git
cd moduleparcel
php demo.php
php moduleparcel.php --ps=9.1.3 --expect=1.2.0 examples/parcel.zip
```

`demo.php` crée deux ZIP de test sans écraser les fichiers existants. Ne les installez pas en boutique. Le premier doit passer les contrôles avec la version `1.2.0` du module et une plage de versions PrestaShop de `8.0.0` à `9.99.99`.

```sh
php moduleparcel.php examples/parcel-broken.zip
```

Le second renvoie le code de sortie `1`. Le constructeur déclare un nom erroné (`MODULE_NAME`) et le fichier `config.xml` indique encore la version `1.0.0` (`CONFIG_VERSION`).

## Vérifier une livraison

Indiquez un seul ZIP local. Le rapport texte affiche le module, sa version, le nombre de fichiers, les versions de boutique déclarées, les anomalies et le verdict `PASS` ou `FAIL`.

```sh
php moduleparcel.php --strict --ps=9.1.3 --expect=1.2.0 --json examples/parcel.zip
php moduleparcel.php --html examples/parcel.zip > report.html
```

| Option | Effet |
| --- | --- |
| `--ps=9.1.3` | Compare la version de la boutique aux bornes déclarées. Une version hors plage provoque une erreur. Des bornes incomplètes peuvent entraîner l’avertissement `PS_UNKNOWN`. |
| `--expect=1.2.0` | Exige une correspondance exacte avec la version du module. Le contrôle échoue aussi si la version est inconnue. |
| `--strict` | Traite tout avertissement comme un motif d’échec. |
| `--json` | Affiche un objet contenant les métadonnées, `passed`, `errors`, `warnings` et `issues`. Chaque anomalie comporte `code`, `level` et `message`. |
| `--html` | Écrit un rapport HTML autonome sur la sortie standard. Choisissez HTML ou JSON. |
| `--` | Termine la lecture des options avant un nom de fichier commençant par un tiret. |
| `--help`, `--version` | Affiche l’aide ou la version de l’outil. |

Les deux options de version acceptent deux à quatre nombres séparés par des points. Omettez l’option correspondante si vous n’avez pas de version cible ou attendue.

| Code de sortie | Signification |
| --- | --- |
| `0` | Contrôles réussis. Les avertissements sont admis par défaut. |
| `1` | Au moins une erreur, ou un avertissement avec `--strict`. Un fichier lisible dont le contenu ZIP est invalide renvoie aussi `1`. |
| `2` | Arguments incorrects, fichier illisible ou problème d’exécution. Consultez la sortie d’erreur. |

## Portée des contrôles

- **Archive** — un seul dossier, par exemple `parcel/` avec `parcel/parcel.php`. L’outil recherche notamment les chemins invalides, les doublons à la casse ASCII près, les liens symboliques Unix, le chiffrement et certains fichiers locaux ou de développement.
- **Fichier principal** — syntaxe selon la version de PHP utilisée, classe globale du même nom que le module et affectations directes de `name`, `version` et `ps_versions_compliancy` dans le constructeur. Les valeurs calculées peuvent rester inconnues.
- **Fichiers facultatifs** — l’outil compare les métadonnées disponibles dans `config.xml` et signale un `composer.json` mal formé ou l’absence éventuelle de `vendor/autoload.php`. Vérifiez comment le projet fournit ses dépendances avant de corriger ce dernier point.

Les limites sont de 256 Mio par ZIP, 20 000 entrées, 1 Gio de données décompressées déclarées et 1 Mio par fichier analysé. Au-delà de l’inventaire, l’outil lit uniquement le fichier principal, `config.xml` et `composer.json`.

Un résultat positif ne garantit ni la sécurité ni la compatibilité à l’exécution. Testez l’installation et la mise à jour en préproduction. Consultez les guides PrestaShop sur [la structure des fichiers](https://devdocs.prestashop-project.org/9/modules/creation/module-file-structure/) et [la classe du module](https://devdocs.prestashop-project.org/9/modules/concepts/module-class/).

## Tests et résultats locaux

Les deux scripts de test nécessitent `proc_open`. Lancez les tests de régression avec `php tests.php`. Pour vérifier un répertoire local de modules de confiance, lancez l’une des commandes suivantes et évitez toute modification pendant l’analyse.

```sh
php corpus.php /chemin/vers/modules
php corpus.php /chemin/vers/modules --only=module_one,module_two
```

Le script reconstitue un ZIP temporaire par sous-dossier direct contenant un fichier PHP du même nom, puis lance les contrôles par défaut. Il ignore les liens, les métadonnées de gestion de versions et certains fichiers privés courants. Le filtrage peut laisser passer des secrets. Gardez les archives et les résultats détaillés en local.

| Arborescence PrestaShop locale | ZIP reconstitués | Fichiers | Erreurs | Avertissements |
| --- | ---: | ---: | ---: | ---: |
| 8.1.7 | 66 | 1 708 | 0 | 2 |
| 9.1.3 | 67 | 3 512 | 0 | 6 |

Les deux analyses sous PHP 8.1.34 ont chacune produit un avertissement `NAME_UNKNOWN` et un `VERSION_UNKNOWN`. La seconde a aussi signalé trois fois `VENDOR_MISSING` et une fois `DEV_FILES`. Les deux arborescences peuvent contenir des modules communs. Ces chiffres décrivent uniquement les paquets reconstitués. Ils ne mesurent ni l’adoption de l’outil, ni la qualité des ZIP d’origine, ni les installations réussies.
