<?php

declare(strict_types=1);

use GlpiPlugin\Mod\BrandingHooks;

if (!defined('GLPI_ROOT')) {
    define('GLPI_ROOT', dirname(__DIR__));
}

require_once dirname(__DIR__) . '/src/BrandingHooks.php';

$normalizer = new ReflectionMethod(BrandingHooks::class, 'normalizePluginRoutePath');
$normalizer->setAccessible(true);

$cases = [
    'canonical root route remains unchanged' => [
        '/plugins/mod/UIBranding',
        '/plugins/mod/UIBranding',
        '/plugins/mod/UIBranding',
    ],
    'marketplace route at root is canonicalized' => [
        '/marketplace/mod/UIBranding',
        '/plugins/mod/UIBranding',
        '/plugins/mod/UIBranding',
    ],
    'marketplace route below GLPI subdirectory is canonicalized' => [
        '/glpi/marketplace/mod/UIBranding',
        '/glpi/plugins/mod/UIBranding',
        '/glpi/plugins/mod/UIBranding',
    ],
    'canonical route below GLPI subdirectory remains unchanged' => [
        '/glpi/plugins/mod/UIBranding',
        '/glpi/plugins/mod/UIBranding',
        '/glpi/plugins/mod/UIBranding',
    ],
    'modular plugin slug is not treated as mod' => [
        '/glpi/marketplace/modular/UIBranding',
        '/glpi/plugins/mod/UIBranding',
        '/glpi/marketplace/modular/UIBranding',
    ],
    'unrelated marketplace route remains unchanged' => [
        '/glpi/marketplace/other/UIBranding',
        '/glpi/plugins/mod/UIBranding',
        '/glpi/marketplace/other/UIBranding',
    ],
    'other GLPI installation prefix is preserved' => [
        '/portal/marketplace/mod/UIBranding',
        '/portal/plugins/mod/UIBranding',
        '/portal/plugins/mod/UIBranding',
    ],
];

$errors = [];
foreach ($cases as $name => [$requestPath, $configPath, $expected]) {
    $actual = $normalizer->invoke(null, $requestPath, $configPath);
    if ($actual !== $expected) {
        $errors[] = sprintf(
            '%s: expected %s, got %s.',
            $name,
            var_export($expected, true),
            var_export($actual, true),
        );
    }
}

if ($errors !== []) {
    fwrite(STDERR, "Branding route normalization tests failed:\n - " . implode("\n - ", $errors) . "\n");
    exit(1);
}

fwrite(STDOUT, sprintf("Branding route normalization passed for %d cases.\n", count($cases)));
