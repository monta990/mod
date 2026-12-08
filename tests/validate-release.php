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
$packageScript = $read('scripts/package.sh');
$releasePolicy = $read('RELEASE.md');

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
    && preg_match("/const PLUGIN_MOD_MAX_GLPI_VERSION = '12\\.1\\.0';/", $setup) === 1
    && preg_match('/<glpi>12\.0<\/glpi>/', $xml) === 1
    && preg_match('/<php>8\.3<\/php>/', $xml) === 1
    && str_contains($xml, '<compatibility>~12.0.0</compatibility>'),
    'Plugin metadata must restrict compatibility to GLPI 12.0.x and PHP 8.3+.',
);
$expect(
    preg_match('/^\s*- "12\.0\.\*"\s*$/m', $workflow) === 1
    && str_contains($workflow, "if: github.ref_type == 'tag'")
    && str_contains($workflow, 'PLUGIN_VERSION')
    && str_contains($workflow, 'gh release upload')
    && str_contains($workflow, '--clobber')
    && !str_contains($workflow, '12.0.4'),
    'Release automation must derive its numeric version from mod.xml and update existing releases idempotently.',
);
$expect(
    str_contains($packageScript, 'mod-$PLUGIN_VERSION.zip')
    && str_contains($packageScript, 'unzip -tqq')
    && str_contains($packageScript, 'msgfmt --check --check-format'),
    'The package script must use the parsed version and validate its ZIP and translation catalogs.',
);
$expect(
    str_contains($releasePolicy, 'Do not add a leading')
    && str_contains($releasePolicy, 'mod.xml')
    && str_contains($releasePolicy, 'idempotent'),
    'The repository must document numeric-only release tags and version-driven idempotent release automation.',
);
$expect(
    preg_match("/'csp_compliant'\s*=>\s*true/", $setup) === 1,
    'setup.php must declare strict GLPI CSP compatibility after regression checks.',
);

$required = [
    '.github/workflows/ci.yml', '.github/workflows/security.yml',
    '.github/scripts/check-psr4.php',
    'setup.php', 'hook.php', 'mod.xml', 'LICENSE', 'README.md',
    'CHANGELOG.md', 'RELEASE.md', 'HANDOFF.md', 'TESTING.md', 'logo.png',
    'src/BrandManager.php', 'src/Service/GitHubVersionChecker.php',
    'src/BrandingHooks.php', 'src/Paths.php', 'src/UIBranding.php',
    'src/Controller/AssetController.php', 'src/Controller/BrandingCssController.php',
    'src/Controller/UIBrandingController.php', 'templates/uibranding.html.twig',
    'public/uibranding.js', 'public/favicon.js',
    'tests/test-upgrade-preservation.php', 'tests/test-github-version-checker.php',
    'tests/test-public-js.cjs', 'tests/test-csp-compliance.php',
    'resources/modifiers.ini', 'scripts/package.sh', 'scripts/generate-assets.py',
    'tests/test-logo-contrast.py', 'tests/validate-release.php',
    'resources/images/sample-ribbon-mark.svg', 'resources/images/ASSET_README.md',
    'resources/images/background.jpg', 'resources/images/sample-icon.ico',
    'resources/images/sample-logo-mark.png', 'resources/images/sample-logo-mark-dark.png',
    'resources/images/sample-logo-mark-light.png', 'resources/images/sample-logo-horizontal.png',
    'resources/images/sample-logo-horizontal-dark.png', 'resources/images/sample-logo-horizontal-light.png',
    'resources/images/sample-logo-login.png', 'resources/images/sample-logo-login-dark.png',
    'resources/images/sample-logo-login-light.png',
];

foreach ($required as $relative) {
    $expect(
        is_file($root . DIRECTORY_SEPARATOR . $relative),
        sprintf('Missing required source/release file: %s', $relative),
    );
}

$expect(!is_dir($root . '/mod'), 'The source repository must not contain an extra nested mod/ directory.');
$expect(is_dir($root . '/resources/images'), 'Bundled images must be stored in resources/images/.');
$expect(!is_dir($root . '/resources/imagenes'), 'Do not keep the obsolete resources/imagenes directory.');
$expect(!is_dir($root . '/front'), 'The modern GLPI 12 plugin must not add legacy front/ entry points.');
$expect(!is_dir($root . '/ajax'), 'The modern GLPI 12 plugin must not add legacy ajax/ entry points.');
$expect(!is_dir($root . '/vendor'), 'The plugin must not ship a private vendor directory.');
$expect(!is_file($root . '/composer.json') && !is_file($root . '/composer.lock'), 'Composer files are not part of this plugin package.');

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
