<?php

declare(strict_types=1);

if (!defined('GLPI_ROOT')) {
    define('GLPI_ROOT', true);
}
if (!defined('PLUGIN_MOD_VERSION')) {
    define('PLUGIN_MOD_VERSION', '12.1.0');
}
if (!defined('DAY_TIMESTAMP')) {
    define('DAY_TIMESTAMP', 86400);
}

if (!class_exists(CommonDBTM::class, false)) {
    class CommonDBTM {}
}

if (!class_exists(CronTask::class, false)) {
    class CronTask
    {
        public const MODE_INTERNAL = 1;
        public const MODE_EXTERNAL = 2;

        /** @var list<array{itemtype: string, name: string, frequency: int, options: array<string, mixed>}> */
        public static array $registeredTasks = [];

        public int $volume = 0;

        public static function register(string $itemtype, string $name, int $frequency, array $options = []): bool
        {
            foreach (self::$registeredTasks as $registered) {
                if ($registered['itemtype'] === $itemtype && $registered['name'] === $name) {
                    return false;
                }
            }

            self::$registeredTasks[] = [
                'itemtype' => $itemtype,
                'name' => $name,
                'frequency' => $frequency,
                'options' => $options,
            ];

            global $DB;
            $DB->insert('glpi_crontasks', [
                'itemtype' => $itemtype,
                'name' => $name,
                'frequency' => $frequency,
                'mode' => (int) ($options['mode'] ?? 0),
                'allowmode' => (int) ($options['allowmode'] ?? 0),
            ]);

            return true;
        }

        public static function unregister(string $plugin): bool
        {
            $prefix = strtolower('GlpiPlugin\\' . $plugin . '\\');
            self::$registeredTasks = array_values(array_filter(
                self::$registeredTasks,
                static fn(array $task): bool => !str_starts_with(strtolower($task['itemtype']), $prefix),
            ));

            return true;
        }

        public function addVolume(int $volume): void
        {
            $this->volume += $volume;
        }
    }
}

if (!class_exists(Plugin::class, false)) {
    class Plugin
    {
        public static function getPhpDir(string $name): string
        {
            if ($name !== 'mod') {
                throw new RuntimeException('Unexpected plugin name.');
            }

            return dirname(__DIR__, 2);
        }
    }
}

if (!class_exists(Toolbox::class, false)) {
    class Toolbox
    {
        public static function deleteDir(string $directory): void
        {
            if (!is_dir($directory)) {
                return;
            }

            foreach (scandir($directory) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $path = $directory . DIRECTORY_SEPARATOR . $entry;
                if (is_dir($path) && !is_link($path)) {
                    self::deleteDir($path);
                } else {
                    @unlink($path);
                }
            }

            @rmdir($directory);
        }
    }
}

if (!class_exists(DBConnection::class, false)) {
    class DBConnection
    {
        public static function getDefaultCharset(): string
        {
            return 'utf8mb4';
        }

        public static function getDefaultCollation(): string
        {
            return 'utf8mb4_unicode_ci';
        }

        public static function getDefaultPrimaryKeySignOption(): string
        {
            return 'UNSIGNED';
        }
    }
}

/**
 * A small PDO adapter that executes every statement against MariaDB.
 *
 * It intentionally implements only the GLPI DB methods called by the plugin.
 */
final class UIBrandingTestDatabase
{
    private PDO $pdo;
    public int $resourceManifestReadCount = 0;

    public function __construct()
    {
        $dsn = getenv('UIBRANDING_TEST_DSN') ?: '';
        if ($dsn === '') {
            throw new RuntimeException('UIBRANDING_TEST_DSN is required.');
        }

        $this->pdo = new PDO(
            $dsn,
            getenv('UIBRANDING_TEST_DB_USER') ?: '',
            getenv('UIBRANDING_TEST_DB_PASSWORD') ?: '',
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ],
        );

