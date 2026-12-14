# Contributing to ModuleParcel

A useful bug report describes a ZIP that passes when it should fail, or a release that trips a check unnecessarily. English and French are both welcome.

1. Run `php moduleparcel.php --version` and `php -v`.
2. Reduce the case to invented file names and a short PHP snippet. The fixtures in `demo.php` are a starting point.
3. Include the command, issue code, expected outcome and reason. Link a relevant PrestaShop rule where one exists. Keep private shop data and real ZIPs out of public issues.
4. For sensitive findings, follow [SECURITY.md](SECURITY.md).

## Pull requests

Keep the checker runnable as a single file with PHP 8.1 and the extensions listed in the [README](README.md). Never load PHP from the inspected ZIP. Prefer an explicit warning over a guessed result when metadata is computed at runtime.

Add a regression test in `tests.php` using `fixtureFiles()`, `codes()` or `withArchive()`. Run the following in a fresh checkout.

```sh
php tests.php
php demo.php
php moduleparcel.php --strict --ps=9.1.3 --expect=1.2.0 examples/parcel.zip
php moduleparcel.php examples/parcel-broken.zip
```

The last command should return 1 and report `MODULE_NAME` and `CONFIG_VERSION`. Keep generated ZIPs and reports out of commits. Update both guides for changes in usage or exit codes.

## Next work

- Add fixtures for modules with custom Composer vendor directories and document how to suppress false positives without hiding missing dependencies.
- Compare two release archives and report removed upgrade scripts.
- Add a small, publicly reproducible set of licensed module samples pinned to upstream releases.
