<?php

declare(strict_types=1);

use GlpiPlugin\Mod\ConfigurationStorage;

$testRoot = sys_get_temp_dir() . '/mod-sql-storage-' . bin2hex(random_bytes(6));
define('GLPI_ROOT', true);
define('GLPI_PLUGIN_DOC_DIR', $testRoot);
define('PLUGIN_MOD_VERSION', '12.1.0');
if (!mkdir($testRoot . '/mod', 0750, true)) {
    throw new RuntimeException('Unable to create SQL storage fixture directory.');
}

$legacyIni = $testRoot . '/mod/settings.ini';
file_put_contents($legacyIni, "title=\"Legacy title\"\nlogin=\"1\"\ntheme_logos=\"1\"\nshow_logos=\"1\"\nfavicon=\"1\"\n");
$legacyJson = $testRoot . '/mod/resource-fingerprints.json';
file_put_contents($legacyJson, json_encode([
    'logo_s' => [
        'sha256' => hash('sha256', 'legacy JSON selector'),
        'size' => strlen('legacy JSON selector'),
        'mtime' => 2,
        'file' => 'sample-logo-mark.png',
    ],
], JSON_THROW_ON_ERROR));

require_once __DIR__ . '/fixtures/GlpiTestEnvironment.php';

Config::setConfigurationValues('mod', [
    'title' => 'Previous SQL title',
    'login' => '1',
    'theme_logos' => '1',
    'show_logos' => '1',
    'favicon' => '1',
    'settings_migrated' => '1',
    'resource_manifest_migrated' => '1',
]);
if (!plugin_mod_install()) {
    throw new RuntimeException('The GLPI install hook did not initialize SQL storage.');
}

$settings = Config::getConfigurationValues('mod', [
    'title',
    'login',
    'theme_logos',
    'show_logos',
    'favicon',
    ConfigurationStorage::SETTINGS_RESET_VERSION_KEY,
    'settings_migrated',
    'resource_manifest_migrated',
]);
if (
    ($settings['title'] ?? null) !== ConfigurationStorage::DEFAULT_SETTINGS['title']
    || ($settings['login'] ?? null) !== '0'
    || ($settings['theme_logos'] ?? null) !== '0'
    || ($settings['show_logos'] ?? null) !== '0'
    || ($settings['favicon'] ?? null) !== '0'
    || ($settings[ConfigurationStorage::SETTINGS_RESET_VERSION_KEY] ?? null) !== ConfigurationStorage::SETTINGS_RESET_VERSION
    || array_key_exists('settings_migrated', $settings)
    || array_key_exists('resource_manifest_migrated', $settings)
    || is_file($legacyIni)
    || is_file($legacyJson)
    || ConfigurationStorage::loadResourceManifest() !== []
) {
    throw new RuntimeException('The initial 12.1.0 install did not reset preferences and selectors to defaults.');
}

// A settings save that fails after earlier keys changed must roll back every key.
$beforeFailure = ConfigurationStorage::load();
Config::$failOnSetName = 'theme_logos';
$writeFailed = false;
try {
    ConfigurationStorage::save([
        'title' => 'Partially written title',
        'login' => '1',
        'theme_logos' => '1',
        'show_logos' => '1',
        'favicon' => '1',
    ]);
} catch (RuntimeException) {
    $writeFailed = true;
} finally {
    Config::$failOnSetName = null;
}
if (!$writeFailed || ConfigurationStorage::load() !== $beforeFailure) {
    throw new RuntimeException('A failed multi-setting save left partial SQL values behind.');
}

// Later activations must preserve administrator preferences and selector rows.
$newTitle = 'New administrator title';
Config::setConfigurationValues('mod', ['title' => $newTitle]);
$selectedBytes = 'new SQL-selected image';
$selectedHash = hash('sha256', $selectedBytes);
$selectedFilename = 'sample-logo-mark.' . $selectedHash . '.png';
ConfigurationStorage::saveResourceManifest([
    'logo_s' => [
        'sha256' => $selectedHash,
        'size' => strlen($selectedBytes),
        'mtime' => 1700000000,
        'file' => $selectedFilename,
    ],
]);
file_put_contents($legacyJson, json_encode([
    'logo_s' => [
        'sha256' => hash('sha256', 'stale JSON selector'),
        'size' => strlen('stale JSON selector'),
        'mtime' => 3,
        'file' => 'sample-logo-mark.png',
    ],
], JSON_THROW_ON_ERROR));
if (!plugin_mod_install()) {
    throw new RuntimeException('The repeated install hook failed.');
}
if (
    ConfigurationStorage::load()['title'] !== $newTitle
    || (ConfigurationStorage::loadResourceManifest()['logo_s']['sha256'] ?? null) !== $selectedHash
    || is_file($legacyJson)
) {
    throw new RuntimeException('Reactivation altered SQL settings or selectors, or retained obsolete JSON metadata.');
}

// An injected mid-reset failure must restore the previous settings, selector rows and marker.
$preResetSettings = [
    'title' => 'Before interrupted reset',
    'login' => '1',
    'theme_logos' => '1',
    'show_logos' => '1',
    'favicon' => '1',
];
Config::setConfigurationValues('mod', $preResetSettings);
$preResetBytes = 'selector retained after rollback';
$preResetHash = hash('sha256', $preResetBytes);
$preResetManifest = [
    'logo_m' => [
        'sha256' => $preResetHash,
        'size' => strlen($preResetBytes),
        'mtime' => 1700000002,
        'file' => 'rollback-fixture.' . $preResetHash . '.png',
    ],
];
ConfigurationStorage::saveResourceManifest($preResetManifest);
Config::deleteConfigurationValues('mod', [ConfigurationStorage::SETTINGS_RESET_VERSION_KEY]);

Config::$failOnSetName = 'theme_logos';
$resetFailed = false;
try {
    plugin_mod_install();
} catch (RuntimeException $exception) {
    $resetFailed = str_contains($exception->getMessage(), 'Injected Config write failure for theme_logos');
} finally {
    Config::$failOnSetName = null;
}
if (
    !$resetFailed
    || ConfigurationStorage::load() !== $preResetSettings
    || ConfigurationStorage::loadResourceManifest() !== $preResetManifest
    || Config::getConfigurationValue('mod', ConfigurationStorage::SETTINGS_RESET_VERSION_KEY) !== null
) {
    throw new RuntimeException('A failed one-time reset did not roll back settings, selectors and the reset marker together.');
}

// Retrying after the injected failure must complete the clean-start reset atomically.
if (!plugin_mod_install()) {
    throw new RuntimeException('The simulated interrupted reset retry failed.');
}
if (
    ConfigurationStorage::load() !== ConfigurationStorage::DEFAULT_SETTINGS
    || ConfigurationStorage::loadResourceManifest() !== []
    || Config::getConfigurationValue('mod', ConfigurationStorage::SETTINGS_RESET_VERSION_KEY)
        !== ConfigurationStorage::SETTINGS_RESET_VERSION
) {
    throw new RuntimeException('The one-time reset retry did not clear old SQL selector rows and set its marker.');
}

Toolbox::deleteDir($testRoot);
echo "SQL storage, transactional settings and clean-start reset tests passed.\n";
