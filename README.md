# ModuleParcel

[Français](README.fr.md) · [Source](https://github.com/launchnst-sketch/moduleparcel) · v0.1.0 · [MIT](LICENSE)

Check a PrestaShop module ZIP before you publish it. ModuleParcel catches packaging mistakes such as a second top-level folder, a missing entry point or a version that differs from your release tag. It reads a local ZIP without extracting it, running module code or starting a shop.

## Try it

Use PHP 8.1+ CLI with `zip`, `tokenizer` and `SimpleXML`. The checker is a single PHP file and needs no Composer install.

```sh
git clone https://github.com/launchnst-sketch/moduleparcel.git
cd moduleparcel
php demo.php
php moduleparcel.php --ps=9.1.3 --expect=1.2.0 examples/parcel.zip
```

`demo.php` creates two test ZIPs without overwriting existing files. Do not install them on a shop. The first should pass with module version `1.2.0` and declared shop versions `8.0.0` to `9.99.99`.

```sh
php moduleparcel.php examples/parcel-broken.zip
```

The second exits with `1`. Its constructor declares the wrong name (`MODULE_NAME`), and its `config.xml` still lists version `1.0.0` (`CONFIG_VERSION`).

## Check a release

Pass one local ZIP. The default text report lists the module, version, file count, declared shop versions, findings and a final `PASS` or `FAIL`.

```sh
php moduleparcel.php --strict --ps=9.1.3 --expect=1.2.0 --json examples/parcel.zip
php moduleparcel.php --html examples/parcel.zip > report.html
```

| Option | Effect |
| --- | --- |
| `--ps=9.1.3` | Compare a shop version with the declared bounds. An out-of-range target is an error. Incomplete bounds can produce `PS_UNKNOWN`. |
| `--expect=1.2.0` | Require an exact module version string. An unknown version also fails this check. |
| `--strict` | Fail on warnings as well as errors. |
| `--json` | Print one object with metadata, `passed`, `errors`, `warnings` and `issues`. Each issue has a `code`, `level` and `message`. |
| `--html` | Print a standalone HTML report to standard output. Choose either HTML or JSON. |
| `--` | End option parsing before a filename beginning with a dash. |
| `--help`, `--version` | Show usage or the tool version. |

Both version options accept two to four dot-separated numeric components. Omit a check if you have no target or expected version.

| Exit | Meaning |
| --- | --- |
| `0` | Passed the selected checks. Warnings are allowed by default. |
| `1` | At least one error, or a warning under `--strict`. A readable file with invalid ZIP contents also returns `1`. |
| `2` | Invalid arguments, unreadable input or a runtime problem. Read standard error. |

## What a pass covers

- **Archive** — one folder such as `parcel/` with `parcel/parcel.php`. Checks include invalid paths, ASCII case collisions, Unix symlinks, encryption and common local or development files.
- **Entry point** — PHP syntax under the current interpreter, a matching global class and direct constructor assignments for `name`, `version` and `ps_versions_compliancy`. Computed values can remain unknown.
- **Optional files** — compares available `config.xml` metadata and flags malformed `composer.json` or a potentially missing `vendor/autoload.php`. Check how your project supplies dependencies before acting on that warning.

Limits are 256 MiB per ZIP, 20,000 entries, 1 GiB of declared uncompressed data and 1 MiB per inspected file. The checker reads only the entry point, `config.xml` and `composer.json` beyond the archive inventory.

A pass cannot establish security or runtime compatibility. Test installation and upgrades on a staging shop. See PrestaShop’s [module file structure](https://devdocs.prestashop-project.org/9/modules/creation/module-file-structure/) and [module class](https://devdocs.prestashop-project.org/9/modules/concepts/module-class/) guides.

## Tests and local results

Both test scripts require `proc_open`. Run `php tests.php` for the regression suite. To check a trusted local modules directory, run either command while the files are unchanged.

```sh
php corpus.php /path/to/modules
php corpus.php /path/to/modules --only=module_one,module_two
```

The script rebuilds a temporary ZIP for each direct child with a matching PHP entry point, then runs the default checks. It skips links, version control metadata and common private files. Filters can miss secrets. Keep the archives and per-module output local.

| Local PrestaShop tree | Rebuilt ZIPs | Files | Errors | Warnings |
| --- | ---: | ---: | ---: | ---: |
| 8.1.7 | 66 | 1,708 | 0 | 2 |
| 9.1.3 | 67 | 3,512 | 0 | 6 |

These two runs used PHP 8.1.34. Both reported one `NAME_UNKNOWN` and one `VERSION_UNKNOWN`. The second also reported three `VENDOR_MISSING` warnings and one `DEV_FILES` warning. The trees may overlap. These counts describe rebuilt packages only and say nothing about adoption, original release archives or successful installations.
