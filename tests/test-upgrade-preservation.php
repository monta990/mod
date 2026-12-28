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
foreach ($oldUploads as $filename) {
    file_put_contents($uploads . '/' . $filename, 'retained:' . $filename);
}
Config::setConfigurationValues('mod', [
    'title' => 'Previous SQL title',
    'login' => '1',
    'theme_logos' => '1',
    'show_logos' => '1',
    'favicon' => '1',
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
) {
    throw new RuntimeException('The breaking update did not reset preferences and selectors to defaults.');
}

$selectedLogo = BrandManager::getCurrentResourceFile('logo_m');
$bundledLogo = BrandManager::getResourceDir() . '/sample-logo-horizontal.png';
if ($selectedLogo !== $bundledLogo) {
    throw new RuntimeException('A retained custom upload or JSON selector was active after the reset.');
}
foreach ($oldUploads as $filename) {
    if (!is_file($uploads . '/' . $filename)) {
        throw new RuntimeException('An old uploaded file was unexpectedly removed: ' . $filename);
    }
}
if (file_get_contents($uploads . '/customer-extra.bin') !== 'retained:customer-extra.bin') {
    throw new RuntimeException('An unrelated persistent file was changed.');
}

// Re-activation does not reset current preferences or selectors.
$newTitle = 'Administrator SQL title';
Config::setConfigurationValues('mod', ['title' => $newTitle]);
$selectedBytes = 'selected after the update';
$selectedHash = hash('sha256', $selectedBytes);
$selectedFilename = 'sample-logo-horizontal.' . $selectedHash . '.png';
file_put_contents($uploads . '/' . $selectedFilename, $selectedBytes);
$newManifest = [
    'logo_m' => [
        'sha256' => $selectedHash,
        'size' => strlen($selectedBytes),
        'mtime' => 1700000001,
        'file' => $selectedFilename,
    ],
];
ConfigurationStorage::saveResourceManifest($newManifest);
file_put_contents($uploads . '/sample-logo-mark.png', 'newer administrator upload');
file_put_contents($jsonPaths[0], $legacyBytes);

if (!plugin_mod_install()) {
    throw new RuntimeException('The second install hook failed.');
}
if (
    ConfigurationStorage::load()['title'] !== $newTitle
    || ConfigurationStorage::loadResourceManifest() !== $newManifest
    || is_file($jsonPaths[0])
    || BrandManager::getCurrentResourceFile('logo_s') !== BrandManager::getResourceDir() . '/sample-logo-mark.png'
) {
    throw new RuntimeException('Reactivation reset current SQL state or restored an old selector.');
}

Toolbox::deleteDir($testRoot);
echo "Upgrade test passed: fresh defaults, no JSON import and retained unselected uploads.\n";