        // Worker processes must see the parent's committed tables and records.
        if (getenv('UIBRANDING_TEST_WORKER') !== '1') {
            $this->resetTestSchema();
        }
    }

    private function quoteIdentifier(string $identifier): string
    {
        if (preg_match('/^[A-Za-z0-9_]+$/D', $identifier) !== 1) {
            throw new RuntimeException('Unsafe SQL identifier in test adapter.');
        }

        return '`' . $identifier . '`';
    }

    private function resetTestSchema(): void
    {
        $this->pdo->exec('DROP TABLE IF EXISTS `glpi_plugin_mod_resources`');
        $this->pdo->exec('DROP TABLE IF EXISTS `glpi_configs`');
        $this->pdo->exec('DROP TABLE IF EXISTS `glpi_crontasks`');
        $this->pdo->exec(
            'CREATE TABLE `glpi_configs` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `context` VARCHAR(255) NOT NULL,
                `name` VARCHAR(255) NOT NULL,
                `value` LONGTEXT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_context_name` (`context`, `name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        );
        $this->pdo->exec(
            'CREATE TABLE `glpi_crontasks` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `itemtype` VARCHAR(255) NOT NULL,
                `name` VARCHAR(255) NOT NULL,
                `frequency` INT UNSIGNED NOT NULL,
                `mode` INT UNSIGNED NOT NULL DEFAULT 0,
                `allowmode` INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_itemtype_name` (`itemtype`, `name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        );
    }

    public function tableExists(string $table, bool $usecache = true): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
        );
        $statement->execute([$table]);

        return (int) $statement->fetchColumn() > 0;
    }

    public function fieldExists(string $table, string $field, bool $usecache = true): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
        );
        $statement->execute([$table, $field]);

        return (int) $statement->fetchColumn() > 0;
    }

    public function doQuery(string $sql): bool
    {
        return $this->pdo->exec($sql) !== false;
    }

    /**
     * @param array<string, mixed> $spec
     * @return list<array<string, mixed>>
     */
    public function request(array $spec): array
    {
        if (($spec['FROM'] ?? null) === 'glpi_plugin_mod_resources') {
            $this->resourceManifestReadCount++;
        }

        $table = $this->quoteIdentifier((string) ($spec['FROM'] ?? ''));
        $select = $spec['SELECT'] ?? '*';
        $columns = is_array($select)
            ? implode(', ', array_map(fn($column) => $this->quoteIdentifier((string) $column), $select))
            : ($select === '*' ? '*' : $this->quoteIdentifier((string) $select));

        $sql = 'SELECT ' . $columns . ' FROM ' . $table;
        $where = [];
        $params = [];

        foreach (($spec['WHERE'] ?? []) as $name => $value) {
            $column = $this->quoteIdentifier((string) $name);
            if (is_array($value)) {
                if ($value === []) {
                    $where[] = '1 = 0';
                    continue;
                }

                $where[] = $column . ' IN (' . implode(',', array_fill(0, count($value), '?')) . ')';
                array_push($params, ...array_values($value));
            } else {
                $where[] = $column . ' = ?';
                $params[] = $value;
            }
        }

        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return $statement->fetchAll();
    }

    /** @param array<string, mixed> $data */
    public function insert(string $table, array $data): int|false
    {
        $columns = array_map(
            fn($column) => $this->quoteIdentifier((string) $column),
            array_keys($data),
        );
        $sql = 'INSERT INTO ' . $this->quoteIdentifier($table)
            . ' (' . implode(',', $columns) . ') VALUES ('
            . implode(',', array_fill(0, count($columns), '?')) . ')';
        $statement = $this->pdo->prepare($sql);
        $statement->execute(array_values($data));

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $where
     */
    public function update(string $table, array $data, array $where): bool
    {
        $sets = [];
        $params = [];

        foreach ($data as $key => $value) {
            $sets[] = $this->quoteIdentifier((string) $key) . ' = ?';
            $params[] = $value;
        }

        $terms = [];
        foreach ($where as $key => $value) {
            $terms[] = $this->quoteIdentifier((string) $key) . ' = ?';
            $params[] = $value;
        }

        $sql = 'UPDATE ' . $this->quoteIdentifier($table)
            . ' SET ' . implode(',', $sets)
            . ' WHERE ' . implode(' AND ', $terms);
        $statement = $this->pdo->prepare($sql);

        return $statement->execute($params);
    }

    /** @param array<string, mixed> $where */
    public function delete(string $table, array $where): bool
    {
        $terms = [];
        $params = [];

        foreach ($where as $key => $value) {
            $column = $this->quoteIdentifier((string) $key);
            if (is_array($value)) {
                if ($value === []) {
                    return true;
                }

                $terms[] = $column . ' IN (' . implode(',', array_fill(0, count($value), '?')) . ')';
                array_push($params, ...array_values($value));
            } else {
                $terms[] = $column . ' = ?';
                $params[] = $value;
            }
        }

        $sql = 'DELETE FROM ' . $this->quoteIdentifier($table)
            . ' WHERE ' . implode(' AND ', $terms);
        $statement = $this->pdo->prepare($sql);

        return $statement->execute($params);
    }

    public function dropTable(string $table): bool
    {
        return $this->doQuery('DROP TABLE IF EXISTS ' . $this->quoteIdentifier($table));
    }

    public function beginTransaction(): bool
    {
        return $this->pdo->beginTransaction();
    }

    public function commit(): bool
    {
        return $this->pdo->commit();
    }

    public function rollBack(): bool
    {
        return $this->pdo->rollBack();
    }

    public function hasKey(string $table, string $index): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?',
        );
        $statement->execute([$table, $index]);

        return (int) $statement->fetchColumn() > 0;
    }
}

