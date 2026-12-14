<?php

declare(strict_types=1);

/**
 * Offline smoke test for PHP 8.1+ CLI with ext-zip and proc_open enabled.
 *
 *   php corpus.php /path/to/modules [--only=module_one,module_two]
 *
 * Each direct child NAME containing a regular NAME.php becomes NAME.zip,
 * with NAME/ at the archive root. The local CLI runs once per archive.
 * It must return 0 or 1 and one JSON object with module (string or null)
 * and issues (a list of objects with code, level and message). Only counts,
 * local module names and issue codes are printed. Exit is the highest CLI
 * status, or 2 for an empty/incomplete selection or a technical failure.
 *
 * Use a trusted, stationary local tree. No PHP from the modules is loaded.
 * VCS metadata, links, special files and common private files are skipped.
 * Name filters cannot identify every secret. ZIPs stay local and are removed
 * on normal completion and exceptions. A forced kill can leave a temporary
 * directory. This tests repackaged trees, not original release ZIP metadata,
 * and does not check whether a reported finding is a true positive.
 */

// Keep filesystem diagnostics, paths and subprocess output out of reports.
ini_set('display_errors', '0');
ini_set('log_errors', '0');

function excluded(string $name): bool
{
    return (bool) preg_match(
        '/^(?:\.git|\.svn|\.hg|\.ssh|\.aws|\.gnupg|\.env.*|.*\.env|\.npmrc|\.pypirc|'
        . '\.netrc|\.git-credentials|auth\.json|(?:credentials?|secrets?)(?:\..*)?|'
        . 'id_(?:rsa|dsa|ecdsa|ed25519).*|.*\.(?:key|pem|p12|pfx|kdbx|log|sqlite3?|db|bak))$/iD',
        $name
    );
}

function selectModules(string $root, ?array $only): array
{
    $names = [];
    foreach (new FilesystemIterator($root) as $entry) {
        $name = $entry->getFilename();
        if (($only !== null && !in_array($name, $only, true)) || $entry->isLink()
            || !$entry->isDir() || excluded($name)) {
            continue;
        }
        $main = $entry->getPathname() . '/' . $name . '.php';
        if (!is_link($main) && is_file($main)) {
            $names[] = $name;
        }
    }
    if (!$names || ($only !== null && array_diff($only, $names))) {
        throw new RuntimeException();
    }
    sort($names, SORT_STRING);
    return $names;
}

function addTree(ZipArchive $zip, string $path, string $prefix): int
{
    if (!$zip->addEmptyDir($prefix)) {
        throw new RuntimeException();
    }
    $files = 0;
    foreach (new FilesystemIterator($path) as $entry) {
        if ($entry->isLink() || excluded($entry->getFilename())) {
            continue;
        }
        $local = $prefix . '/' . $entry->getFilename();
        if ($entry->isDir()) {
            $files += addTree($zip, $entry->getPathname(), $local);
        } elseif ($entry->isFile()) {
            if (!$zip->addFile($entry->getPathname(), $local)) {
                throw new RuntimeException();
            }
            ++$files;
        }
    }
    return $files;
}

function archiveModule(string $root, string $name, string $file): int
{
    $zip = new ZipArchive();
    if ($zip->open($file, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException();
    }
    try {
        return addTree($zip, $root . '/' . $name, $name);
    } finally {
        if (!$zip->close()) {
            throw new RuntimeException();
        }
    }
}

function inspectArchive(string $cli, string $file): array
{
    $process = proc_open(
        [PHP_BINARY, $cli, '--json', $file],
        [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]],
        $pipes,
        dirname($cli),
        null,
        ['bypass_shell' => true]
    );
    if (!is_resource($process)) {
        throw new RuntimeException();
    }
    try {
        fclose($pipes[0]);
        $raw = stream_get_contents($pipes[1]);
    } finally {
        fclose($pipes[1]);
        $status = proc_close($process);
    }
    if (!in_array($status, [0, 1], true) || $raw === false) {
        throw new RuntimeException();
    }
    $report = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
    if (!is_object($report) || !property_exists($report, 'module')
        || ($report->module !== null && !is_string($report->module))
        || !is_array($report->issues ?? null) || !array_is_list($report->issues)) {
        throw new RuntimeException();
    }
    $counts = ['error' => 0, 'warning' => 0];
    $codes = [];
    foreach ($report->issues as $issue) {
        if (!is_string($issue->code ?? null) || $issue->code === ''
            || !in_array($issue->level ?? null, ['error', 'warning'], true)
            || !is_string($issue->message ?? null)) {
            throw new RuntimeException();
        }
        ++$counts[$issue->level];
        $codes[$issue->code] = ($codes[$issue->code] ?? 0) + 1;
    }
    if (($report->errors ?? null) !== $counts['error'] || ($report->warnings ?? null) !== $counts['warning']
        || ($report->passed ?? null) !== ($status === 0) || ($counts['error'] > 0) !== ($status === 1)) {
        throw new RuntimeException();
    }
    ksort($codes, SORT_STRING);
    return [$status, $counts, $codes];
}

function runCorpus(array $args): int
{
    $cli = __DIR__ . '/moduleparcel.php';
    $only = $path = null;
    foreach ($args as $arg) {
        if ($only === null && str_starts_with($arg, '--only=')) {
            $only = explode(',', substr($arg, 7));
        } elseif ($path === null && $arg !== '' && !str_starts_with($arg, '-')) {
            $path = $arg;
        } else {
            throw new InvalidArgumentException();
        }
    }
    if (!$path || !is_dir($path) || !is_file($cli) || !extension_loaded('zip')
        || !function_exists('proc_open')) {
        throw new InvalidArgumentException();
    }
    $root = realpath($path);
    $tmp = realpath(sys_get_temp_dir());
    if (!$root || !$tmp || str_starts_with($tmp . '/', rtrim($root, '/') . '/')) {
        throw new RuntimeException();
    }
    $names = selectModules($root, $only);
    $dir = $tmp . '/moduleparcel-' . bin2hex(random_bytes(12));
    if (!mkdir($dir, 0700)) {
        throw new RuntimeException();
    }
    $status = $files = $errors = $warnings = 0;
    try {
        foreach ($names as $name) {
            $file = $dir . '/' . $name . '.zip';
            try {
                $size = archiveModule($root, $name, $file);
                [$exit, $counts, $codes] = inspectArchive($cli, $file);
                $status = max($status, $exit);
                $files += $size;
                $errors += $counts['error'];
                $warnings += $counts['warning'];
                printf("module=%s files=%d errors=%d warnings=%d codes=%s\n",
                    json_encode($name, JSON_THROW_ON_ERROR), $size, $counts['error'], $counts['warning'],
                    json_encode((object) $codes, JSON_THROW_ON_ERROR));
            } finally {
                if (file_exists($file) && !unlink($file)) {
                    throw new RuntimeException();
                }
            }
        }
    } finally {
        if (!rmdir($dir)) {
            throw new RuntimeException();
        }
    }
    printf("modules=%d files=%d errors=%d warnings=%d\n", count($names), $files, $errors, $warnings);
    return $status;
}

try {
    exit(runCorpus(array_slice($argv, 1)));
} catch (Throwable) {
    fwrite(STDERR, "corpus_failures=1\n");
    exit(2);
}
