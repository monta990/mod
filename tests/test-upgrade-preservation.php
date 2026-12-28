<?php

declare(strict_types=1);

use GlpiPlugin\Mod\BrandManager;
use GlpiPlugin\Mod\ConfigurationStorage;

$testRoot = sys_get_temp_dir() . '/mod-clean-upgrade-' . bin2hex(random_bytes(6));
if (!mkdir($testRoot, 0750, true)) {
    throw new RuntimeException('Unable to create the upgrade test directory.');
}

define('GLPI_ROOT', true);
define('GLPI_PLUGIN_DOC_DIR', $testRoot);
require_once __DIR__ . '/fixtures/GlpiTestEnvironment.php';
require_once __DIR__ . '/fixtures/LegacySettingsUnlinkFailure.php';

// Seed an actual SQL selector before the first install hook clears the
// 12.1.0 catalog. The test adapter intentionally starts with an empty schema.
global $DB;
if (!$DB->tableExists(ConfigurationStorage::RESOURCE_TABLE)) {
    $created = $DB->doQuery(
        'CREATE TABLE `glpi_plugin_mod_resources` (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            resource VARCHAR(32) NOT NULL,
            filename VARCHAR(255) NOT NULL,
            sha256 CHAR(64) NOT NULL,
            filesize BIGINT UNSIGNED NOT NULL DEFAULT 0,
            mtime BIGINT UNSIGNED NOT NULL DEFAULT 0,
            date_mod TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_resource (resource),
            KEY idx_sha256 (sha256)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC',
    );
    if (!$created || !$DB->tableExists(ConfigurationStorage::RESOURCE_TABLE)) {
        throw new RuntimeException('Unable to prepare the SQL resource table for the clean-start upgrade test.');
    }
}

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
        . $makeChunk('tEXt', "Upgrade fixture\0" . $marker)
        . $makeChunk('IEND', '');
};

$uploads = $testRoot . '/mod/uploads';
if (!mkdir($uploads, 0750, true)) {
    throw new RuntimeException('Unable to create the test upload directory.');
}

