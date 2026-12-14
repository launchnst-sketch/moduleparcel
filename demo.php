<?php
declare(strict_types=1);

namespace ModuleParcel;

use RuntimeException;
use ZipArchive;

/** Minimal parser fixtures. Never install these files on a shop. */
function fixtureFiles(bool $broken = false): array
{
    $entry = <<<'CODE'
<?php
if (!defined('_PS_VERSION_')) {
    exit;
}
class Parcel extends Module
{
    public function __construct()
    {
        $this->name = 'parcel';
        $this->version = '1.2.0';
        $this->ps_versions_compliancy = ['min' => '8.0.0', 'max' => '9.99.99'];
        parent::__construct();
    }
}
CODE;
    if ($broken) {
        return [
            'parcel/parcel.php' => str_replace("'parcel'", "'oldparcel'", $entry),
            'parcel/config.xml' => '<module><name>parcel</name><version>1.0.0</version></module>',
        ];
    }
    return ['parcel/parcel.php' => $entry];
}

function writeFixture(string $path, array $files): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException('Cannot create a new archive. Check permissions and existing files.');
    }
    foreach ($files as $name => $source) {
        if (!$zip->addFromString($name, $source)) {
            throw new RuntimeException('Could not write a fixture.');
        }
    }
    if (!$zip->close()) {
        throw new RuntimeException('Could not close the archive.');
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    try {
        $folder = __DIR__ . '/examples';
        if (is_link($folder) || (!is_dir($folder) && !mkdir($folder, 0755))) {
            throw new RuntimeException('Cannot create examples directory.');
        }
        foreach (['parcel.zip' => false, 'parcel-broken.zip' => true] as $filename => $broken) {
            $path = $folder . '/' . $filename;
            if (file_exists($path) || is_link($path)) {
                echo "Skipped existing examples/$filename\n";
                continue;
            }
            writeFixture($path, fixtureFiles($broken));
            echo "Created examples/$filename\n";
        }
    } catch (\Throwable $e) {
        fwrite(STDERR, $e->getMessage() . PHP_EOL);
        exit(2);
    }
}
