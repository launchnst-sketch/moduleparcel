<?php
declare(strict_types=1);

namespace ModuleParcel;

use RuntimeException;

require __DIR__ . '/moduleparcel.php';
require __DIR__ . '/demo.php';

$checks = 0;
function check(bool $ok, string $message): void
{
    global $checks;
    ++$checks;
    if (!$ok) {
        throw new RuntimeException("Check $checks failed: $message");
    }
}

function withArchive(array $files, callable $test): void
{
    $path = sys_get_temp_dir() . '/parcel ' . bin2hex(random_bytes(12)) . '.zip';
    writeFixture($path, $files);
    try {
        $test($path);
    } finally {
        unlink($path);
    }
}

function codes(array $files, ?string $target = null, ?string $expected = null): array
{
    $out = [];
    withArchive($files, function ($path) use (&$out, $target, $expected) {
        $out = array_column(inspectArchive($path, $target, $expected)['issues'], 'code');
    });
    return $out;
}

function runCli(array $args): array
{
    $proc = proc_open([PHP_BINARY, __DIR__ . '/moduleparcel.php', ...$args],
        [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('proc_open is required by the test suite.');
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [proc_close($proc), $output];
}

$good = fixtureFiles();
$main = $good['parcel/parcel.php'];
check(codes($good, '8.0.0', '1.2.0') === [], 'Minimum is inclusive');
check(codes($good, '9.99.99') === [], 'Maximum is inclusive');
check(codes($good, '1.7.8.11') === ['PS_TARGET'], 'Older shop');
check(codes($good, '10.0.0') === ['PS_TARGET'], 'Newer shop');
check(codes($good, null, '1.2.1') === ['RELEASE_VERSION'], 'Wrong release tag');
check(codes(fixtureFiles(true)) === ['MODULE_NAME', 'CONFIG_VERSION'], 'Broken demo');
check(codes(['parcel.php' => $main]) === ['ROOT_LAYOUT'], 'Loose file');
check(codes(['parcel/src/parcel.php' => $main]) === ['ENTRY_MISSING'], 'Nested entry');
check(codes(['parcel-main/parcel.php' => $main]) === ['FOLDER_NAME'], 'Git archive suffix');
check(codes($good + ['another/index.php' => '']) === ['ROOT_LAYOUT'], 'Multiple module roots');
check(codes($good + ['parcel/F.php' => '', 'parcel/f.php' => '']) === ['PATH_COLLISION'], 'ASCII case');
check(codes($good + ['parcel/x/../y' => '']) === ['INVALID_PATH'], 'Relative segment');
check(codes($good + ['parcel/a\\b' => '']) === ['INVALID_PATH'], 'Windows separators');
check(codes($good + ['parcel/.env' => '']) === ['LOCAL_FILES'], 'Local settings');
check(codes($good + ['parcel/.env.example' => '']) === [], 'Template settings');
check(codes($good + ['parcel/.git/HEAD' => '']) === ['LOCAL_FILES'], 'Git metadata');
check(codes($good + ['__MACOSX/._x' => '', '.DS_Store' => '']) === ['OS_FILES'], 'Finder files');
check(codes($good + ['parcel/node_modules/file' => '']) === ['DEV_FILES'], 'Dev artifacts');
check(codes($good + ['parcel/config.xml' => '<module>']) === ['CONFIG_XML'], 'Malformed config');
check(codes($good + ['parcel/config.xml' => '<!DOCTYPE module><module/>']) === ['CONFIG_FORMAT'], 'Skip DTD');
check(codes($good + ['parcel/config.xml' => '<module><name><![CDATA[Other]]></name></module>']) === ['CONFIG_NAME'], 'CDATA name');
check(codes($good + ['parcel/composer.json' => 'false']) === ['COMPOSER_JSON'], 'Invalid manifest');
check(codes($good + ['parcel/composer.json' => '{"require":{"php":"^8.1"}}']) === [], 'Platform-only requirements');
$deps = $good + ['parcel/composer.json' => '{"require":{"vendor/example":"^1"}}'];
check(codes($deps) === ['VENDOR_MISSING'], 'Dependency check');
check(codes($deps + ['parcel/vendor/autoload.php' => '']) === [], 'Autoloader present');
check(codes(['parcel/parcel.php' => str_repeat('x', MAX_READ_BYTES + 1)]) === ['MEMBER_LIMIT'], 'Bound reads');
check(codes(['parcel/parcel.php' => str_replace('8.0.0', '10.0.0', $main)]) === ['PS_RANGE'], 'Backwards bounds');
check(codes(['parcel/parcel.php' => str_replace("'9.99.99'", '_PS_VERSION_', $main)], '9.1.3') === ['PS_UNKNOWN'], 'Dynamic compatibility');
withArchive($good, function ($path) {
    $before = hash_file('sha256', $path);
    [$status, $out] = runCli(['--json', '--ps=9.1.3', '--expect=1.2.0', $path]);
    $r = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
    check($status === 0 && $r['passed'] && $r['version'] === '1.2.0' && $r['files'] === 1, 'JSON report');
    check(!str_contains($out, $path), 'No local path in JSON');
    check(runCli(['--json', '--html', $path])[0] === 2, 'Conflicting flags');
    check(runCli(['--ps=bad', $path])[0] === 2, 'Invalid target');
    check(runCli(['--version'])[0] === 0, 'Version');
    check(runCli(['--help'])[0] === 0, 'Help');
    check(runCli([$path, $path])[0] === 2, 'One ZIP at a time');
    check($before === hash_file('sha256', $path), 'Source does not change');
});
withArchive($good + ['parcel/.DS_Store' => ''], function ($path) {
    check(runCli([$path])[0] === 0, 'Warning only');
    check(runCli(['--strict', $path])[0] === 1, 'Strict mode');
});
withArchive(fixtureFiles(true), function ($path) {
    [$status, $out] = runCli(['--html', $path]);
    check($status === 1 && str_contains($out, 'MODULE_NAME') && str_contains($out, 'CONFIG_VERSION'), 'HTML remediation');
});
check(runCli([__FILE__])[0] === 1, 'Invalid ZIP');
check(runCli([__DIR__ . '/missing.zip'])[0] === 2, 'Missing ZIP');
check(runCli([])[0] === 2, 'Path required');


check(codes($good, '8.0') === [], 'Zero-pad a short target when comparing shop versions');
check(codes($good + ['parcel/img' => '', 'parcel/img/logo.png' => '']) === ['PATH_COLLISION'], 'A file is also a directory');
withArchive($good + ['parcel/.DS_Store' => ''], function ($path) {
    [$status, $out] = runCli(['--strict', '--html', $path]);
    check($status === 1 && str_contains($out, 'Fix before release'), 'HTML respects strict mode');
});

$entry = inspectEntry(<<<'ENTRY'
<?php
namespace Vendor { class Cart_Test {} }
namespace {
    // class cart_test {}
    $unused = Other::class;
    $helper = new class {};
    class Cart_Test extends CustomBase {
        function __construct() {
            $this->name /* technical name */ = 'cart_test';
            $this->version = "1.5.0";
            $this->ps_versions_compliancy = ['min' => '8.0.0', 'max' => _PS_VERSION_];
            $helper = new class { function __construct() { $this->name = 'nested'; } };
            throw new \Exception('Metadata checks must never run the constructor.');
        }
        public function other() { $this->name = 'unrelated'; }
    }
    class Tail { function __construct() { $this->name = 'other'; } }
}
ENTRY, 'cart_test');
check($entry['class'] === 'Cart_Test' && $entry['issues'] === [], 'Global module class may extend a custom base');
check($entry['name'] === 'cart_test' && $entry['version'] === '1.5.0', 'Read only direct constructor assignments');
check($entry['min'] === '8.0.0' && $entry['max'] === null, 'Keep a literal bound even if the other is dynamic');

$entry = inspectEntry(<<<'ENTRY'
<?php
class parcel extends Module {
    public function __construct() {
        $this->name = 'other';
        $this->version = '2.0' . VERSION_SUFFIX;
        $this->ps_versions_compliancy = array('min' => '1.7.8', 'max' => '9.1.0', 'extra' => ['min' => '0']);
    }
}
ENTRY, 'parcel');
check(array_column($entry['issues'], 'code') === ['MODULE_NAME', 'VERSION_UNKNOWN'], 'Distinguish mismatches from dynamic expressions');
check($entry['min'] === '1.7.8' && $entry['max'] === '9.1.0', 'Support long array syntax and ignore nested values');

$entry = inspectEntry(<<<'ENTRY'
<?php
class Parcel extends Module {
    public function __construct() {
        $this->name = 'parcel_' . $suffix;
        $this->version = "1.$minor";
        $this->ps_versions_compliancy = ['min' => '8.' . $minor, 'max' => '9.0.0'];
    }
}
ENTRY, 'parcel');
check($entry['name'] === null && $entry['version'] === null, 'Do not guess concatenations or interpolated values');
check(array_column($entry['issues'], 'level') === ['warning', 'warning'], 'Unknown fields are warnings');
check($entry['min'] === null && $entry['max'] === '9.0.0', 'Do not guess dynamic minimum');

$entry = inspectEntry('<?php class Parcel { function __construct() { $this->name="x"; $this->name="parcel"; } }', 'parcel');
check($entry['name'] === null && $entry['issues'][0]['code'] === 'NAME_UNKNOWN', 'Ambiguous assignments remain unknown');
$entry = inspectEntry('<?php namespace Hidden; class Parcel {}', 'parcel');
check($entry['issues'][0]['code'] === 'MAIN_CLASS', 'A namespaced class cannot stand in for the global module class');
$entry = inspectEntry('<?php /* class Parcel {} */ $x = Parcel::class; $y = new class extends Parcel {};', 'parcel');
check($entry['class'] === null && $entry['issues'][0]['code'] === 'MAIN_CLASS', 'Ignore comments, class constants and anonymous classes');
$entry = inspectEntry('<?php class Parcel { private function secretIdentifier( }', 'parcel');
check($entry['issues'][0]['code'] === 'PHP_SYNTAX' && !str_contains($entry['issues'][0]['message'], 'secretIdentifier'), 'Report a parse error without quoting source');

$mutations = <<<'ENTRY'
<?php
class Parcel extends Module {
    public function __construct() {
        $this->name = 'parcel';
        $this->version = '1.0';
        $this->ps_versions_compliancy = ['min' => '8.0', 'max' => '9.0'];
        $reader = $this->ps_versions_compliancy['min'];
        $helper = new class(function () {}) {
            public function __construct() { $this->version = '2.0'; $this->name = 'other'; }
        };
        $same = $this->version === '1.0';
        $className = Parcel::class;
ENTRY;
$entry = inspectEntry($mutations . '}}', 'parcel');
check($entry['issues'] === [] && $entry['min'] === '8.0', 'Ignore reads and assignments in nested classes');
$entry = inspectEntry($mutations . '$this->version .= "-beta"; if ($flag) { $this->name = "other"; } }}', 'parcel');
check($entry['version'] === null && $entry['name'] === null, 'Compound and conditional writes invalidate old literals');
$entry = inspectEntry($mutations . '$this->ps_versions_compliancy["max"] = LATEST; }}', 'parcel');
check($entry['min'] === '8.0' && $entry['max'] === null, 'Invalidate only the overwritten bound');
$entry = inspectEntry($mutations . '$this->ps_versions_compliancy[$k] = "9.1"; }}', 'parcel');
check($entry['min'] === null && $entry['max'] === null, 'A dynamic key can overwrite either bound');
echo "OK  $checks checks", PHP_EOL;
