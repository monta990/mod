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

$testRoot = sys_get_temp_dir() . '/mod-fingerprint-' . bin2hex(random_bytes(6));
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

$makePng = static function (string $marker, int $width = 40, int $height = 40) use ($makeChunk): string {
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

try {
    global $CFG_GLPI;
    $CFG_GLPI = [];

    $firstImage = $makePng('A');
    $secondImage = $makePng('B');
    if (strlen($firstImage) !== strlen($secondImage)) {
        throw new RuntimeException('Fingerprint fixtures must have identical file sizes.');
    }

    $sameTimestamp = 1700000000;
    $firstInput = $testRoot . '/first-upload.png';
    if (file_put_contents($firstInput, $firstImage) === false || !touch($firstInput, $sameTimestamp)) {
        throw new RuntimeException('Unable to create the first image upload.');
    }

    $manager = new BrandManager();
    $manager->saveConfiguration(
        ['show_logos' => '1'],
        ['logo_s' => new Symfony\Component\HttpFoundation\File\UploadedFile($firstInput, 'first.png')],
    );

    $firstLogoPath = BrandManager::getCurrentResourceFile('logo_s');
    if (!is_string($firstLogoPath)) {
        throw new RuntimeException('The first uploaded logo was not selected.');
    }
    clearstatcache(true, $firstLogoPath);
    $firstSize = filesize($firstLogoPath);
    $firstMtime = filemtime($firstLogoPath);
    $firstExpectedHash = hash('sha256', $firstImage);
    $firstFingerprint = BrandManager::getResourceFingerprint('logo_s');
    $firstManifest = json_decode((string) file_get_contents($manifestPath), true);

    if (
        $firstFingerprint !== $firstExpectedHash
        || !is_array($firstManifest)
        || ($firstManifest['logo_s']['sha256'] ?? null) !== $firstExpectedHash
        || ($firstManifest['logo_s']['size'] ?? null) !== $firstSize
        || ($firstManifest['logo_s']['mtime'] ?? null) !== $firstMtime
    ) {
        throw new RuntimeException('The first upload did not persist and use its SHA-256 fingerprint.');
    }

    // A process-local settings cache must not overwrite a newer configuration
    // committed by another PHP worker before this partial save.
    $settingsPath = dirname($manifestPath) . '/settings.ini';
    BrandManager::getConfiguration();
    $externalTitle = 'External concurrent title';
    $externalSettings = "title=\"" . $externalTitle . "\"\n"
        . "login=\"0\"\n"
        . "theme_logos=\"0\"\n"
        . "show_logos=\"1\"\n"
        . "favicon=\"0\"\n";
    if (file_put_contents($settingsPath, $externalSettings) === false) {
        throw new RuntimeException('Unable to simulate a concurrent settings update.');
    }
    $manager->saveConfiguration(['favicon' => '1']);
    if (BrandManager::getCurrentTitle() !== $externalTitle) {
        throw new RuntimeException('A partial settings save overwrote a newer title from disk.');
    }

    // Published metadata must remain readable by the web-server account even
    // when the CLI process that created it runs as a different privileged user.
    clearstatcache(true, $manifestPath);
    $manifestPermissions = fileperms($manifestPath);
    if (!is_int($manifestPermissions) || (($manifestPermissions & 0777) !== 0644)) {
        throw new RuntimeException('The resource fingerprint manifest is not group/world-readable.');
    }

    // A lock file pre-created as root may be unwritable by the web user.
    // flock(LOCK_SH) is valid on a read-only descriptor on supported platforms.
    $lockPath = dirname($manifestPath) . '/resource-fingerprints.lock';
    $lockHandle = fopen($lockPath, 'c');
    if ($lockHandle === false) {
        throw new RuntimeException('Unable to prepare the fingerprint lock regression fixture.');
    }
    fclose($lockHandle);
    if (!chmod($lockPath, 0444)) {
        throw new RuntimeException('Unable to make the fingerprint lock fixture read-only.');
    }

    $lockMethod = new ReflectionMethod(BrandManager::class, 'acquireResourceFingerprintLock');
    $lock = $lockMethod->invoke(null, LOCK_SH);
    if (!is_resource($lock)) {
        throw new RuntimeException('The read-only fingerprint lock could not be acquired.');
    }
    $releaseMethod = new ReflectionMethod(BrandManager::class, 'releaseResourceFingerprintLock');
    $releaseMethod->invoke(null, $lock);

    if (!chmod($lockPath, 0644)) {
        throw new RuntimeException('Unable to restore fingerprint lock fixture permissions.');
    }

    // The second image has different content, but exactly the same file size
    // and timestamp. The normal saveConfiguration() flow must still rotate
    // the persisted fingerprint because it hashes the staged upload itself.
    $secondInput = $testRoot . '/second-upload.png';
    if (file_put_contents($secondInput, $secondImage) === false || !touch($secondInput, $sameTimestamp)) {
        throw new RuntimeException('Unable to create the replacement image upload.');
    }

    $manager->saveConfiguration(
        ['show_logos' => '1'],
        ['logo_s' => new Symfony\Component\HttpFoundation\File\UploadedFile($secondInput, 'second.png')],
    );

    $secondLogoPath = BrandManager::getCurrentResourceFile('logo_s');
    if (!is_string($secondLogoPath)) {
        throw new RuntimeException('The replacement uploaded logo was not selected.');
    }
    clearstatcache(true, $secondLogoPath);
    $secondSize = filesize($secondLogoPath);
    $secondMtime = filemtime($secondLogoPath);
    $secondExpectedHash = hash('sha256', $secondImage);
    $secondFingerprint = BrandManager::getResourceFingerprint('logo_s');
    $secondManifest = json_decode((string) file_get_contents($manifestPath), true);

    if (
        $firstSize !== $secondSize
        || $firstMtime !== $secondMtime
        || $firstFingerprint === $secondFingerprint
        || $secondFingerprint !== $secondExpectedHash
        || $firstLogoPath === $secondLogoPath
        || !is_file($firstLogoPath)
        || @hash_file('sha256', $firstLogoPath) !== $firstExpectedHash
        || !is_array($secondManifest)
        || ($secondManifest['logo_s']['sha256'] ?? null) !== $secondExpectedHash
    ) {
        throw new RuntimeException('Same-size, same-mtime uploads did not update the persisted fingerprint.');
    }

    // Existing uploads from older plugin versions have no metadata yet.
    // They are fingerprinted once and migrated into the manifest on demand.
    $legacyImage = $makePng('legacy', 100, 55);
    $legacyPath = $uploadDir . '/sample-logo-horizontal.png';
    if (file_put_contents($legacyPath, $legacyImage) === false) {
        throw new RuntimeException('Unable to create a legacy upload fixture.');
    }

    $legacyExpectedHash = hash('sha256', $legacyImage);
    $legacyVersionedFilename = 'sample-logo-horizontal.' . $legacyExpectedHash . '.png';
    $legacyVersionedPath = $uploadDir . '/' . $legacyVersionedFilename;

    // Read-only operation must continue serving the intact legacy image without
    // creating a versioned copy or changing the manifest.
    $readOnlyMethod = new ReflectionMethod(BrandManager::class, 'getReadOnlyResourceSnapshot');
    $readOnlySnapshot = $readOnlyMethod->invoke(null, 'logo_m');
    if (
        !is_array($readOnlySnapshot)
        || ($readOnlySnapshot['file'] ?? null) !== $legacyPath
        || ($readOnlySnapshot['fingerprint'] ?? null) !== $legacyExpectedHash
        || is_file($legacyVersionedPath)
    ) {
        throw new RuntimeException('Read-only asset resolution did not serve the legacy upload without migration.');
    }

    // A migration interrupted by a failed copy may leave a partial deterministic
    // destination from older plugin code. The next migration must replace it.
    if (file_put_contents($legacyVersionedPath, 'partial-copy') === false) {
        throw new RuntimeException('Unable to create the interrupted migration fixture.');
    }

    // Exercise the actual no-lock fallback when the data directory is not writable.
    // Root bypasses POSIX mode bits, so the integration check is limited to non-root CI.
    if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
        if (is_file($lockPath) && !unlink($lockPath)) {
            throw new RuntimeException('Unable to remove the lock fixture.');
        }

        $dataDirectory = dirname($manifestPath);
        if (!chmod($dataDirectory, 0555)) {
            throw new RuntimeException('Unable to make the plugin data directory read-only.');
        }

        try {
            $resetCache = new ReflectionMethod(BrandManager::class, 'resetCache');
            $resetCache->invoke(null);
            $fallbackSnapshot = BrandManager::getResourceSnapshot('logo_m');
            if (
                !is_array($fallbackSnapshot)
                || ($fallbackSnapshot['file'] ?? null) !== $legacyPath
                || ($fallbackSnapshot['fingerprint'] ?? null) !== $legacyExpectedHash
                || is_file($lockPath)
            ) {
                throw new RuntimeException('Assets were unavailable when the lock file could not be created.');
            }
        } finally {
            chmod($dataDirectory, 0755);
        }
    }

    $resetCache = new ReflectionMethod(BrandManager::class, 'resetCache');
    $resetCache->invoke(null);

    $legacyFingerprint = BrandManager::getResourceFingerprint('logo_m');
    $migratedPath = BrandManager::getCurrentResourceFile('logo_m');
    $migratedManifest = json_decode((string) file_get_contents($manifestPath), true);

    if (
        $legacyFingerprint !== $legacyExpectedHash
        || !is_array($migratedManifest)
        || ($migratedManifest['logo_m']['sha256'] ?? null) !== $legacyExpectedHash
        || !is_string($migratedPath)
        || ($migratedManifest['logo_m']['file'] ?? null) !== basename($migratedPath)
        || $migratedPath === $legacyPath
        || @hash_file('sha256', $legacyVersionedPath) !== $legacyExpectedHash
    ) {
        throw new RuntimeException('A legacy upload was not lazily migrated into the fingerprint manifest.');
    }

    $leftoverMigrationFiles = glob($uploadDir . '/.resource-migration-*') ?: [];
    if ($leftoverMigrationFiles !== []) {
        throw new RuntimeException('A legacy migration left temporary files behind.');
    }

    // tempnam through a symlink must resolve to the canonical upload directory.
    if (function_exists('symlink')) {
        $canonical = $testRoot . '/canonical-uploads';
        $alias = $testRoot . '/uploads-alias';
        if (mkdir($canonical, 0755) && @symlink($canonical, $alias)) {
            $temporary = tempnam($alias, '.resource-migration-');
            if ($temporary === false || realpath(dirname($temporary)) !== realpath($canonical)) {
                throw new RuntimeException('Symlinked upload path was not canonicalized.');
            }
            @unlink($temporary);
            @unlink($alias);
            @rmdir($canonical);
        }
    }
} finally {
    if (is_dir($testRoot)) {
        Toolbox::deleteDir($testRoot);
    }
}

echo "Persisted resource fingerprint tests passed.\n";
