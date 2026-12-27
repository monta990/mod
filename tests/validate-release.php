<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$errors = [];

$read = static function (string $relative) use ($root): string {
    $path = $root . DIRECTORY_SEPARATOR . $relative;
    if (!is_file($path)) {
        throw new RuntimeException(sprintf('Required file not found: %s', $relative));
    }
    $content = file_get_contents($path);
    if (!is_string($content)) {
        throw new RuntimeException(sprintf('Unable to read file: %s', $relative));
    }
    return $content;
};

$expect = static function (bool $condition, string $message) use (&$errors): void {
    if (!$condition) {
        $errors[] = $message;
    }
};

$setup = $read('setup.php');
$xml = $read('mod.xml');
$workflow = $read('.github/workflows/ci.yml');
$securityWorkflow = $read('.github/workflows/security.yml');
$packageScript = $read('scripts/package.sh');
$releasePolicy = $read('RELEASE.md');
$brandManager = $read('src/BrandManager.php');
$hook = $read('hook.php');
$configurationStorage = $read('src/ConfigurationStorage.php');
$readme = $read('README.md');
$changelog = $read('CHANGELOG.md');

$versionMatch = [];
$version = preg_match('/<version>([^<]+)<\/version>/', $xml, $versionMatch) === 1
    ? trim($versionMatch[1])
    : '';
$validVersion = preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $version) === 1;
$versionPattern = preg_quote($version, '/');

$expect($validVersion, 'mod.xml must declare a numeric semantic plugin version.');
$expect(
    preg_match("/const PLUGIN_MOD_VERSION = '" . $versionPattern . "';/", $setup) === 1,
    'setup.php and mod.xml must declare the same numeric plugin version.',
);
$expect(
    preg_match('/<id>mod<\/id>/', $xml) === 1
    && preg_match('/<version>' . $versionPattern . '<\/version>/', $xml) === 1
    && preg_match('/<num>' . $versionPattern . '<\/num>/', $xml) === 1,
    'mod.xml must identify plugin mod and declare the numeric version consistently.',
);
$expect(
    preg_match("/const PLUGIN_MOD_MIN_GLPI_VERSION = '12\\.0\\.0';/", $setup) === 1
    && preg_match("/const PLUGIN_MOD_MAX_GLPI_VERSION = '13\\.0\\.0';/", $setup) === 1
    && preg_match('/<glpi>12\\.0<\\/glpi>/', $xml) === 1
    && preg_match('/<php>8\\.3<\\/php>/', $xml) === 1
    && str_contains($xml, '<compatibility>^12.0.0</compatibility>'),
    'Plugin metadata must restrict compatibility to GLPI 12.x and PHP 8.3+.',
);
$expect(
    preg_match('/^\s*- "\*"\s*$/m', $securityWorkflow) === 1
    && !str_contains($securityWorkflow, '12.*'),
    'Security workflow tag triggers must remain version-agnostic.',
);
$expect(
    preg_match('/^\s*- "\*"\s*$/m', $workflow) === 1
    && !str_contains($workflow, '12.0.*')
    && str_contains($workflow, "if: github.ref_type == 'tag'")
    && str_contains($workflow, 'needs: validate')
    && str_contains($workflow, 'needs: [validate, package]')
    && str_contains($workflow, 'Upload final installable ZIP as a direct file')
    && str_contains($workflow, 'path: ${{ runner.temp }}/final-artifact/mod-*.zip')
    && str_contains($workflow, 'archive: false')
    && str_contains($workflow, 'Upload SHA-256 checksum as a direct file')
    && str_contains($workflow, 'mod-*.zip.sha256')
    && str_contains($workflow, 'steps.upload-deliverable.outputs.artifact-url')
    && str_contains($workflow, 'steps.upload-checksum.outputs.artifact-url')
    && str_contains($workflow, 'direct file upload (archive: false)')
    && !str_contains($workflow, 'ui-branding-installation-zip')
    && str_contains($workflow, 'name: ${{ needs.package.outputs.archive_name }}')
    && str_contains($workflow, 'skip-decompress: true')
    && str_contains($workflow, 'archive_name: ${{ steps.package.outputs.archive_name }}')
    && str_contains($workflow, 'sha256: ${{ steps.package.outputs.sha256 }}')
    && str_contains($workflow, 'EXPECTED_SHA256: ${{ needs.package.outputs.sha256 }}')
    && str_contains($workflow, 'Downloaded ZIP does not match the final package built by the package job.')
    && str_contains($workflow, 'actions/download-artifact@9000827ccba6bdab643e8b6fd33ac0654aef8333')
    && str_contains($workflow, 'gh release upload')
    && str_contains($workflow, 'UI_BRANDING_STAGING_TESTED_SHA256')
    && str_contains($workflow, 'GITHUB_RUN_ATTEMPT')
    && str_contains($workflow, 'cp -- "$archive" "$upload_path"')
    && !str_contains($workflow, '--asset-name')
    && str_contains($workflow, 'gh release download')
    && str_contains($workflow, '--method PATCH')
    && str_contains($workflow, 'releases/$release_id/assets')
    && str_contains($workflow, 'backup_asset')
    && str_contains($workflow, 'restore the previous stable asset')
    && str_contains($workflow, 'Verify reproducible installation ZIP')
    && str_contains($workflow, 'cmp --silent "$first" "$second"')
    && str_contains($packageScript, 'touch -h -t 198001010000')
    && str_contains($packageScript, 'LC_ALL=C sort -z')
    && str_contains($packageScript, 'zip -X -q -9')
    && is_file($root . '/tests/test-branding-route.php')
    && is_file($root . '/tests/fixtures/UploadedFile.php')
    && is_file($root . '/tests/test-upload-size-limits.php')
    && is_file($root . '/tests/test-resource-fingerprint-concurrency.php')
    && !str_contains($workflow, '--clobber')
    && !str_contains($workflow, 'ui-branding-release')
    && !str_contains($workflow, 'Build release ZIP'),
    'The final version-derived ZIP must be built after the PHP matrix, uploaded under its versioned artifact name, and reused by the release job.',
);

