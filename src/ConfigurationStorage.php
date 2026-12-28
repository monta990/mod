<?php

namespace GlpiPlugin\Mod;

use Config;
use RuntimeException;

if (!defined('GLPI_ROOT')) {
    header('HTTP/1.1 403 Forbidden');
    header('Content-Type: text/plain; charset=UTF-8');
    return;
}

/** Owns UI Branding's GLPI configuration and SQL-backed resource metadata. */
final class ConfigurationStorage
{
    public const CONTEXT = 'mod';
    public const RESOURCE_TABLE = 'glpi_plugin_mod_resources';
    public const SCHEMA_VERSION_KEY = 'schema_version';

    public const SETTINGS_RESET_VERSION_KEY = 'settings_reset_version';
    public const SETTINGS_RESET_VERSION = '12.1.0-clean-start';
    public const RETIRED_UPLOADS_KEY = 'retired_uploads';
    public const DEFAULT_SETTINGS = [
        'title'       => 'GLPI',
        'login'       => '0',
        'theme_logos' => '0',
        'show_logos'  => '0',
        'favicon'     => '0',
    ];

    private const SETTINGS_KEYS = ['title', 'login', 'theme_logos', 'show_logos', 'favicon'];

    /** @return array<string, string> */
    public static function load(): array
    {
        $stored = Config::getConfigurationValues(self::CONTEXT, self::SETTINGS_KEYS);

        return array_replace(self::DEFAULT_SETTINGS, self::normalize($stored));
    }

    /** @param array<string, mixed> $values */
    public static function save(array $values): void
    {
        global $DB;

        $DB->beginTransaction();
        try {
            Config::setConfigurationValues(self::CONTEXT, self::normalize($values));
            $DB->commit();
        } catch (\Throwable $exception) {
            $DB->rollBack();
            throw $exception;
        }
    }

    /**
     * Start from clean defaults once for the intentionally breaking 12.1.0 release.
     *
     * BrandManager::install() holds the exclusive resource lock while calling
     * this method, serializing concurrent install/activation hooks. The SQL
     * transaction makes the preference reset, selector reset and marker atomic.
     */
    public static function resetSettingsForBreakingRelease(): void
    {
        global $DB;

        if (
            (string) Config::getConfigurationValue(self::CONTEXT, self::SETTINGS_RESET_VERSION_KEY)
            === self::SETTINGS_RESET_VERSION
        ) {
            return;
        }

        $DB->beginTransaction();
        try {
            if (
                (string) Config::getConfigurationValue(self::CONTEXT, self::SETTINGS_RESET_VERSION_KEY)
                !== self::SETTINGS_RESET_VERSION
            ) {
                if (!$DB->tableExists(self::RESOURCE_TABLE)) {
                    throw new RuntimeException('UI Branding resource table is not installed.');
                }

                self::replaceResourceManifestRows([]);
                Config::setConfigurationValues(self::CONTEXT, array_merge(
                    self::DEFAULT_SETTINGS,
                    [self::SETTINGS_RESET_VERSION_KEY => self::SETTINGS_RESET_VERSION],
                ));
            }

            $DB->commit();
        } catch (\Throwable $exception) {
            $DB->rollBack();
            throw $exception;
        }
    }

    /**
     * Read filenames that have become unselected and the timestamp when their
     * cache-retention period started.
     *
     * @return array<string, int>
     */
    public static function loadRetiredUploads(): array
    {
        $raw = Config::getConfigurationValue(self::CONTEXT, self::RETIRED_UPLOADS_KEY);
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            error_log('UI Branding: retired upload queue is invalid JSON; no files will be deleted from this record.');
            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        $retired = [];
        foreach ($decoded as $filename => $retiredAt) {
            if (
                is_string($filename)
                && self::isSafeFilename($filename)
                && is_int($retiredAt)
                && $retiredAt > 0
            ) {
                $retired[$filename] = $retiredAt;
            }
        }

        return $retired;
    }

    /** @param array<string, int> $retired */
    public static function saveRetiredUploads(array $retired): void
    {
        $normalized = [];
        foreach ($retired as $filename => $retiredAt) {
            if (
                !is_string($filename)
                || !self::isSafeFilename($filename)
                || !is_int($retiredAt)
                || $retiredAt <= 0
            ) {
                throw new RuntimeException('Invalid UI Branding retired upload metadata.');
            }
            $normalized[$filename] = $retiredAt;
        }

        Config::setConfigurationValues(self::CONTEXT, [
            self::RETIRED_UPLOADS_KEY => json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ]);
    }