$settingsPath = $testRoot . '/mod/settings.ini';
file_put_contents($settingsPath, "title=\"Old title\"\nlogin=\"1\"\n");
$legacyManifest = [
    'logo_m' => [
        'sha256' => hash('sha256', 'old selector'),
        'size' => strlen('old selector'),
        'mtime' => 1,
        'file' => 'sample-logo-horizontal.png',
    ],
];
$legacyBytes = json_encode($legacyManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
$jsonPaths = [
    $testRoot . '/mod/resource-fingerprints.json',
    $testRoot . '/mod/resource-fingerprints.json.backup',
    $testRoot . '/mod/resource-fingerprints.json.previous',
];
foreach ($jsonPaths as $path) {
    file_put_contents($path, $legacyBytes);
}

$oldUploads = [
    'logo-GLPI-100.png',
    'logo-G-100.png',
    'favicon.ico',
    'sample-logo-horizontal.png',
    'customer-extra.bin',
];
$oldUploadContents = [];
foreach ($oldUploads as $filename) {
    $bytes = 'retained:' . $filename;
    if (file_put_contents($uploads . '/' . $filename, $bytes) !== strlen($bytes)) {
        throw new RuntimeException('Unable to create an old upload fixture: ' . $filename);
    }
    $oldUploadContents[$filename] = $bytes;
}

// A staging directory is not an image and must never be traversed or removed.
$stagingPath = $uploads . '/.staging-upgrade-fixture';
if (!mkdir($stagingPath, 0700) || file_put_contents($stagingPath . '/pending-upload.tmp', 'keep') !== 4) {
    throw new RuntimeException('Unable to create the unrelated staging-directory fixture.');
}

$seedBytes = $makePng('pre-reset SQL selector', 100, 55);
$seedHash = hash('sha256', $seedBytes);
$seedFilename = 'sample-logo-horizontal.' . $seedHash . '.png';
$seedPath = $uploads . '/' . $seedFilename;
if (file_put_contents($seedPath, $seedBytes) !== strlen($seedBytes)) {
    throw new RuntimeException('Unable to create the pre-reset SQL selector upload.');
}
clearstatcache(true, $seedPath);
$seedSize = filesize($seedPath);
$seedMtime = filemtime($seedPath);
if (!is_int($seedSize) || !is_int($seedMtime)) {
    throw new RuntimeException('Unable to inspect the pre-reset SQL selector upload.');
}
ConfigurationStorage::saveResourceManifest([
    'logo_m' => [
        'sha256' => $seedHash,
        'size' => $seedSize,
        'mtime' => $seedMtime,
        'file' => $seedFilename,
    ],
]);
if ((ConfigurationStorage::loadResourceManifest()['logo_m']['sha256'] ?? null) !== $seedHash) {
    throw new RuntimeException('The test did not seed an existing SQL resource selector before the reset.');
}
Config::setConfigurationValues('mod', [
    'title' => 'Previous SQL title',
    'login' => '1',
    'theme_logos' => '1',
    'show_logos' => '1',
    'favicon' => '1',
    ConfigurationStorage::SETTINGS_RESET_VERSION_KEY => '12.1.0-clean-start',
    'retired_uploads' => json_encode([$seedFilename => time() - 100]),
]);

if (!plugin_mod_install()) {
    throw new RuntimeException('The GLPI install/update hook failed.');
}
if (
    !is_file($settingsPath)
    || file_get_contents($settingsPath) !== "title=\"Old title\"\nlogin=\"1\"\n"
) {
    throw new RuntimeException('A simulated settings.ini deletion failure should leave the inert file untouched.');
}
foreach ($jsonPaths as $path) {
    if (is_file($path)) {
        throw new RuntimeException('An obsolete JSON selector manifest was not retired.');
    }
}
if (
    ConfigurationStorage::load() !== ConfigurationStorage::DEFAULT_SETTINGS
    || ConfigurationStorage::loadResourceManifest() !== []
    || Config::getConfigurationValue('mod', ConfigurationStorage::SETTINGS_RESET_VERSION_KEY) !== '12.1.0-clean-start-uploads'
    || Config::getConfigurationValue('mod', 'retired_uploads') !== null
) {
    throw new RuntimeException('The revised clean-start reset did not replace the old marker, reset selectors and remove legacy upload metadata.');
}

if (is_file($seedPath)) {
    throw new RuntimeException('The first 12.1.0 clean start did not remove the managed content-addressed image.');
}
if (
    !is_file($stagingPath . '/pending-upload.tmp')
    || file_get_contents($stagingPath . '/pending-upload.tmp') !== 'keep'
) {
    throw new RuntimeException('The clean-start image cleanup modified a staging directory.');
}

$selectedLogo = BrandManager::getCurrentResourceFile('logo_m');
$bundledLogo = BrandManager::getResourceDir() . '/sample-logo-horizontal.png';
if ($selectedLogo !== $bundledLogo) {
    throw new RuntimeException('A retained custom upload or JSON selector was active after the reset.');
}
foreach ($oldUploadContents as $filename => $expectedBytes) {
    $path = $uploads . '/' . $filename;
    if ($filename === 'customer-extra.bin') {
        if (!is_file($path) || file_get_contents($path) !== $expectedBytes) {
            throw new RuntimeException('The clean-start cleanup modified an unrelated file.');
        }
    } elseif (is_file($path)) {
        throw new RuntimeException('A plugin-managed legacy upload survived the 12.1.0 clean start: ' . $filename);
    }
}

// Re-activation does not reset current preferences or selectors.
$newTitle = 'Administrator SQL title';
Config::setConfigurationValues('mod', ['title' => $newTitle]);
$bundledLogo = BrandManager::getResourceDir() . '/sample-logo-horizontal.png';
$selectedBytes = file_get_contents($bundledLogo);
$imageInfo = is_string($selectedBytes) ? getimagesizefromstring($selectedBytes) : false;
if (
    !is_string($selectedBytes)
    || !is_array($imageInfo)
    || ($imageInfo[0] ?? 0) < 100
    || ($imageInfo[1] ?? 0) < 55
    || ($imageInfo[2] ?? null) !== IMAGETYPE_PNG
) {
    throw new RuntimeException('The generated logo_m fixture must be a valid PNG of at least 100x55 pixels.');
}

$selectedHash = hash('sha256', $selectedBytes);
$selectedFilename = 'sample-logo-horizontal.' . $selectedHash . '.png';
$selectedPath = $uploads . '/' . $selectedFilename;
if (file_put_contents($selectedPath, $selectedBytes) !== strlen($selectedBytes)) {
    throw new RuntimeException('Unable to write the selected logo_m upload fixture.');
}
clearstatcache(true, $selectedPath);
$selectedSize = filesize($selectedPath);
$selectedMtime = filemtime($selectedPath);
if (!is_int($selectedSize) || !is_int($selectedMtime)) {
    throw new RuntimeException('Unable to inspect the selected logo_m upload fixture.');
}
$newManifest = [
    'logo_m' => [
        'sha256' => $selectedHash,
        'size' => $selectedSize,
        'mtime' => $selectedMtime,
        'file' => $selectedFilename,
    ],
];
ConfigurationStorage::saveResourceManifest($newManifest);

$newUnselectedLogoBytes = $makePng('newer administrator upload', 40, 40);
$unselectedLogoInfo = getimagesizefromstring($newUnselectedLogoBytes);
if (
    !is_array($unselectedLogoInfo)
    || ($unselectedLogoInfo[0] ?? 0) < 40
    || ($unselectedLogoInfo[1] ?? 0) < 40
    || ($unselectedLogoInfo[2] ?? null) !== IMAGETYPE_PNG
) {
    throw new RuntimeException('The unselected logo_s fixture must be a valid PNG of at least 40x40 pixels.');
}
$newUnselectedLogoPath = $uploads . '/sample-logo-mark.png';
if (file_put_contents($newUnselectedLogoPath, $newUnselectedLogoBytes) !== strlen($newUnselectedLogoBytes)) {
    throw new RuntimeException('Unable to create the unselected logo_s upload fixture.');
}
file_put_contents($jsonPaths[0], $legacyBytes);

if (!plugin_mod_install()) {
    throw new RuntimeException('The second install hook failed.');
}
$resolvedSelectedLogo = BrandManager::getCurrentResourceFile('logo_m');
if (
    ConfigurationStorage::load()['title'] !== $newTitle
    || ConfigurationStorage::loadResourceManifest() !== $newManifest
    || is_file($jsonPaths[0])
    || $resolvedSelectedLogo !== $selectedPath
    || file_get_contents($selectedPath) !== $selectedBytes
    || BrandManager::getCurrentResourceFile('logo_s') !== BrandManager::getResourceDir() . '/sample-logo-mark.png'
    || !is_file($newUnselectedLogoPath)
    || file_get_contents($newUnselectedLogoPath) !== $newUnselectedLogoBytes
) {
    throw new RuntimeException('Reactivation did not preserve and resolve the selected SQL logo, unselected upload bytes, and current settings.');
}

foreach ($oldUploadContents as $filename => $expectedBytes) {
    $path = $uploads . '/' . $filename;
    if ($filename === 'customer-extra.bin') {
        if (!is_file($path) || file_get_contents($path) !== $expectedBytes) {
            throw new RuntimeException('Reactivation modified an unrelated upload.');
        }
    } elseif (is_file($path)) {
        throw new RuntimeException('A deleted legacy upload unexpectedly reappeared after reactivation: ' . $filename);
    }
}
if (!is_file($stagingPath . '/pending-upload.tmp')) {
    throw new RuntimeException('Reactivation removed an unrelated staging directory.');
}

Toolbox::deleteDir($testRoot);
echo "Upgrade test passed: managed uploads are removed once, unrelated files are preserved, and reactivation is idempotent.\n";