$expect(!is_dir($root . '/mod'), 'The source repository must not contain an extra nested mod/ directory.');
$expect(is_dir($root . '/resources/images'), 'Bundled images must be stored in resources/images/.');
$expect(!is_dir($root . '/resources/imagenes'), 'Do not keep the obsolete resources/imagenes directory.');
$expect(!is_dir($root . '/front'), 'The modern GLPI 12 plugin must not add legacy front/ entry points.');
$expect(!is_dir($root . '/ajax'), 'The modern GLPI 12 plugin must not add legacy ajax/ entry points.');
$expect(!is_dir($root . '/vendor'), 'The plugin must not ship a private vendor directory.');
$expect(!is_file($root . '/composer.json') && !is_file($root . '/composer.lock'), 'Composer files are not part of this plugin package.');

$expect(
    str_contains($brandManager, 'ConfigurationStorage::load(')
    && str_contains($brandManager, 'ConfigurationStorage::saveResourceManifest(')
    && str_contains($configurationStorage, 'resetSettingsForBreakingRelease')
    && str_contains($configurationStorage, 'SETTINGS_RESET_VERSION_KEY')
    && str_contains($configurationStorage, 'DEFAULT_SETTINGS')
    && !str_contains($configurationStorage, 'migrateLegacyIni')
    && !str_contains($configurationStorage, 'parse_ini_file')
    && !str_contains($brandManager, 'parse_ini_file')
    && !str_contains($brandManager, 'modifiers.ini')
    && !str_contains($brandManager, 'ConfigurationStorage::migrateLegacyIni')
    && str_contains($readme, 'logo.png')
    && str_contains($readme, 'BREAKING CHANGE')
    && str_contains($changelog, 'settings.ini')
    && is_file($root . '/logo.png')
    && !is_file($root . '/resources/modifiers.ini')
    && str_contains($configurationStorage, "public const CONTEXT = 'mod';")
    && str_contains($hook, 'new Migration(PLUGIN_MOD_VERSION)')
    && str_contains($hook, 'addField($table')
    && str_contains($hook, 'addKey($table')
    && str_contains($hook, 'executeMigration()')
    && str_contains($hook, 'DBConnection::getDefaultCharset()')
    && str_contains($configurationStorage, "public const RESOURCE_TABLE = 'glpi_plugin_mod_resources';")
    && str_contains($hook, 'ConfigurationStorage::RESOURCE_TABLE')
    && !str_contains($configurationStorage, 'resource_manifest_migrated')
    && !str_contains($configurationStorage, 'migrateLegacyResourceManifest')
    && !str_contains($brandManager, 'recoverResourceFingerprintManifest')
    && !str_contains($brandManager, 'json_decode(')
    && str_contains($hook, 'SETTINGS_RESET_VERSION_KEY')
    && str_contains($brandManager, "self::FILES_DIR . '/settings.ini'")
    && str_contains($brandManager, 'private static function buildResourceSnapshot(')
    && is_file($root . '/tests/fixtures/GlpiTestEnvironment.php')
    && is_file($root . '/tests/test-sql-storage.php'),
    'Runtime configuration and resource metadata must use the SQL storage abstraction.',
);

