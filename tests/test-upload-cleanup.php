<?php

declare(strict_types=1);

use GlpiPlugin\Mod\BrandManager;
use GlpiPlugin\Mod\ConfigurationStorage;
use GlpiPlugin\Mod\UploadCleanupTask;

$testRoot = sys_get_temp_dir() . '/mod-upload-cleanup-' . bin2hex(random_bytes(6));
if (!mkdir($testRoot, 0750, true)) {
    throw new RuntimeException('Unable to create the upload-cleanup test directory.');
}

define('GLPI_ROOT', true);
define('GLPI_PLUGIN_DOC_DIR', $testRoot);
require_once __DIR__ . '/fixtures/GlpiTestEnvironment.php';

try {
    if (!plugin_mod_install()) {
        throw new RuntimeException('The plugin install hook failed during upload-cleanup tests.');
    }

    $uploads = BrandManager::UPLOADS_DIR;
    if (!is_dir($uploads) && !mkdir($uploads, 0750, true) && !is_dir($uploads)) {
        throw new RuntimeException('Unable to create the upload-cleanup fixture directory.');
    }

    $makeChunk = static function (string $type, string $data): string {
        $payload = $type . $data;

        return pack('N', strlen($data))
            . $payload
            . pack('H*', hash('crc32b', $payload));
    };
    $makePng = static function (string $marker, int $width, int $height) use ($makeChunk): string {
        $header = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
        $scanlines = str_repeat("\0" . str_repeat("\0", $width * 3), $height);

        return "\x89PNG\r\n\x1a\n"
            . $makeChunk('IHDR', $header)
            . $makeChunk('IDAT', gzcompress($scanlines))
            . $makeChunk('tEXt', "Cleanup fixture\0" . $marker)
            . $makeChunk('IEND', '');
    };

    $now = time();
    $activeBytes = $makePng('active', 100, 55);
    $expiredBytes = $makePng('expired', 40, 40);
    $recentBytes = $makePng('recent', 220, 130);
    $legacyBytes = $makePng('legacy', 40, 40);

    $activeHash = hash('sha256', $activeBytes);
    $expiredHash = hash('sha256', $expiredBytes);
    $recentHash = hash('sha256', $recentBytes);
    $activeFilename = 'sample-logo-horizontal.' . $activeHash . '.png';
    $expiredFilename = 'sample-logo-mark.' . $expiredHash . '.png';
    $recentFilename = 'sample-logo-login.' . $recentHash . '.png';

    $fixtures = [
        $activeFilename => $activeBytes,
        $expiredFilename => $expiredBytes,
        $recentFilename => $recentBytes,
        'logo-GLPI-100.png' => $legacyBytes,
        'customer-extra.bin' => 'unrelated user file',
    ];
    foreach ($fixtures as $filename => $bytes) {
        if (file_put_contents($uploads . '/' . $filename, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Unable to create cleanup fixture: ' . $filename);
        }
    }

    clearstatcache(true, $uploads . '/' . $activeFilename);
    $activeSize = filesize($uploads . '/' . $activeFilename);
    $activeMtime = filemtime($uploads . '/' . $activeFilename);
    if (!is_int($activeSize) || !is_int($activeMtime)) {
        throw new RuntimeException('Unable to inspect the active cleanup fixture.');
    }
    // Prime a stale request-local manifest before an external SQL writer publishes the active selector.
    BrandManager::getResourceSnapshot('logo_m');
    ConfigurationStorage::saveResourceManifest([
        'logo_m' => [
            'sha256' => $activeHash,
            'size' => $activeSize,
            'mtime' => $activeMtime,
            'file' => $activeFilename,
        ],
    ]);

    $retiredAt = [
        $activeFilename => $now - BrandManager::UPLOAD_RETENTION_SECONDS - 100,
        $expiredFilename => $now - BrandManager::UPLOAD_RETENTION_SECONDS - 10,
        $recentFilename => $now - BrandManager::UPLOAD_RETENTION_SECONDS + 600,
    ];
    ConfigurationStorage::saveRetiredUploads($retiredAt);

    // Retirement timestamps, not filesystem mtimes, control the grace period.
    if (
        !touch($uploads . '/' . $activeFilename, $now - (800 * 86400))
        || !touch($uploads . '/' . $expiredFilename, $now)
        || !touch($uploads . '/' . $recentFilename, $now - (800 * 86400))
    ) {
        throw new RuntimeException('Unable to prepare upload cleanup mtime regression fixtures.');
    }

    $deleted = BrandManager::cleanupRetiredUploads($now);
    if (
        $deleted !== 1
        || is_file($uploads . '/' . $expiredFilename)
        || !is_file($uploads . '/' . $recentFilename)
        || !is_file($uploads . '/' . $activeFilename)
        || !is_file($uploads . '/logo-GLPI-100.png')
        || !is_file($uploads . '/customer-extra.bin')
    ) {
        throw new RuntimeException('Cleanup did not respect active selectors, retention age, and unrelated files.');
    }

    $queue = ConfigurationStorage::loadRetiredUploads();
    if (
        isset($queue[$activeFilename])
        || !isset($queue[$recentFilename])
        || ($queue['logo-GLPI-100.png'] ?? null) !== $now
        || isset($queue[$expiredFilename])
    ) {
        throw new RuntimeException('Cleanup did not maintain the retired-upload queue correctly.');
    }

    $later = $now + BrandManager::UPLOAD_RETENTION_SECONDS + 20;
    $deletedLater = BrandManager::cleanupRetiredUploads($later);
    if (
        $deletedLater !== 2
        || !is_file($uploads . '/' . $activeFilename)
        || is_file($uploads . '/' . $recentFilename)
        || is_file($uploads . '/logo-GLPI-100.png')
        || !is_file($uploads . '/customer-extra.bin')
        || ConfigurationStorage::loadRetiredUploads() !== []
    ) {
        throw new RuntimeException('The daily cleanup did not purge expired managed files while preserving active and unrelated files.');
    }

    // The normal GLPI request hook runs cleanup once, without a cron task.
    $opportunisticBytes = $makePng('opportunistic expired image', 40, 40);
    $opportunisticHash = hash('sha256', $opportunisticBytes);
    $opportunisticFilename = 'sample-logo-mark.' . $opportunisticHash . '.png';
    $opportunisticPath = $uploads . '/' . $opportunisticFilename;
    if (file_put_contents($opportunisticPath, $opportunisticBytes) !== strlen($opportunisticBytes)) {
        throw new RuntimeException('Unable to create an opportunistic cleanup fixture.');
    }
    ConfigurationStorage::saveRetiredUploads([
        $opportunisticFilename => time() - BrandManager::UPLOAD_RETENTION_SECONDS - 10,
    ]);

    BrandManager::maybeCleanupRetiredUploads();
    $cleanupMarker = BrandManager::FILES_DIR . '/uploads-cleanup.last-run';
    if (!is_file($cleanupMarker) || is_file($opportunisticPath)) {
        throw new RuntimeException('The first normal request did not run and mark the opportunistic cleanup.');
    }

    // Another request on the same day must not perform a second directory scan.
    $secondBytes = $makePng('second opportunistic expired image', 40, 40);
    $secondHash = hash('sha256', $secondBytes);
    $secondFilename = 'sample-logo-login.' . $secondHash . '.png';
    $secondPath = $uploads . '/' . $secondFilename;
    if (file_put_contents($secondPath, $secondBytes) !== strlen($secondBytes)) {
        throw new RuntimeException('Unable to create the second opportunistic cleanup fixture.');
    }
    $queue = ConfigurationStorage::loadRetiredUploads();
    $queue[$secondFilename] = time() - BrandManager::UPLOAD_RETENTION_SECONDS - 10;
    ConfigurationStorage::saveRetiredUploads($queue);

    $checkedProperty = new ReflectionProperty(BrandManager::class, 'uploadCleanupChecked');
    $checkedProperty->setValue(null, false);
    BrandManager::maybeCleanupRetiredUploads();
    if (!is_file($secondPath)) {
        throw new RuntimeException('The opportunistic cleanup ignored its 24-hour frequency limit.');
    }

    // Once the marker is older than 24 hours, the next normal request retries it.
    if (file_put_contents($cleanupMarker, (string) (time() - 86401)) === false) {
        throw new RuntimeException('Unable to age the opportunistic cleanup marker fixture.');
    }
    $checkedProperty->setValue(null, false);
    BrandManager::maybeCleanupRetiredUploads();
    if (is_file($secondPath)) {
        throw new RuntimeException('The opportunistic cleanup did not run after its 24-hour interval elapsed.');
    }

    if (!plugin_mod_uninstall()) {
        throw new RuntimeException('The plugin could not be uninstalled after retired-upload cleanup tests.');
    }
    if (
        Config::getConfigurationValue('mod', ConfigurationStorage::RETIRED_UPLOADS_KEY) !== null
        || is_dir(BrandManager::FILES_DIR)
    ) {
        throw new RuntimeException('Plugin uninstall left the retirement queue or persistent data behind.');
    }

    echo "Retired upload cleanup tests passed.\n";
} finally {
    if (is_dir($testRoot)) {
        Toolbox::deleteDir($testRoot);
    }
}
