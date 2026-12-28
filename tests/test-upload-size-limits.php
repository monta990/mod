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

define('GLPI_ROOT', true);
define('GLPI_PLUGIN_DOC_DIR', sys_get_temp_dir() . '/mod-upload-size-limits');

require __DIR__ . '/fixtures/UploadedFile.php';
require_once __DIR__ . '/fixtures/GlpiTestEnvironment.php';

plugin_mod_install();

$expected = [
    'background' => [5 * 1024 * 1024, 'jpg'],
    'favicon' => [512 * 1024, 'ico'],
    'logo_s' => [1 * 1024 * 1024, 'png'],
    'logo_m' => [1 * 1024 * 1024, 'png'],
    'logo_l' => [1 * 1024 * 1024, 'png'],
    'logo_s_black' => [1 * 1024 * 1024, 'png'],
    'logo_s_white' => [1 * 1024 * 1024, 'png'],
    'logo_m_black' => [1 * 1024 * 1024, 'png'],
    'logo_m_white' => [1 * 1024 * 1024, 'png'],
    'logo_l_black' => [1 * 1024 * 1024, 'png'],
    'logo_l_white' => [1 * 1024 * 1024, 'png'],
];

$definitions = (new ReflectionClass(BrandManager::class))->getConstant('RESOURCE_DEFINITIONS');
if (!is_array($definitions)) {
    throw new RuntimeException('Unable to read branding resource definitions.');
}

$validateUpload = new ReflectionMethod(BrandManager::class, 'validateUploadedResource');

foreach ($expected as $resourceName => [$maximumSize, $extension]) {
    if (
        !isset($definitions[$resourceName]['max_size'])
        || $definitions[$resourceName]['max_size'] !== $maximumSize
    ) {
        throw new RuntimeException(sprintf('Unexpected maximum upload size for "%s".', $resourceName));
    }

    $path = tempnam(sys_get_temp_dir(), 'mod-upload-limit-');
    if ($path === false) {
        throw new RuntimeException('Unable to create an upload-size test file.');
    }

    try {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Unable to open an upload-size test file.');
        }

        try {
            if (!ftruncate($handle, $maximumSize + 1)) {
                throw new RuntimeException('Unable to size an upload-limit test file.');
            }
        } finally {
            fclose($handle);
        }

        $upload = new Symfony\Component\HttpFoundation\File\UploadedFile(
            $path,
            'oversized.' . $extension,
        );

        $rejected = false;
        try {
            $validateUpload->invoke(null, $resourceName, $upload);
        } catch (RuntimeException $exception) {
            if (!str_contains($exception->getMessage(), 'exceeds the size limit')) {
                throw $exception;
            }
            $rejected = true;
        }

        if (!$rejected) {
            throw new RuntimeException(sprintf('An oversized "%s" upload was accepted.', $resourceName));
        }
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
}

echo "Resource-specific upload size limits passed.\n";