$legacyMutatorPattern = '/\\bpublic\\s+(?:static\\s+)?function\\s+(?:setConfiguration|updateConfiguration|setLoginEnabled|setThemeLogosEnabled|setLogosEnabled|setFaviconEnabled)\\s*\\(/i';
$expect(
    preg_match($legacyMutatorPattern, $brandManager) === 0,
    'BrandManager must not expose unused legacy configuration mutators.',
);

foreach ([
    'instance' => 'public function setLogosEnabled(bool $enabled): void',
    'static'   => "public\nstatic\tfunction\tsetLogosEnabled(bool \$enabled): void",
] as $methodType => $declaration) {
    $expect(
        preg_match($legacyMutatorPattern, $declaration) === 1,
        sprintf('The legacy mutator guard must detect public %s methods.', $methodType),
    );
}

foreach (['favicon.ico', 'logo-G-100.png', 'logo-GLPI-100.png', 'logo-GLPI-250.png'] as $forbidden) {
    $expect(!is_file($root . '/resources/images/' . $forbidden), sprintf('Third-party-branded sample resource still exists: %s', $forbidden));
}

$logoDimensions = [
    'sample-logo-mark.png' => [53, 53],
    'sample-logo-mark-dark.png' => [53, 53],
    'sample-logo-mark-light.png' => [53, 53],
    'sample-logo-horizontal.png' => [100, 55],
    'sample-logo-horizontal-dark.png' => [100, 55],
    'sample-logo-horizontal-light.png' => [100, 55],
    'sample-logo-login.png' => [250, 138],
    'sample-logo-login-dark.png' => [250, 138],
    'sample-logo-login-light.png' => [250, 138],
];

foreach ($logoDimensions as $filename => [$expectedWidth, $expectedHeight]) {
    $imagePath = $root . '/resources/images/' . $filename;
    $imageInfo = is_file($imagePath) ? @getimagesize($imagePath) : false;
    $expect(
        is_array($imageInfo)
        && (int) $imageInfo[0] === $expectedWidth
        && (int) $imageInfo[1] === $expectedHeight,
        sprintf('%s must be a PNG image of exactly %dx%d pixels.', $filename, $expectedWidth, $expectedHeight),
    );
}

foreach (glob($root . '/locales/*.po') ?: [] as $poPath) {
    $po = file_get_contents($poPath) ?: '';
    $expect(
        str_contains($po, 'Project-Id-Version: UI Branding ' . $version),
        basename($poPath) . ' has stale project metadata.',
    );
    $expect(
        !str_contains($po, 'ORGANIZATION') && !str_contains($po, 'EMAIL@ADDRESS'),
        basename($poPath) . ' contains placeholder metadata.',
    );

    $moPath = substr($poPath, 0, -3) . '.mo';
    $expect(is_file($moPath), basename($moPath) . ' compiled catalog is missing.');
    if (is_file($moPath)) {
        $mo = file_get_contents($moPath) ?: '';
        $expect(
            str_contains($mo, 'Project-Id-Version: UI Branding ' . $version),
            basename($moPath) . ' has stale compiled metadata.',
        );
    }
}

if ($errors !== []) {
    fwrite(STDERR, "Release validation failed:\n - " . implode("\n - ", $errors) . "\n");
    exit(1);
}

fwrite(STDOUT, sprintf("UI Branding %s release metadata and package structure are valid.\n", $version));
