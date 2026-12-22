<?php

declare(strict_types=1);

use GlpiPlugin\Mod\BrandManager;

if (!class_exists(Plugin::class, false)) {
    class Plugin
    {
        public static function getPhpDir(string $pluginName): string
        {
            if ($pluginName !== 'mod') {
                throw new RuntimeException('Unexpected plugin name.');
            }

            return dirname(__DIR__);
        }
    }
}

if (!class_exists(Toolbox::class, false)) {
    class Toolbox
    {
        public static function deleteDir(string $directory): void
        {
            foreach (scandir($directory) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $path = $directory . DIRECTORY_SEPARATOR . $entry;
                if (is_dir($path) && !is_link($path)) {
                    self::deleteDir($path);
                } else {
                    @unlink($path);
                }
            }

            @rmdir($directory);
        }
    }
}

$testRoot = sys_get_temp_dir() . '/mod-fingerprint-race-' . bin2hex(random_bytes(6));
$uploadDir = $testRoot . '/mod/uploads';
$manifestPath = $testRoot . '/mod/resource-fingerprints.json';
$lockPath = $testRoot . '/mod/resource-fingerprints.lock';

define('GLPI_ROOT', true);
define('GLPI_PLUGIN_DOC_DIR', $testRoot);
define('PLUGIN_MOD_VERSION', '12.0.7');

require __DIR__ . '/fixtures/UploadedFile.php';
require dirname(__DIR__) . '/src/BrandManager.php';

$makeChunk = static function (string $type, string $data): string {
    $payload = $type . $data;

    return pack('N', strlen($data))
        . $payload
        . pack('H*', hash('crc32b', $payload));
};

$makePng = static function (string $marker, int $width = 100, int $height = 55) use ($makeChunk): string {
    $header = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
    $scanlines = str_repeat("\0" . str_repeat("\0", $width * 3), $height);

    return "\x89PNG\r\n\x1a\n"
        . $makeChunk('IHDR', $header)
        . $makeChunk('IDAT', gzcompress($scanlines))
        . $makeChunk('tEXt', "Fingerprint\0" . $marker)
        . $makeChunk('IEND', '');
};

if (!mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
    throw new RuntimeException('Unable to create temporary upload directory.');
}

$process = null;
$lockHandle = null;
try {
    $legacyImage = $makePng('legacy-image-A');
    $legacyPath = $uploadDir . '/sample-logo-horizontal.png';
    if (file_put_contents($legacyPath, $legacyImage) === false) {
        throw new RuntimeException('Unable to create a legacy upload fixture.');
    }

    $lockHandle = fopen($lockPath, 'c');
    if ($lockHandle === false || !flock($lockHandle, LOCK_EX)) {
        throw new RuntimeException('Unable to acquire the test upload lock.');
    }

    $startedPath = $testRoot . '/worker-started';
    $resultPath = $testRoot . '/worker-fingerprint';
    $pluginRoot = dirname(__DIR__);
    $childCode = sprintf(
        'define("GLPI_ROOT", true); define("GLPI_PLUGIN_DOC_DIR", %s); define("PLUGIN_MOD_VERSION", "12.0.7"); '
        . 'class Plugin { public static function getPhpDir(string $name): string { return %s; } } '
        . 'require %s; require %s; file_put_contents(%s, "started"); '
        . '$fingerprint = \\GlpiPlugin\\Mod\\BrandManager::getResourceFingerprint("logo_m"); '
        . 'file_put_contents(%s, $fingerprint);',
        var_export($testRoot, true),
        var_export($pluginRoot, true),
        var_export(__DIR__ . '/fixtures/UploadedFile.php', true),
        var_export($pluginRoot . '/src/BrandManager.php', true),
        var_export($startedPath, true),
        var_export($resultPath, true),
    );

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open([PHP_BINARY, '-r', $childCode], $descriptors, $pipes, $pluginRoot);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start the concurrent fingerprint worker.');
    }
    fclose($pipes[0]);

    $deadline = microtime(true) + 5;
    while (!is_file($startedPath) && microtime(true) < $deadline) {
        usleep(10000);
    }
    if (!is_file($startedPath)) {
        throw new RuntimeException('The concurrent fingerprint worker did not start.');
    }

    // The child has entered the code path and must now be waiting on our
    // exclusive lock while the simulated upload transaction commits image B.
    usleep(250000);
    $workerStatus = proc_get_status($process);
    if (!$workerStatus['running']) {
        throw new RuntimeException('The lazy fingerprint request did not wait for the upload transaction lock.');
    }

    $newImage = $makePng('committed-image-B');
    $newHash = hash('sha256', $newImage);
    $newFilename = 'sample-logo-horizontal.' . $newHash . '.png';
    $newPath = $uploadDir . '/' . $newFilename;
    if (file_put_contents($newPath, $newImage) === false) {
        throw new RuntimeException('Unable to write the committed immutable upload.');
    }

    clearstatcache(true, $newPath);
    $newSize = filesize($newPath);
    $newMtime = filemtime($newPath);
    if (!is_int($newSize) || !is_int($newMtime)) {
        throw new RuntimeException('Unable to inspect the committed immutable upload.');
    }

    $writeManifest = new ReflectionMethod(BrandManager::class, 'writeResourceFingerprintManifest');
    $writeManifest->invoke(null, [
        'logo_m' => [
            'sha256' => $newHash,
            'size' => $newSize,
            'mtime' => $newMtime,
            'file' => $newFilename,
        ],
    ]);

    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
    $lockHandle = null;

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    $process = null;

    $workerFingerprint = is_file($resultPath) ? trim((string) file_get_contents($resultPath)) : '';
    $manifest = json_decode((string) file_get_contents($manifestPath), true);
    if (
        $exitCode !== 0
        || $workerFingerprint !== $newHash
        || !is_array($manifest)
        || ($manifest['logo_m']['sha256'] ?? null) !== $newHash
        || ($manifest['logo_m']['file'] ?? null) !== $newFilename
    ) {
        throw new RuntimeException(sprintf(
            "The lazy request overwrote or missed the newer manifest entry. Exit: %d; fingerprint: %s; stdout: %s; stderr: %s",
            $exitCode,
            $workerFingerprint,
            (string) $stdout,
            (string) $stderr,
        ));
    }
} finally {
    if (is_resource($lockHandle)) {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    if (is_dir($testRoot)) {
        Toolbox::deleteDir($testRoot);
    }
}

echo "Concurrent fingerprint publication test passed.\n";
