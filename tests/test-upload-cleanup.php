<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$expect = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$brandManager = file_get_contents($root . '/src/BrandManager.php');
$storage = file_get_contents($root . '/src/ConfigurationStorage.php');
$hook = file_get_contents($root . '/hook.php');

foreach ([
    'BrandManager' => $brandManager,
    'ConfigurationStorage' => $storage,
    'hook.php' => $hook,
] as $name => $source) {
    if (!is_string($source)) {
        throw new RuntimeException('Unable to read ' . $name . ' for the clean-start cleanup test.');
    }
}

$expect(
    str_contains($brandManager, 'removeUnselectedManagedUploads()')
        && str_contains($brandManager, 'isset($active[$filename])')
        && !str_contains($brandManager, 'cleanupRetiredUploads')
        && !str_contains($brandManager, 'recordReplacedUploads')
        && !str_contains($storage, 'RETIRED_UPLOADS_KEY')
        && !str_contains($hook, 'CronTask::register')
        && !str_contains($hook, 'CronTask::unregister')
        && !str_contains($hook, 'use GlpiPlugin\\Mod\\UploadCleanupTask'),
    'Install/update must prune only unselected managed uploads; no runtime cleanup task or queue may remain.',
);

$expect(
    !is_file($root . '/src/UploadCleanupTask.php'),
    'UI Branding must not ship a separate upload cleanup task class.',
);

echo "One-time managed-upload cleanup architecture test passed.\n";
