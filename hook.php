<?php

use GlpiPlugin\Mod\BrandManager;
use GlpiPlugin\Mod\ConfigurationStorage;
use GlpiPlugin\Mod\UploadCleanupTask;

/**
 * Install or upgrade the UI Branding schema and persistent data on GLPI 12.
 *
 * @param array<string, mixed> $params
 */
function plugin_mod_install(array $params = []): bool
{
    global $DB;

    $migration = new Migration(PLUGIN_MOD_VERSION);
    $table = ConfigurationStorage::RESOURCE_TABLE;

    // Retire the former one-time INI-import marker; settings are reset for 12.1.0.
    $migration->removeConfig(['settings_migrated', 'resource_manifest_migrated'], ConfigurationStorage::CONTEXT);

    if (!$DB->tableExists($table)) {
        $charset = DBConnection::getDefaultCharset();
        $collation = DBConnection::getDefaultCollation();
        $primaryKeySign = DBConnection::getDefaultPrimaryKeySignOption();

        // GLPI's Migration class has no createTable helper: initial creation is SQL.
        $query = "CREATE TABLE " . $table . " (
            id INT {$primaryKeySign} NOT NULL AUTO_INCREMENT,
            resource VARCHAR(32) NOT NULL,
            filename VARCHAR(255) NOT NULL,
            sha256 CHAR(64) NOT NULL,
            filesize BIGINT UNSIGNED NOT NULL DEFAULT 0,
            mtime BIGINT UNSIGNED NOT NULL DEFAULT 0,
            date_mod TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_resource (resource),
            KEY idx_sha256 (sha256)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC";

        $DB->doQuery($query);

        // GLPI's DB query method is void in its runtime contract. Verify schema
        // creation through the database metadata API instead of its return value.
        if (!$DB->tableExists($table)) {
            return false;
        }
    }

    // Migration makes partially created/older schemas recoverable and idempotent.
    $migration->addField($table, 'resource', 'varchar(32)');
    $migration->addField($table, 'filename', 'varchar(255)');
    $migration->addField($table, 'sha256', 'char(64)');
    $migration->addField($table, 'filesize', 'bigint unsigned', ['value' => 0]);
    $migration->addField($table, 'mtime', 'bigint unsigned', ['value' => 0]);
    $migration->addField($table, 'date_mod', 'timestamp', ['null' => true]);
    $migration->addKey($table, ['resource'], 'uniq_resource', 'UNIQUE');
    $migration->addKey($table, ['sha256'], 'idx_sha256', 'INDEX');

    $migration->addConfig([
        ConfigurationStorage::SCHEMA_VERSION_KEY => PLUGIN_MOD_VERSION,
    ], ConfigurationStorage::CONTEXT);
    $migration->executeMigration();
    Config::setConfigurationValues(ConfigurationStorage::CONTEXT, [
        ConfigurationStorage::SCHEMA_VERSION_KEY => PLUGIN_MOD_VERSION,
    ]);

    (new BrandManager())->install();

    // Retired image cleanup runs daily through GLPI automatic actions.
    CronTask::register(
        UploadCleanupTask::class,
        'CleanupRetiredUploads',
        DAY_TIMESTAMP,
        [
            'mode' => CronTask::MODE_INTERNAL,
            'allowmode' => CronTask::MODE_INTERNAL | CronTask::MODE_EXTERNAL,
        ],
    );

    return true;
}

function plugin_mod_uninstall(): bool
{
    global $DB;

    // CronTask::unregister() does not reliably match namespaced itemtypes.
    // Delete this plugin's automatic action by its exact registered class.
    $DB->delete('glpi_crontasks', ['itemtype' => UploadCleanupTask::class]);

    $migration = new Migration(PLUGIN_MOD_VERSION);
    if ($DB->tableExists(ConfigurationStorage::RESOURCE_TABLE)) {
        $migration->dropTable(ConfigurationStorage::RESOURCE_TABLE);
    }
    $migration->removeConfig([
        'title',
        'login',
        'theme_logos',
        'show_logos',
        'favicon',
        ConfigurationStorage::SETTINGS_RESET_VERSION_KEY,
        ConfigurationStorage::RETIRED_UPLOADS_KEY,
        'resource_manifest_migrated',
        ConfigurationStorage::SCHEMA_VERSION_KEY,
    ], ConfigurationStorage::CONTEXT);
    $migration->executeMigration();

    (new BrandManager())->uninstall();
    return true;
}

function plugin_mod_activate(): bool
{
    return plugin_mod_install();
}
