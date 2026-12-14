<?php
declare(strict_types=1);

/**
 * ModuleParcel — inspect a PrestaShop release archive without loading the shop.
 * SPDX-License-Identifier: MIT
 */
namespace ModuleParcel;

use RuntimeException;
use ZipArchive;

const VERSION = '0.1.0';
const MAX_ENTRIES = 20000;
const MAX_INPUT_BYTES = 268435456;
const MAX_READ_BYTES = 1048576;
const MAX_UNPACKED_BYTES = 1073741824;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function numericVersion(string $value): bool
{
    return preg_match('/^[0-9]+(?:\.[0-9]+){1,3}$/D', $value) === 1;
}

function shopVersion(string $value): string
{
    return implode('.', array_pad(explode('.', $value), 4, '0'));
}

function issue(array &$report, string $code, string $message, string $level = 'error'): void
{
    $report['issues'][] = compact('code', 'level', 'message');
}

/** Read a single known member. Never extract the archive or include its PHP files. */
function readMember(ZipArchive $zip, int $index, array &$report, string $label): ?string
{
    $stat = $zip->statIndex($index);
    if (!$stat || $stat['size'] > MAX_READ_BYTES) {
        issue($report, 'MEMBER_LIMIT', "Keep $label under 1 MiB so it can be checked.");
        return null;
    }
    $value = @$zip->getFromIndex($index, MAX_READ_BYTES + 1);
    if ($value === false || strlen($value) !== $stat['size']) {
        issue($report, 'READ_FAILED', "Cannot read $label. Rebuild the archive without encryption.");
        return null;
    }
    return $value;
}

/** Return a relative file index only when one unambiguous module folder exists. */
function inventory(ZipArchive $zip, array &$report): array
{
    $report['entries'] = $zip->numFiles;
    if ($zip->numFiles > MAX_ENTRIES) {
        issue($report, 'ENTRY_LIMIT', 'Reduce the archive to 20,000 entries or fewer.');
        return [];
    }
    $roots = $files = $seen = $flags = [];
    $rootFiles = false;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        if (!$stat) {
            issue($report, 'BAD_ENTRY', 'An entry could not be read. Rebuild the ZIP.');
            return [];
        }
        $path = $stat['name'];
        $report['bytes'] += $stat['size'];
        if ($report['bytes'] > MAX_UNPACKED_BYTES) {
            issue($report, 'SIZE_LIMIT', 'Reduce the unpacked size to 1 GiB or less.');
            return [];
        }
        if (strlen($path) > 1024 || preg_match('~[\x00-\x1f\x7f:\\\\]|^/|//|(?:^|/)\.{1,2}(?:/|$)~', $path)) {
            $flags['INVALID_PATH'] = ['Use only relative paths with forward slashes.', 'error'];
            continue;
        }
        if ($zip->getExternalAttributesIndex($i, $os, $attr)
            && $os === ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) {
            $flags['SYMLINK'] = ['Replace symbolic links with the actual files.', 'error'];
            continue;
        }
        if (($stat['encryption_method'] ?? 0) !== 0) {
            $flags['ENCRYPTED'] = ['Remove password protection from the module ZIP.', 'error'];
        }
        $folded = strtolower(rtrim($path, '/'));
        if (isset($seen[$folded])) {
            $flags['PATH_COLLISION'] = ['Remove duplicate entries and names differing only in ASCII case.', 'error'];
        }
        $seen[$folded] = str_ends_with($path, '/') ? 'dir' : 'file';
        if (preg_match('~(?:^|/)(?:__MACOSX|\.DS_Store|Thumbs\.db|\._[^/]*)(?:/|$)~i', $path)) {
            $flags['OS_FILES'] = ['Omit Finder and Windows metadata from the release.', 'warning'];
            continue;
        }
        if (preg_match('~(?:^|/)(?:\.git|\.svn|\.hg|auth\.json|\.env(?:\.(?!example$|dist$|sample$)[^/]*)?)(?:/|$)~i', $path)) {
            $flags['LOCAL_FILES'] = ['Remove version control data and local configuration files before distribution.', 'error'];
        }
        if (preg_match('~(?:^|/)(?:node_modules|\.idea|\.vscode)(?:/|$)~i', $path)) {
            $flags['DEV_FILES'] = ['Review editor and development directories in the release.', 'warning'];
        }
        if (!str_contains($path, '/')) {
            $rootFiles = true;
            continue;
        }
        [$folder, $relative] = explode('/', $path, 2);
        $roots[$folder] = true;
        if (!str_ends_with($path, '/')) {
            $files[$relative] = $i;
        }
    }
    foreach ($seen as $path => $kind) {
        $path = (string) $path;
        while (($slash = strrpos($path, '/')) !== false) {
            $path = substr($path, 0, $slash);
            if (($seen[$path] ?? null) === 'file') {
                $flags['PATH_COLLISION'] = ['Use distinct paths for files and directories.', 'error'];
                break 2;
            }
        }
    }
    foreach ($flags as $code => [$message, $level]) {
        issue($report, $code, $message, $level);
    }
    if ($rootFiles || count($roots) !== 1) {
        issue($report, 'ROOT_LAYOUT', 'Package exactly one module folder with no loose files beside it.');
        return [];
    }
    $module = (string) array_key_first($roots);
    if (!preg_match('/^[a-z0-9_]+$/D', $module)) {
        issue($report, 'FOLDER_NAME', 'Use a lowercase technical name. Remove repository and version suffixes.');
        return [];
    }
    $report['module'] = $module;
    $report['files'] = count($files);
    if (!isset($files[$module . '.php'])) {
        issue($report, 'ENTRY_MISSING', "Place $module.php directly in the $module folder. Check the letter case.");
    }
    return $files;
}

