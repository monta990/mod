<?php

declare(strict_types=1);

use GlpiPlugin\Mod\BrandManager;

$testRoot = sys_get_temp_dir() . '/mod-title-' . bin2hex(random_bytes(6));

define('GLPI_ROOT', true);
define('GLPI_PLUGIN_DOC_DIR', $testRoot);

require_once __DIR__ . '/fixtures/GlpiTestEnvironment.php';

plugin_mod_install();

$title = 'Mesa "TI" C:\\soporte \\"x\\"';
$write = new ReflectionMethod(BrandManager::class, 'writeConfigFile');

$write->invoke(null, ['title' => $title]);
for ($save = 1; $save <= 3; $save++) {
    $read = BrandManager::getCurrentTitle();
    if ($read !== $title) {
        throw new RuntimeException(sprintf('Title changed on save %d: %s', $save, $read));
    }
    $write->invoke(null, ['title' => $read]);
}

Toolbox::deleteDir($testRoot);

echo "Title round-trip test passed.\n";
