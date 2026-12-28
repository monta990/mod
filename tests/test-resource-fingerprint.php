<?php

declare(strict_types=1);

use GlpiPlugin\Mod\BrandManager;
use GlpiPlugin\Mod\ConfigurationStorage;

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
define('PLUGIN_MOD_VERSION', '12.1.0');

require __DIR__ . '/fixtures/UploadedFile.php';
require_once __DIR__ . '/fixtures/GlpiTestEnvironment.php';

plugin_mod_install();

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
    $firstManifest = ConfigurationStorage::loadResourceManifest();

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
    BrandManager::getConfiguration();
    $externalTitle = 'External concurrent title';
    Config::setConfigurationValues('mod', [
        'title' => $externalTitle,
        'login' => '0',
        'theme_logos' => '0',
        'show_logos' => '1',
        'favicon' => '0',
    ]);
    $manager->saveConfiguration(['favicon' => '1']);
    if (BrandManager::getCurrentTitle() !== $externalTitle) {
        throw new RuntimeException('A partial settings save overwrote a newer title from disk.');
    }

    // An upload save must bypass the warmed request cache after taking LOCK_EX.
    $manifestBeforeSave = ConfigurationStorage::loadResourceManifest();
    $additionalLogoBytes = $makePng('concurrent SQL manifest entry', 100, 55);
    $additionalHash = hash('sha256', $additionalLogoBytes);
    $additionalFilename = 'sample-logo-horizontal.' . $additionalHash . '.png';
    $additionalPath = $uploadDir . '/' . $additionalFilename;
    file_put_contents($additionalPath, $additionalLogoBytes);
    clearstatcache(true, $additionalPath);
    $additionalSize = filesize($additionalPath);
    $additionalMtime = filemtime($additionalPath);
    if (!is_int($additionalSize) || !is_int($additionalMtime)) {
        throw new RuntimeException('Unable to inspect the concurrent manifest fixture.');
    }
    $freshManifest = $manifestBeforeSave;
    $freshManifest['logo_m'] = [
        'sha256' => $additionalHash,
        'size' => $additionalSize,
        'mtime' => $additionalMtime,
        'file' => $additionalFilename,
    ];
    ConfigurationStorage::saveResourceManifest($freshManifest);
    $thirdInput = $testRoot . '/third-upload.png';
    $thirdImage = $makePng('third logo_s replacement');
    file_put_contents($thirdInput, $thirdImage);
    $manager->saveConfiguration(
        ['favicon' => '1'],
        ['logo_s' => new Symfony\Component\HttpFoundation\File\UploadedFile($thirdInput, 'third.png')],
    );
    $afterFreshSave = ConfigurationStorage::loadResourceManifest();
    if (($afterFreshSave['logo_m']['sha256'] ?? null) !== $additionalHash) {
        throw new RuntimeException('An upload save reused a stale cached manifest and dropped a concurrent SQL selector.');
    }

    // The SQL manifest is loaded only once for different resource keys in a request.
    global $DB;
    $manifestCacheReset = new ReflectionMethod(BrandManager::class, 'resetCache');
    $manifestCacheReset->invoke(null);
    $manifestLoadsBefore = $DB->resourceManifestSelectCount;
    foreach (['logo_s', 'logo_m', 'logo_l', 'favicon', 'background'] as $resourceName) {
        BrandManager::getResourceSnapshot($resourceName);
    }
    $manifestLoadsAfter = $DB->resourceManifestSelectCount;
    if ($manifestLoadsAfter - $manifestLoadsBefore !== 1) {
        throw new RuntimeException(sprintf(
            'Different resources triggered %d SQL manifest reads instead of one.',
            $manifestLoadsAfter - $manifestLoadsBefore,
        ));
    }

    // Resource metadata is stored in SQL and must be available across workers.
    $storedRows = ConfigurationStorage::loadResourceManifest();
    if (
        ($storedRows['logo_s']['sha256'] ?? null) !== hash('sha256', $thirdImage)
        || ($storedRows['logo_m']['sha256'] ?? null) !== $additionalHash
    ) {
        throw new RuntimeException('The latest resource selector or the concurrent SQL selector was not preserved.');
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
    $secondManifest = ConfigurationStorage::loadResourceManifest();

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

    // The superseded immutable file remains readable during the cache grace period.
    if (!is_file($firstLogoPath) || @hash_file('sha256', $firstLogoPath) !== $firstExpectedHash) {
        throw new RuntimeException('A replaced immutable asset was removed before its retention period elapsed.');
    }

    // The cleanup routine deletes only old, unreferenced content-addressed assets.
    $cleanup = new ReflectionMethod(BrandManager::class, 'cleanupOrphanedUploadsLocked');
    // Even an aged file still referenced by SQL must never be collected.
    if (!touch($secondLogoPath, time() - (373 * 24 * 60 * 60))) {
        throw new RuntimeException('Unable to age the selected upload cleanup fixture.');
    }
    $oldOrphanBytes = $makePng('expired orphan');
    $oldOrphanHash = hash('sha256', $oldOrphanBytes);
    $oldOrphanFilename = 'sample-logo-mark.' . $oldOrphanHash . '.png';
    $oldOrphanPath = $uploadDir . '/' . $oldOrphanFilename;
    file_put_contents($oldOrphanPath, $oldOrphanBytes);
    touch($oldOrphanPath, time() - (373 * 24 * 60 * 60));
    $youngOrphanBytes = $makePng('recent orphan');
    $youngOrphanHash = hash('sha256', $youngOrphanBytes);
    $youngOrphanPath = $uploadDir . '/sample-logo-mark.' . $youngOrphanHash . '.png';
    file_put_contents($youngOrphanPath, $youngOrphanBytes);
    $unrelatedPath = $uploadDir . '/customer-extra.bin';
    file_put_contents($unrelatedPath, 'unrelated data');
    $acquireLock = new ReflectionMethod(BrandManager::class, 'acquireResourceFingerprintLock');
    $releaseLock = new ReflectionMethod(BrandManager::class, 'releaseResourceFingerprintLock');
    $cleanupLock = $acquireLock->invoke(null, LOCK_EX);
    try {
        $removed = $cleanup->invoke(null, time());
    } finally {
        $releaseLock->invoke(null, $cleanupLock);
    }
    if (
        $removed < 1
        || is_file($oldOrphanPath)
        || !is_file($youngOrphanPath)
        || !is_file($secondLogoPath)
        || !is_file($unrelatedPath)
    ) {
        throw new RuntimeException('Automatic upload cleanup did not respect the age, selector and filename safeguards.');
    }

    // Old JSON selectors and unversioned upload filenames are not read or activated.
    $legacyImage = $makePng('legacy', 100, 55);
    $legacyPath = $uploadDir . '/sample-logo-horizontal.png';
    if (file_put_contents($legacyPath, $legacyImage) === false) {
        throw new RuntimeException('Unable to create an unselected legacy upload fixture.');
    }
    $legacyHash = hash('sha256', $legacyImage);
    file_put_contents($manifestPath, json_encode([
        'logo_m' => [
            'sha256' => $legacyHash,
            'size' => strlen($legacyImage),
            'mtime' => (int) filemtime($legacyPath),
            'file' => basename($legacyPath),
        ],
    ], JSON_THROW_ON_ERROR));

    $resetCache = new ReflectionMethod(BrandManager::class, 'resetCache');
    $resetCache->invoke(null);
    $bundledDefault = BrandManager::getResourceDir() . '/sample-logo-horizontal.png';
    $snapshot = BrandManager::getResourceSnapshot('logo_m');
    if (!is_array($snapshot) || ($snapshot['file'] ?? null) !== $bundledDefault) {
        throw new RuntimeException('The runtime selected a legacy JSON entry or an unversioned upload.');
    }

    $selectedBytes = $makePng('SQL-selected', 100, 55);
    $selectedHash = hash('sha256', $selectedBytes);
    $selectedFilename = 'sample-logo-horizontal.' . $selectedHash . '.png';
    $selectedPath = $uploadDir . '/' . $selectedFilename;
    if (file_put_contents($selectedPath, $selectedBytes) === false) {
        throw new RuntimeException('Unable to create the SQL-selected image fixture.');
    }
    clearstatcache(true, $selectedPath);
    $selectedSize = filesize($selectedPath);
    $selectedMtime = filemtime($selectedPath);
    if (!is_int($selectedSize) || !is_int($selectedMtime)) {
        throw new RuntimeException('Unable to inspect SQL-selected image metadata.');
    }
    ConfigurationStorage::saveResourceManifest([
        'logo_m' => [
            'sha256' => $selectedHash,
            'size' => $selectedSize,
            'mtime' => $selectedMtime,
            'file' => $selectedFilename,
        ],
    ]);

    $readOnlyMethod = new ReflectionMethod(BrandManager::class, 'getReadOnlyResourceSnapshot');
    $readOnly = $readOnlyMethod->invoke(null, 'logo_m');
    if (!is_array($readOnly) || ($readOnly['file'] ?? null) !== $selectedPath) {
        throw new RuntimeException('The read-only selector path did not use SQL metadata.');
    }

    if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
        if (is_file($lockPath) && !unlink($lockPath)) {
            throw new RuntimeException('Unable to remove the resource lock fixture.');
        }
        $dataDir = dirname($manifestPath);
        if (!chmod($dataDir, 0555)) {
            throw new RuntimeException('Unable to make the test data directory read-only.');
        }
        try {
            $resetCache->invoke(null);
            $noLock = BrandManager::getResourceSnapshot('logo_m');
            if (!is_array($noLock) || ($noLock['file'] ?? null) !== $selectedPath || is_file($lockPath)) {
                throw new RuntimeException('The no-lock fallback did not honor the active SQL selector.');
            }
        } finally {
            chmod($dataDir, 0755);
        }
    }

    $resetCache->invoke(null);
    if (BrandManager::getResourceFingerprint('logo_m') !== $selectedHash) {
        throw new RuntimeException('The active SQL selector was not returned after lock recovery.');
    }
} finally {
    if (is_dir($testRoot)) {
        Toolbox::deleteDir($testRoot);
    }
}

echo "Persisted resource fingerprint tests passed.\n";