    /** @return array<string, array{sha256: string, size: int, mtime: int, file: string}> */
    public static function loadResourceManifest(): array
    {
        global $DB;
        if (!$DB->tableExists(self::RESOURCE_TABLE)) {
            return [];
        }

        $manifest = [];
        foreach ($DB->request([
            'SELECT' => ['resource', 'filename', 'sha256', 'filesize', 'mtime'],
            'FROM' => self::RESOURCE_TABLE,
        ]) as $row) {
            $resource = (string) ($row['resource'] ?? '');
            $filename = (string) ($row['filename'] ?? '');
            $sha256 = (string) ($row['sha256'] ?? '');
            $size = (int) ($row['filesize'] ?? 0);
            $mtime = (int) ($row['mtime'] ?? -1);
            if (
                preg_match('/^[a-z0-9_]{1,32}$/D', $resource) !== 1
                || !self::isSafeFilename($filename)
                || preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1
                || $size <= 0
                || $mtime < 0
            ) {
                continue;
            }
            $manifest[$resource] = [
                'sha256' => $sha256,
                'size' => $size,
                'mtime' => $mtime,
                'file' => $filename,
            ];
        }
        return $manifest;
    }

    /** @param array<string, array{sha256: string, size: int, mtime: int, file: string}> $manifest */
    public static function saveResourceManifest(array $manifest): void
    {
        global $DB;
        $rows = self::normalizeResourceManifest($manifest);
        if (!$DB->tableExists(self::RESOURCE_TABLE)) {
            throw new RuntimeException('UI Branding resource table is not installed.');
        }

        $DB->beginTransaction();
        try {
            self::replaceResourceManifestRows($rows);
            $DB->commit();
        } catch (\Throwable $exception) {
            $DB->rollBack();
            throw $exception;
        }
    }

    /**
     * @param array<string, array{sha256: string, size: int, mtime: int, file: string}> $manifest
     * @return list<array{resource: string, filename: string, sha256: string, filesize: int, mtime: int}>
     */
    private static function normalizeResourceManifest(array $manifest): array
    {
        $rows = [];
        foreach ($manifest as $resource => $entry) {
            if (
                !is_string($resource)
                || preg_match('/^[a-z0-9_]{1,32}$/D', $resource) !== 1
                || !is_array($entry)
                || !isset($entry['sha256'], $entry['size'], $entry['mtime'], $entry['file'])
                || !is_string($entry['sha256'])
                || preg_match('/^[a-f0-9]{64}$/D', $entry['sha256']) !== 1
                || !is_int($entry['size'])
                || $entry['size'] <= 0
                || !is_int($entry['mtime'])
                || $entry['mtime'] < 0
                || !is_string($entry['file'])
                || !self::isSafeFilename($entry['file'])
            ) {
                throw new RuntimeException('Invalid UI Branding resource metadata.');
            }
            $rows[] = [
                'resource' => $resource,
                'filename' => $entry['file'],
                'sha256' => $entry['sha256'],
                'filesize' => $entry['size'],
                'mtime' => $entry['mtime'],
            ];
        }
        return $rows;
    }

    /** @param list<array{resource: string, filename: string, sha256: string, filesize: int, mtime: int}> $rows */
    private static function replaceResourceManifestRows(array $rows): void
    {
        global $DB;
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => self::RESOURCE_TABLE]) as $row) {
            if (!$DB->delete(self::RESOURCE_TABLE, ['id' => (int) $row['id']])) {
                throw new RuntimeException('Unable to clear existing UI Branding resource metadata.');
            }
        }
        foreach ($rows as $row) {
            if (!$DB->insert(self::RESOURCE_TABLE, $row)) {
                throw new RuntimeException('Unable to save UI Branding resource metadata.');
            }
        }
    }

    private static function isSafeFilename(string $filename): bool
    {
        return $filename !== ''
            && strlen($filename) <= 255
            && basename($filename) === $filename
            && !str_contains($filename, '/')
            && !str_contains($filename, '\\')
            && preg_match('/[\x00-\x1F\x7F]/', $filename) !== 1;
    }

    /** @param array<string, mixed> $values
     *  @return array<string, string>
     */
    private static function normalize(array $values): array
    {
        $normalized = [];
        foreach (self::SETTINGS_KEYS as $key) {
            if (!array_key_exists($key, $values)) {
                continue;
            }
            $value = $values[$key];
            $normalized[$key] = match ($key) {
                'title' => mb_substr(
                    preg_replace('/[\x00-\x1F\x7F]/u', '', trim(strip_tags((string) $value))) ?? '',
                    0,
                    255,
                ),
                default => (string) $value === '1' ? '1' : '0',
            };
        }
        return $normalized;
    }
}
