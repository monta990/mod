<?php

namespace GlpiPlugin\Mod;

use CommonDBTM;

if (!defined('GLPI_ROOT')) {
    header('HTTP/1.1 403 Forbidden');
    header('Content-Type: text/plain; charset=UTF-8');
    return;
}

/**
 * GLPI automatic action that removes retired, unselected branding images.
 */
final class UploadCleanupTask extends CommonDBTM
{
    /**
     * @return array{description: string}|array{}
     */
    public static function cronInfo(string $name): array
    {
        if (strcasecmp((string) $name, 'CleanupRetiredUploads') !== 0) {
            return [];
        }

        return [
            'description' => __('Remove retired UI Branding images after their cache-retention period.', 'mod'),
        ];
    }

    /**
     * @param \CronTask $task
     */
    public static function cronCleanupRetiredUploads(\CronTask $task): int
    {
        try {
            $deleted = BrandManager::cleanupRetiredUploads();
        } catch (\Throwable $exception) {
            error_log('UI Branding: scheduled upload cleanup failed: ' . $exception->getMessage());
            return -1;
        }

        if ($deleted > 0) {
            $task->addVolume($deleted);
        }

        return $deleted > 0 ? 1 : 0;
    }
}