function checkConfig(string $source, array &$report): void
{
    if (str_contains($source, "\0") || stripos($source, '<!DOCTYPE') !== false) {
        issue($report, 'CONFIG_FORMAT', 'Use a plain UTF-8 config.xml without DTD declarations.', 'warning');
        return;
    }
    $xml = @simplexml_load_string($source, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
    if ($xml === false || $xml->getName() !== 'module') {
        issue($report, 'CONFIG_XML', 'Regenerate the unreadable config.xml or omit it.', 'warning');
        return;
    }
    foreach (['name' => $report['module'], 'version' => $report['version']] as $tag => $expected) {
        if ($expected !== null && isset($xml->{$tag}) && trim((string) $xml->{$tag}) !== $expected) {
            issue($report, 'CONFIG_' . strtoupper($tag), "Regenerate config.xml. Its $tag differs from the module.", 'warning');
        }
    }
}

function checkRelease(array &$report, ?string $target, ?string $expected): void
{
    $min = $report['min'];
    $max = $report['max'];
    $validMin = $min !== null && numericVersion($min);
    $validMax = $max !== null && numericVersion($max);
    if ($validMin && $validMax && version_compare(shopVersion($min), shopVersion($max), '>')) {
        issue($report, 'PS_RANGE', 'The declared minimum shop version exceeds the maximum.');
    }
    if ($target !== null) {
        if (($validMin && version_compare(shopVersion($target), shopVersion($min), '<')) || ($validMax && version_compare(shopVersion($target), shopVersion($max), '>'))) {
            issue($report, 'PS_TARGET', 'The target shop is outside a declared version bound.');
        } elseif (!$validMin || !$validMax) {
            issue($report, 'PS_UNKNOWN', 'Cannot verify both shop version bounds. Check dynamic values in a test shop.', 'warning');
        }
    }
    if ($expected !== null && $expected !== $report['version']) {
        issue($report, 'RELEASE_VERSION', 'The declared version does not match the expected release, or is not a literal.');
    }
}

function inspectArchive(string $filename, ?string $target = null, ?string $expected = null): array
{
    if (str_contains($filename, '://') || !is_file($filename) || !is_readable($filename)) {
        throw new RuntimeException('Choose a readable ZIP file on local disk.');
    }
    $report = [
        'tool' => 'ModuleParcel ' . VERSION, 'module' => null, 'class' => null, 'name' => null,
        'version' => null, 'min' => null, 'max' => null, 'target' => $target, 'expected' => $expected,
        'entries' => 0, 'files' => 0, 'bytes' => 0, 'issues' => [],
    ];
    if (filesize($filename) > MAX_INPUT_BYTES) {
        issue($report, 'ZIP_LIMIT', 'Reduce the ZIP size to 256 MiB or less.');
        return $report;
    }
    $zip = new ZipArchive();
    if (@$zip->open($filename, ZipArchive::RDONLY) !== true) {
        issue($report, 'INVALID_ZIP', 'Cannot open the ZIP. Check the format and rebuild the archive.');
        return $report;
    }
    try {
        $files = inventory($zip, $report);
        $entry = $report['module'] . '.php';
        if (!isset($files[$entry]) || $report['module'] === null) {
            return $report;
        }
        $php = readMember($zip, $files[$entry], $report, 'the main PHP file');
        if ($php !== null) {
            $meta = inspectEntry($php, $report['module']);
            $report['issues'] = array_merge($report['issues'], $meta['issues']);
            unset($meta['issues']);
            $report = array_replace($report, $meta);
            checkRelease($report, $target, $expected);
        }
        if (isset($files['config.xml'])) {
            $config = readMember($zip, $files['config.xml'], $report, 'config.xml');
            if ($config !== null) {
                checkConfig($config, $report);
            }
        }
        if (isset($files['composer.json'])) {
            $json = readMember($zip, $files['composer.json'], $report, 'composer.json');
            if ($json !== null) {
                $composer = json_decode($json);
                if (!is_object($composer)) {
                    issue($report, 'COMPOSER_JSON', 'Fix the invalid composer.json file.', 'warning');
                } elseif (!isset($files['vendor/autoload.php'])
                    && !empty(array_filter(array_keys((array) ($composer->require ?? [])), fn($name) => str_contains((string) $name, '/')))) {
                    issue($report, 'VENDOR_MISSING', 'Composer lists packages but vendor/autoload.php is absent. Check how dependencies are provided.', 'warning');
                }
            }
        }
    } finally {
        $zip->close();
    }
    return $report;
}

/** Only accept unescaped string literals. Never evaluate module expressions. */
function parcelLiteral(array|string|null $token): ?string
{
    if (($token[0] ?? null) !== T_CONSTANT_ENCAPSED_STRING) {
        return null;
    }
    $text = $token[1];
    if (!in_array($text[0], ["'", '"'], true) || str_contains($text, '\\')) {
        return null;
    }
    return substr($text, 1, -1);
}

/** Read the top-level 'min' and 'max' entries of a literal compatibility array. */
function parcelBounds(array $tokens, int $i): array
{
    $unknown = ['min' => null, 'max' => null];
    if (($tokens[$i][0] ?? null) === T_ARRAY) {
        ++$i;
    }
    if (!in_array($tokens[$i] ?? null, ['[', '('], true)) {
        return $unknown;
    }
    $bounds = $unknown;
    $depth = 1;
    while (isset($tokens[++$i])) {
        $t = $tokens[$i];
        if (in_array($t, ['[', '(', '{'], true) || in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
            ++$depth;
        } elseif (in_array($t, [']', ')', '}'], true)) {
            if (--$depth === 0) {
                return ($tokens[$i + 1] ?? null) === ';' ? $bounds : $unknown;
            }
        } elseif ($depth === 1 && $t[0] === T_ELLIPSIS) {
            return $unknown;
        } elseif ($depth === 1 && ($tokens[$i + 1][0] ?? null) === T_DOUBLE_ARROW) {
            $key = parcelLiteral($t);
            if ($key === 'min' || $key === 'max') {
                $bounds[$key] = in_array($tokens[$i + 3] ?? null, [',', ']', ')'], true)
                    ? parcelLiteral($tokens[$i + 2] ?? null) : null;
            }
        }
    }
    return $unknown;
}

/** Find the end of one balanced token group, including nested groups. */
function parcelGroupEnd(array $tokens, int $i, string $open, string $close): int
{
    $depth = 1;
    while (isset($tokens[++$i])) {
        $t = $tokens[$i];
        if ($t === $open || ($open === '{' && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            ++$depth;
        } elseif ($t === $close && --$depth === 0) {
            break;
        }
    }
    return $i;
}

/** Inspect the global module class and direct assignments in its constructor. */
function inspectEntry(string $php, string $module): array
{
    $info = ['class' => null, 'name' => null, 'version' => null, 'min' => null, 'max' => null, 'issues' => []];
    try {
        $tokens = array_values(array_filter(
            @token_get_all($php, TOKEN_PARSE),
            static fn ($t) => !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
    } catch (\CompileError $e) {
        $info['issues'][] = [
            'code' => 'PHP_SYNTAX', 'level' => 'error',
            'message' => 'Entry point cannot be parsed by this PHP version on line ' . $e->getLine() . '.',
        ];
        return $info;
    }

    $global = true;
    foreach ($tokens as $i => $token) {
        if ($token[0] === T_NAMESPACE) {
            $global = ($tokens[$i + 1] ?? null) === '{';
        }
        if ($global && $token[0] === T_CLASS && ($tokens[$i + 1][0] ?? null) === T_STRING
            && strcasecmp($tokens[$i + 1][1], $module) === 0) {
            $info['class'] = $tokens[$i + 1][1];
            break;
        }
    }
    if ($info['class'] === null) {
        $info['issues'][] = [
            'code' => 'MAIN_CLASS', 'level' => 'error',
            'message' => 'Declare a global class matching the module folder in the entry point.',
        ];
        return $info;
    }

    $depth = 0;
    $constructor = false;
    $seen = [];
    for (++$i; isset($tokens[$i]); ++$i) {
        $t = $tokens[$i];
        if ($t === '{' || in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
            ++$depth;
        } elseif ($t === '}' && --$depth === 0) {
            break;
        } elseif ($depth === 1 && $t[0] === T_FUNCTION) {
            $constructor = strcasecmp($tokens[$i + 1][1] ?? '', '__construct') === 0;
        }
        if (!$constructor || $depth < 2) {
            continue;
        }
        // A nested class has a different $this. Ignore its entire body.
        if ($t[0] === T_CLASS && $tokens[$i - 1][0] !== T_DOUBLE_COLON) {
            if (($tokens[$i + 1] ?? null) === '(') {
                $i = parcelGroupEnd($tokens, $i + 1, '(', ')');
            }
            while (isset($tokens[++$i]) && $tokens[$i] !== '{') {
                // Skip extends and implements clauses.
            }
            $i = parcelGroupEnd($tokens, $i, '{', '}');
            continue;
        }
        if ($t[0] !== T_VARIABLE || $t[1] !== '$this'
            || ($tokens[$i + 1][0] ?? null) !== T_OBJECT_OPERATOR
            || ($tokens[$i + 2][0] ?? null) !== T_STRING) {
            continue;
        }
        $key = $tokens[$i + 2][1];
        if (!in_array($key, ['name', 'version', 'ps_versions_compliancy'], true)) {
            continue;
        }
        $op = $i + 3;
        while (($tokens[$op] ?? null) === '[') {
            $op = parcelGroupEnd($tokens, $op, '[', ']') + 1;
        }
        if (!in_array($tokens[$op][0] ?? null, ['=', T_CONCAT_EQUAL, T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL,
            T_DIV_EQUAL, T_MOD_EQUAL, T_POW_EQUAL, T_AND_EQUAL, T_OR_EQUAL, T_XOR_EQUAL, T_SL_EQUAL, T_SR_EQUAL,
            T_COALESCE_EQUAL, T_INC, T_DEC], true) && !in_array($tokens[$i - 1][0], [T_INC, T_DEC], true)) {
            continue;
        }
        // Conditional, compound and repeated writes make the final value uncertain.
        $direct = $depth === 2 && $op === $i + 3 && $tokens[$op] === '='
            && in_array($tokens[$i - 1], ['{', ';', '}'], true) && !isset($seen[$key]);
        if ($key === 'name' || $key === 'version') {
            $info[$key] = $direct && ($tokens[$i + 5] ?? null) === ';'
                ? parcelLiteral($tokens[$i + 4]) : null;
        } elseif ($op === $i + 6 && in_array(parcelLiteral($tokens[$i + 4]), ['min', 'max'], true)) {
            $info[parcelLiteral($tokens[$i + 4])] = null;
        } else {
            $bounds = $direct ? parcelBounds($tokens, $i + 4) : [];
            $info['min'] = $bounds['min'] ?? null;
            $info['max'] = $bounds['max'] ?? null;
        }
        $seen[$key] = true;
    }

    if ($info['name'] === null) {
        $info['issues'][] = [
            'code' => 'NAME_UNKNOWN', 'level' => 'warning',
            'message' => 'Check the module name manually. No unambiguous string literal was found in the constructor.',
        ];
    } elseif ($info['name'] !== $module) {
        $info['issues'][] = [
            'code' => 'MODULE_NAME', 'level' => 'error',
            'message' => 'Make $this->name match the module folder exactly.',
        ];
    }
    if ($info['version'] === null || trim($info['version']) === '') {
        $info['issues'][] = [
            'code' => 'VERSION_UNKNOWN', 'level' => 'warning',
            'message' => 'Check the module version manually. No unambiguous non-empty string was found in the constructor.',
        ];
    }
    return $info;
}

function showValue(?string $value): string
{
    if ($value === null || trim($value) === '') {
        return 'unknown';
    }
    return substr(preg_replace('/[^a-z0-9._+\-]/i', '?', $value), 0, 100);
}

/** Standalone, printable, with no external assets. */
function htmlReport(array $report): string
{
    $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $name = $escape(showValue($report['module']));
    $result = !$report['passed'] ? 'Fix before release' : ($report['warnings'] ? 'Review warnings' : 'Checks passed');
    $tone = !$report['passed'] ? 'error' : ($report['warnings'] ? 'warning' : 'pass');
    $stats = '';
    foreach (['Release' => showValue($report['version']), 'Files' => (string) $report['files'],
        'Shop minimum' => showValue($report['min']), 'Shop maximum' => showValue($report['max']),
        'Target shop' => $report['target'] ?? 'Any', 'Expected release' => $report['expected'] ?? 'Any'] as $label => $value) {
        $stats .= '<div><dt>' . $label . '</dt><dd>' . $escape($value) . '</dd></div>';
    }
    $rows = '';
    foreach ($report['issues'] as $item) {
        $rows .= '<li><code class="' . $escape($item['level']) . '">' . $escape($item['code']) . '</code>'
            . '<span>' . $escape($item['message']) . '</span></li>';
    }
    $rows = $rows ?: '<li>No findings for the selected checks.</li>';
    $tool = $escape($report['tool']);
    return <<<HTML
<!doctype html>
<html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>$name · ModuleParcel</title>
<style>
*{box-sizing:border-box}body{margin:0;color:#172937;background:#f2f4f3;font:16px/1.5 system-ui,sans-serif}
main{width:min(92%,830px);margin:5vh auto;background:white;border:1px solid #dfe5e6;padding:clamp(20px,5vw,58px)}
header,section{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
header{padding-bottom:18px;border-bottom:2px solid #172937;font-size:14px}
h1{font-size:clamp(24px,4vw,36px);line-height:1.15;letter-spacing:-.04em;margin:28px 0;overflow-wrap:anywhere}
.pass{color:#00634c;background:#e6f7ee}.error{color:#982e22;background:#fff0eb}.warning{color:#7a4806;background:#fff2d6}
b,code{font:600 13px ui-monospace,monospace;padding:6px 9px;border-radius:4px}
dl{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(185px,100%),1fr));gap:22px;margin:12px 0 34px}
dd{font-size:19px;margin:3px 0 0;font-weight:600;overflow-wrap:anywhere}dt,footer,small{font-size:14px;color:#536673}
ul{list-style:none;padding:0;margin:6px 0 26px}li{display:flex;align-items:baseline;gap:12px;flex-wrap:wrap;
padding:16px 0;border-top:1px solid #e4e9e9}li span{flex:1 1 270px}footer{border-top:1px solid #d4dcdc;padding-top:16px}
@media print{body{background:white}main{width:100%;margin:0;border:0;padding:0}li{break-inside:avoid}}
</style>
<main><header><strong>$tool</strong><small>PrestaShop module ZIP</small></header>
<section><h1>$name</h1><b class="$tone">$result</b></section>
<dl>$stats</dl><section><strong>Findings</strong><small>{$report['errors']} errors · {$report['warnings']} warnings</small></section>
<ul>$rows</ul><footer>Static package review only. Test installation and upgrade on a staging shop before deployment.</footer></main>
</html>
HTML;
}

function cli(array $args): int
{
    $format = 'text';
    $strict = false;
    $literal = false;
    $filename = $target = $expected = null;
    foreach ($args as $arg) {
        if (!$literal && $arg === '--') {
            $literal = true;
        } elseif (!$literal && in_array($arg, ['--help', '-h'], true)) {
            echo <<<'HELP'
ModuleParcel | PrestaShop module ZIP checks

  php moduleparcel.php [--ps=9.1.3] [--expect=1.2.0] [--strict] [--json|--html] module.zip

  --ps=X.Y.Z     Check a target shop against literal version bounds.
  --expect=X.Y.Z Require an exact module version (numeric, 2 to 4 components).
  --strict       Fail on warnings too.
  --json         Print a machine-readable report.
  --html         Print a standalone HTML report. Redirect it to a new .html file.
  --             Treat the next argument as a path even if it starts with a dash.

Exit status 0: accepted by policy, 1: findings, 2: usage or runtime problem.

HELP;
            return 0;
        } elseif (!$literal && $arg === '--version') {
            echo 'ModuleParcel ' . VERSION . PHP_EOL;
            return 0;
        } elseif (!$literal && $arg === '--strict') {
            $strict = true;
        } elseif (!$literal && in_array($arg, ['--json', '--html'], true) && $format === 'text') {
            $format = substr($arg, 2);
        } elseif (!$literal && str_starts_with($arg, '--ps=') && $target === null && numericVersion(substr($arg, 5))) {
            $target = substr($arg, 5);
        } elseif (!$literal && str_starts_with($arg, '--expect=') && $expected === null && numericVersion(substr($arg, 9))) {
            $expected = substr($arg, 9);
        } elseif ($filename === null && ($literal || !str_starts_with($arg, '-'))) {
            $filename = $arg;
        } else {
            throw new RuntimeException('Invalid or conflicting arguments. Run with --help.');
        }
    }
    if ($filename === null) {
        throw new RuntimeException('Provide one module ZIP. Run with --help for examples.');
    }
    foreach (['zip', 'tokenizer', 'SimpleXML'] as $ext) {
        if (!extension_loaded($ext)) {
            throw new RuntimeException("Enable the PHP $ext extension.");
        }
    }
    $r = inspectArchive($filename, $target, $expected);
    $counts = array_count_values(array_column($r['issues'], 'level'));
    $r['errors'] = $counts['error'] ?? 0;
    $r['warnings'] = $counts['warning'] ?? 0;
    $r['strict'] = $strict;
    $r['passed'] = !$r['errors'] && (!$strict || !$r['warnings']);
    if ($format === 'json') {
        echo json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), PHP_EOL;
    } elseif ($format === 'html') {
        echo htmlReport($r), PHP_EOL;
    } else {
        printf("%s  |  %s  %s  |  %d files\n", $r['tool'], showValue($r['module']), showValue($r['version']), $r['files']);
        printf("Declared shop versions: %s to %s\n", showValue($r['min']), showValue($r['max']));
        foreach ($r['issues'] as $issue) {
            printf("%-7s  %s  %s\n", strtoupper($issue['level']), $issue['code'], $issue['message']);
        }
        printf("%s  |  %d errors, %d warnings\n", $r['passed'] ? 'PASS' : 'FAIL', $r['errors'], $r['warnings']);
    }
    return $r['passed'] ? 0 : 1;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        exit(cli(array_slice($argv, 1)));
    } catch (RuntimeException $e) {
        fwrite(STDERR, 'ModuleParcel: ' . $e->getMessage() . PHP_EOL);
        exit(2);
    } catch (\Throwable) {
        fwrite(STDERR, "ModuleParcel: inspection failed. Check the archive and PHP installation.\n");
        exit(2);
    }
}