if (!class_exists(Config::class, false)) {
    class Config
    {
        public static ?string $failOnSetName = null;

        /**
         * @param list<string> $names
         * @return array<string, string>
         */
        public static function getConfigurationValues(string $context, array $names = []): array
        {
            global $DB;

            $where = ['context' => $context];
            if ($names !== []) {
                $where['name'] = $names;
            }

            $values = [];
            foreach ($DB->request([
                'SELECT' => ['name', 'value'],
                'FROM' => 'glpi_configs',
                'WHERE' => $where,
            ]) as $row) {
                $values[(string) $row['name']] = (string) ($row['value'] ?? '');
            }

            return $values;
        }

        public static function getConfigurationValue(string $context, string $name): mixed
        {
            return self::getConfigurationValues($context, [$name])[$name] ?? null;
        }

        /** @param array<string, mixed> $values */
        public static function setConfigurationValues(string $context, array $values = []): void
        {
            global $DB;

            $existing = self::getConfigurationValues($context, array_map('strval', array_keys($values)));
            foreach ($values as $name => $value) {
                $name = (string) $name;
                if (self::$failOnSetName === $name) {
                    throw new RuntimeException('Injected Config write failure for ' . $name);
                }
                if (array_key_exists($name, $existing)) {
                    $DB->update('glpi_configs', ['value' => (string) $value], [
                        'context' => $context,
                        'name' => $name,
                    ]);
                } else {
                    $DB->insert('glpi_configs', [
                        'context' => $context,
                        'name' => $name,
                        'value' => (string) $value,
                    ]);
                }
            }
        }

        /** @param list<string> $names */
        public static function deleteConfigurationValues(string $context, array $names = []): void
        {
            global $DB;

            foreach ($names as $name) {
                $DB->delete('glpi_configs', ['context' => $context, 'name' => $name]);
            }
        }
    }
}

if (!class_exists(Migration::class, false)) {
    class Migration
    {
        /** @var array<string, array<string, mixed>> */
        private array $configs = [];

        /** @var list<string> */
        private array $tablesToDrop = [];

        /** @var array<string, list<string>> */
        private array $configsToRemove = [];

        public function __construct(private string $version) {}

        /** @param array<string, mixed> $values */
        public function addConfig(array $values, ?string $context = null): self
        {
            $context ??= 'core';
            $this->configs[$context] = array_replace($this->configs[$context] ?? [], $values);

            return $this;
        }

        public function addField(string $table, string $field, string $type, array $options = []): bool
        {
            global $DB;

            if ($DB->fieldExists($table, $field, false)) {
                return false;
            }

            $null = ($options['null'] ?? false) ? ' NULL' : ' NOT NULL';
            $default = array_key_exists('value', $options) ? ' DEFAULT ' . (int) $options['value'] : '';

            return $DB->doQuery('ALTER TABLE ' . $table . ' ADD ' . $field . ' ' . $type . $null . $default);
        }

        public function addKey(string $table, array $fields, string $indexName = '', string $type = 'INDEX'): void
        {
            global $DB;

            $indexName = $indexName !== '' ? $indexName : implode('_', $fields);
            if ($DB->hasKey($table, $indexName)) {
                return;
            }

            $type = $type === 'UNIQUE' ? 'UNIQUE' : 'INDEX';
            $fieldsSql = implode(',', $fields);
            $DB->doQuery('ALTER TABLE ' . $table . ' ADD ' . $type . ' ' . $indexName . ' (' . $fieldsSql . ')');
        }

        public function dropTable(string $table): self
        {
            $this->tablesToDrop[] = $table;

            return $this;
        }

        /** @param list<string> $names */
        public function removeConfig(array $names, ?string $context = null): self
        {
            $this->configsToRemove[$context ?? 'core'] = $names;

            return $this;
        }

        public function executeMigration(): void
        {
            global $DB;

            foreach ($this->configsToRemove as $context => $names) {
                Config::deleteConfigurationValues($context, $names);
            }
            foreach ($this->tablesToDrop as $table) {
                $DB->dropTable($table);
            }
            foreach ($this->configs as $context => $values) {
                $existing = Config::getConfigurationValues($context, array_map('strval', array_keys($values)));
                $missing = [];

                foreach ($values as $key => $value) {
                    if (!array_key_exists((string) $key, $existing)) {
                        $missing[$key] = $value;
                    }
                }

                if ($missing !== []) {
                    Config::setConfigurationValues($context, $missing);
                }
            }
        }
    }
}

if (!isset($DB) || !$DB instanceof UIBrandingTestDatabase) {
    $DB = new UIBrandingTestDatabase();
}

require_once dirname(__DIR__, 2) . '/src/ConfigurationStorage.php';
require_once dirname(__DIR__, 2) . '/src/BrandManager.php';
require_once dirname(__DIR__, 2) . '/hook.php';
