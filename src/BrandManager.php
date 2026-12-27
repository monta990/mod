<?php

/**
 * UI Branding plugin for GLPI 12.
 *
 * @copyright Copyright (C) 2026 by Edwin Elias Alvarez.
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Mod;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use Toolbox;

if (!defined('GLPI_ROOT')) {
    header('HTTP/1.1 403 Forbidden');
    header('Content-Type: text/plain; charset=UTF-8');
    return;
}

final class BrandManager
{
    public const FILES_DIR = GLPI_PLUGIN_DOC_DIR . '/mod';
    public const UPLOADS_DIR = self::FILES_DIR . '/uploads';
    private const CONFIG_FILE = self::FILES_DIR . '/settings.ini';
    private const RESOURCE_FINGERPRINTS_FILE = self::FILES_DIR . '/resource-fingerprints.json';
    private const RESOURCE_FINGERPRINTS_LOCK_FILE = self::FILES_DIR . '/resource-fingerprints.lock';
    private const RESOURCE_FINGERPRINTS_BACKUP_FILE = self::FILES_DIR . '/resource-fingerprints.json.backup';
    private const RESOURCE_FINGERPRINTS_PREVIOUS_FILE = self::FILES_DIR . '/resource-fingerprints.json.previous';
    private const LEGACY_UPLOAD_MIGRATION_MARKER = self::FILES_DIR . '/.legacy-upload-names-migrated';
    private const LEGACY_UPLOAD_FILENAMES = [
        'favicon.ico'                => 'sample-icon.ico',
        'logo-G-100.png'             => 'sample-logo-mark.png',
        'logo-GLPI-100.png'           => 'sample-logo-horizontal.png',
        'logo-GLPI-250.png'           => 'sample-logo-login.png',
        'logo-G-100-black.png'        => 'sample-logo-mark-dark.png',
        'logo-G-100-white.png'        => 'sample-logo-mark-light.png',
        'logo-GLPI-100-black.png'     => 'sample-logo-horizontal-dark.png',
        'logo-GLPI-100-white.png'     => 'sample-logo-horizontal-light.png',
        'logo-GLPI-250-black.png'     => 'sample-logo-login-dark.png',
        'logo-GLPI-250-white.png'     => 'sample-logo-login-light.png',
    ];

    private const DEFAULT_CONFIG = [
        'title'       => 'GLPI',
        'login'       => '0',
        'theme_logos' => '0',
        'show_logos'  => '0',
        'favicon'     => '0',
    ];

    private const RESOURCE_DEFINITIONS = [
        'background' => [
            'filename'       => 'background.jpg',
            'default'        => 'background.jpg',
            'extensions'     => ['jpg', 'jpeg'],
            'mime'           => 'image/jpeg',
            'max_size'       => 5 * 1024 * 1024,
            'min_dimensions' => [1920, 1080],
        ],
        'favicon' => [
            'filename'       => 'sample-icon.ico',
            'default'        => 'sample-icon.ico',
            'extensions'     => ['ico'],
            'mime'           => null,
            'max_size'       => 512 * 1024,
            'min_dimensions' => null,
        ],
        'logo_s' => [
            'filename'       => 'sample-logo-mark.png',
            'default'        => 'sample-logo-mark.png',
            'extensions'     => ['png'],
            'mime'            => 'image/png',
            'max_size'       => 1 * 1024 * 1024,
            'min_dimensions' => [40, 40],
        ],
        'logo_m' => [
            'filename'       => 'sample-logo-horizontal.png',
            'default'        => 'sample-logo-horizontal.png',
            'extensions'     => ['png'],
            'mime'            => 'image/png',
            'max_size'       => 1 * 1024 * 1024,
            'min_dimensions' => [100, 55],
        ],
        'logo_l' => [
            'filename'       => 'sample-logo-login.png',
            'default'        => 'sample-logo-login.png',
            'extensions'     => ['png'],
            'mime'            => 'image/png',
            'max_size'       => 1 * 1024 * 1024,
            'min_dimensions' => [220, 130],
        ],
        'logo_s_black' => [
            'filename'       => 'sample-logo-mark-dark.png',
            'default'        => 'sample-logo-mark-dark.png',
            'extensions'     => ['png'],
            'mime'            => 'image/png',
            'max_size'       => 1 * 1024 * 1024,
            'min_dimensions' => [40, 40],
        ],
        'logo_s_white' => [
            'filename'       => 'sample-logo-mark-light.png',
            'default'        => 'sample-logo-mark-light.png',
            'extensions'     => ['png'],
            'mime'            => 'image/png',
            'max_size'       => 1 * 1024 * 1024,
            'min_dimensions' => [40, 40],
        ],
        'logo_m_black' => [
            'filename'       => 'sample-logo-horizontal-dark.png',
            'default'        => 'sample-logo-horizontal-dark.png',
            'extensions'     => ['png'],
            'mime'            => 'image/png',
            'max_size'       => 1 * 1024 * 1024,
            'min_dimensions' => [100, 55],
        ],
        'logo_m_white' => [
            'filename'       => 'sample-logo-horizontal-light.png',
            'default'        => 'sample-logo-horizontal-light.png',
            'extensions'     => ['png'],
            'mime'            => 'image/png',
            'max_size'       => 1 * 1024 * 1024,
            'min_dimensions' => [100, 55],
        ],
        'logo_l_black' => [
            'filename'       => 'sample-logo-login-dark.png',
            'default'        => 'sample-logo-login-dark.png',
            'extensions'     => ['png'],
            'mime'            => 'image/png',
            'max_size'       => 1 * 1024 * 1024,
            'min_dimensions' => [220, 130],
        ],
        'logo_l_white' => [
            'filename'       => 'sample-logo-login-light.png',
            'default'        => 'sample-logo-login-light.png',
            'extensions'     => ['png'],
            'mime'            => 'image/png',
            'max_size'       => 1 * 1024 * 1024,
            'min_dimensions' => [220, 130],
        ],
    ];

    /** @var array{title: string, login: string, theme_logos: string, show_logos: string, favicon: string}|null */
    private static ?array $configCache = null;

    /** @var array<string, array{file: string, fingerprint: string}|null> */
    private static array $resourceSnapshotCache = [];

    private static function resetCache(): void
    {
        self::$configCache = null;
        self::$resourceSnapshotCache = [];
    }

    public static function getResourceDir(): string
    {
        $pluginDir = \Plugin::getPhpDir('mod');
        if (!is_string($pluginDir) || $pluginDir === '') {
            throw new \RuntimeException('Unable to resolve the UI Branding plugin directory.');
        }

        return rtrim($pluginDir, '/') . '/resources/images';
    }

    private static function getResourceRootDir(): string
    {
        return dirname(self::getResourceDir());
    }

    /**
     * @return array<string, array{default: string, current: string, accept: list<string>}>
     */
    public static function getImageResources(): array
    {
        $resources = [];

        $resourceDir = self::getResourceDir();
        foreach (self::RESOURCE_DEFINITIONS as $name => $definition) {
            $resources[$name] = [
                'default' => $resourceDir . '/' . $definition['default'],
                'current' => self::UPLOADS_DIR . '/' . $definition['filename'],
                'accept'  => $definition['extensions'],
            ];
        }

        return $resources;
    }

    public static function isValidResourceKey(string $resourceName): bool
    {
        return isset(self::RESOURCE_DEFINITIONS[$resourceName]);
    }

    public static function getResourceMimeType(string $resourceName): string
    {
        if (!self::isValidResourceKey($resourceName)) {
            throw new \InvalidArgumentException('Invalid resource.');
        }

        return self::RESOURCE_DEFINITIONS[$resourceName]['mime'] ?? 'image/x-icon';
    }

    private static function hasMinimumImageDimensions(string $resourceName, string $path): bool
    {
        $definition = self::RESOURCE_DEFINITIONS[$resourceName];
        $minimum = $definition['min_dimensions'] ?? null;
        if ($minimum === null) {
            return true;
        }

        $imageInfo = @getimagesize($path);
        if (
            !is_array($imageInfo)
            || (int) $imageInfo[0] < $minimum[0]
            || (int) $imageInfo[1] < $minimum[1]
        ) {
            return false;
        }

        $expectedType = match ($definition['mime'] ?? null) {
            'image/png' => IMAGETYPE_PNG,
            'image/jpeg' => IMAGETYPE_JPEG,
            default => null,
        };

        return $expectedType === null || $imageInfo[2] === $expectedType;
    }

    public static function getCurrentResourceFile(string $resourceName): ?string
    {
        $snapshot = self::getResourceSnapshot($resourceName);

        return $snapshot['file'] ?? null;
    }

    public static function getResourceVersion(string $resourceName): string
    {
        $file = self::getCurrentResourceFile($resourceName);
        if ($file === null) {
            return '0';
        }

        return (string) ((int) @filemtime($file));
    }

    /**
     * Generate a content-addressed filename for an uploaded resource.
     *
     * Published files are immutable: a new upload never overwrites the file
     * currently referenced by the manifest. The manifest update is therefore
     * the single publication point for the file and its fingerprint.
     */
    private static function getVersionedResourceFilename(string $resourceName, string $sha256): string
    {
        $filename = self::RESOURCE_DEFINITIONS[$resourceName]['filename'];
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        $basename = pathinfo($filename, PATHINFO_FILENAME);

        return sprintf('%s.%s.%s', $basename, $sha256, $extension);
    }

    private static function isValidManifestFilename(string $resourceName, string $filename, string $sha256): bool
    {
        $legacyFilename = self::RESOURCE_DEFINITIONS[$resourceName]['filename'];

        return $filename === $legacyFilename
            || $filename === self::getVersionedResourceFilename($resourceName, $sha256);
    }

    /**
     * Acquire the lock shared by manifest readers, legacy migrations and uploads.
     *
     * @param int<0, 7> $lockType
     * @return resource
     */
    private static function acquireResourceFingerprintLock(int $lockType)
    {
        self::ensureDir(self::FILES_DIR);
        $handle = @fopen(self::RESOURCE_FINGERPRINTS_LOCK_FILE, 'c')
            ?: @fopen(self::RESOURCE_FINGERPRINTS_LOCK_FILE, 'r');
        if ($handle === false || !flock($handle, $lockType)) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            throw new \RuntimeException('Unable to lock branding resource fingerprints.');
        }

        return $handle;
    }

    /**
     * @param resource $handle
     */
    private static function releaseResourceFingerprintLock($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Recover a manifest replacement interrupted between the Windows-safe
     * backup rename and installation of the new manifest. Caller must hold LOCK_EX.
     */
    private static function recoverResourceFingerprintManifest(): void
    {
        if (!is_file(self::RESOURCE_FINGERPRINTS_FILE) && is_file(self::RESOURCE_FINGERPRINTS_BACKUP_FILE)) {
            if (!@rename(self::RESOURCE_FINGERPRINTS_BACKUP_FILE, self::RESOURCE_FINGERPRINTS_FILE)) {
                throw new \RuntimeException('Unable to recover the previous resource fingerprint manifest.');
            }

            return;
        }

        if (is_file(self::RESOURCE_FINGERPRINTS_FILE) && is_file(self::RESOURCE_FINGERPRINTS_BACKUP_FILE)) {
            @unlink(self::RESOURCE_FINGERPRINTS_BACKUP_FILE);
        }

        // Preserve a last-known-good selector separately from the transient Windows rename backup.
        $contents = @file_get_contents(self::RESOURCE_FINGERPRINTS_FILE);
        $decoded = is_string($contents) ? json_decode($contents, true) : null;
        if (is_array($decoded) && self::readResourceFingerprintManifest() !== []) {
            $checkpoint = @tempnam(self::FILES_DIR, '.fingerprints-previous-');
            if ($checkpoint !== false) {
                try {
                    if (@file_put_contents($checkpoint, $contents, LOCK_EX) !== false
                        && @chmod($checkpoint, 0644)
                        && @rename($checkpoint, self::RESOURCE_FINGERPRINTS_PREVIOUS_FILE)) {
                        $checkpoint = '';
                    }
                } finally {
                    if ($checkpoint !== '' && is_file($checkpoint)) {
                        @unlink($checkpoint);
                    }
                }
            }
        }
    }

    /**
     * Read the persisted fingerprints. Callers must hold a shared or exclusive
     * resource-fingerprint lock for the whole read/use operation.
     *
     * @return array<string, array{sha256: string, size: int, mtime: int, file?: string}>
     */
    private static function readResourceFingerprintManifest(?string $manifestPath = null): array
    {
        $manifest = [];
        $manifestPath ??= self::RESOURCE_FINGERPRINTS_FILE;
        if (!is_file($manifestPath)) {
            return $manifest;
        }

        $contents = @file_get_contents($manifestPath);
        $decoded = is_string($contents) ? json_decode($contents, true) : null;
        if (!is_array($decoded)) {
            return $manifest;
        }

        foreach ($decoded as $resourceName => $entry) {
            if (
                !is_string($resourceName)
                || !self::isValidResourceKey($resourceName)
                || !is_array($entry)
                || !isset($entry['sha256'], $entry['size'], $entry['mtime'])
                || !is_string($entry['sha256'])
                || preg_match('/^[a-f0-9]{64}$/D', $entry['sha256']) !== 1
                || !is_int($entry['size'])
                || $entry['size'] <= 0
                || !is_int($entry['mtime'])
                || $entry['mtime'] < 0
            ) {
                continue;
            }

            $normalized = [
                'sha256' => $entry['sha256'],
                'size' => $entry['size'],
                'mtime' => $entry['mtime'],
            ];

            if (isset($entry['file'])) {
                if (
                    !is_string($entry['file'])
                    || !self::isValidManifestFilename($resourceName, $entry['file'], $entry['sha256'])
                ) {
                    continue;
                }

                $normalized['file'] = $entry['file'];
            }

            $manifest[$resourceName] = $normalized;
        }

        return $manifest;
    }

    /**
     * Persist the manifest using a same-directory temporary file and a recoverable
     * backup rename for Windows. Caller must hold LOCK_EX.
     *
     * @param array<string, array{sha256: string, size: int, mtime: int, file?: string}> $manifest
     */
    private static function writeResourceFingerprintManifest(array $manifest): void
    {
        $normalized = [];
        foreach ($manifest as $resourceName => $entry) {
            if (
                !is_string($resourceName)
                || !self::isValidResourceKey($resourceName)
                || !is_array($entry)
                || !isset($entry['sha256'], $entry['size'], $entry['mtime'])
                || !is_string($entry['sha256'])
                || preg_match('/^[a-f0-9]{64}$/D', $entry['sha256']) !== 1
                || !is_int($entry['size'])
                || $entry['size'] <= 0
                || !is_int($entry['mtime'])
                || $entry['mtime'] < 0
            ) {
                continue;
            }

            $normalizedEntry = [
                'sha256' => $entry['sha256'],
                'size' => $entry['size'],
                'mtime' => $entry['mtime'],
            ];

            if (isset($entry['file'])) {
                if (
                    !is_string($entry['file'])
                    || !self::isValidManifestFilename($resourceName, $entry['file'], $entry['sha256'])
                ) {
                    continue;
                }

                $normalizedEntry['file'] = $entry['file'];
            }

            $normalized[$resourceName] = $normalizedEntry;
        }

        $contents = json_encode($normalized, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($contents)) {
            throw new \RuntimeException('Unable to encode resource fingerprint metadata.');
        }

        self::ensureDir(self::FILES_DIR);
        $temporaryFile = tempnam(self::FILES_DIR, '.fingerprints-');
        if ($temporaryFile === false) {
            throw new \RuntimeException('Unable to create temporary resource fingerprint metadata.');
        }

        try {
            if (file_put_contents($temporaryFile, $contents . "\n", LOCK_EX) === false) {
                throw new \RuntimeException('Unable to write resource fingerprint metadata.');
            }
            if (!@chmod($temporaryFile, 0644)) {
                throw new \RuntimeException('Unable to set resource fingerprint metadata permissions.');
            }

            if (is_file(self::RESOURCE_FINGERPRINTS_BACKUP_FILE)) {
                if (!is_file(self::RESOURCE_FINGERPRINTS_FILE)) {
                    throw new \RuntimeException('A previous resource fingerprint transaction requires recovery.');
                }
                if (!@unlink(self::RESOURCE_FINGERPRINTS_BACKUP_FILE)) {
                    throw new \RuntimeException('Unable to clear the previous resource fingerprint backup.');
                }
            }

            $hadPreviousFile = is_file(self::RESOURCE_FINGERPRINTS_FILE);
            if (
                $hadPreviousFile
                && !rename(self::RESOURCE_FINGERPRINTS_FILE, self::RESOURCE_FINGERPRINTS_BACKUP_FILE)
            ) {
                throw new \RuntimeException('Unable to back up resource fingerprint metadata.');
            }

            if (!rename($temporaryFile, self::RESOURCE_FINGERPRINTS_FILE)) {
                if (
                    $hadPreviousFile
                    && is_file(self::RESOURCE_FINGERPRINTS_BACKUP_FILE)
                    && !is_file(self::RESOURCE_FINGERPRINTS_FILE)
                ) {
                    @rename(self::RESOURCE_FINGERPRINTS_BACKUP_FILE, self::RESOURCE_FINGERPRINTS_FILE);
                }

                throw new \RuntimeException('Unable to replace resource fingerprint metadata.');
            }

            if (is_file(self::RESOURCE_FINGERPRINTS_BACKUP_FILE)) {
                @unlink(self::RESOURCE_FINGERPRINTS_BACKUP_FILE);
            }
        } finally {
            if (is_file($temporaryFile)) {
                @unlink($temporaryFile);
            }
        }
    }

    /**
     * Resolve the currently published or legacy uploaded file from the manifest.
     *
     * @param array{default: string, current: string, accept: list<string>} $resource
     * @param array{sha256: string, size: int, mtime: int, file?: string}|null $entry
     */
    private static function getUploadedResourcePath(array $resource, ?array $entry, string $resourceName): ?string
    {
        if (is_array($entry) && isset($entry['file'])) {
            $publishedPath = self::UPLOADS_DIR . '/' . $entry['file'];
            if (
                is_file($publishedPath)
                && is_readable($publishedPath)
                && self::hasMinimumImageDimensions($resourceName, $publishedPath)
            ) {
                return $publishedPath;
            }
        }

        if (
            (!is_array($entry) || !isset($entry['file']))
            && is_file($resource['current'])
            && is_readable($resource['current'])
            && self::hasMinimumImageDimensions($resourceName, $resource['current'])
        ) {
            return $resource['current'];
        }

        return null;
    }

    /**
     * Publish a legacy upload at its content-addressed path without exposing a
     * partially copied destination. The temporary file lives on the same
     * filesystem so the final rename is atomic.
     */
    private static function publishLegacyResourceCopy(
        string $sourcePath,
        string $versionedPath,
        string $expectedHash,
    ): bool {
        $uploadsDirectory = dirname($versionedPath);
        $canonicalUploadsDirectory = realpath($uploadsDirectory);
        if (!is_string($canonicalUploadsDirectory)) {
            return false;
        }

        // The caller holds LOCK_EX, so migration staging files here are orphaned.
        foreach (glob($uploadsDirectory . '/.resource-migration-*') ?: [] as $orphan) {
            if (is_file($orphan) || is_link($orphan)) {
                @unlink($orphan);
            }
        }

        $temporaryPath = @tempnam($uploadsDirectory, '.resource-migration-');
        $temporaryDirectory = is_string($temporaryPath) ? realpath(dirname($temporaryPath)) : false;
        if (
            $temporaryPath === false
            || !is_string($temporaryDirectory)
            || $temporaryDirectory !== $canonicalUploadsDirectory
        ) {
            if (is_string($temporaryPath) && is_file($temporaryPath)) {
                @unlink($temporaryPath);
            }

            return false;
        }

        try {
            if (!@copy($sourcePath, $temporaryPath)) {
                return false;
            }

            $temporaryHash = @hash_file('sha256', $temporaryPath);
            if (!is_string($temporaryHash) || !hash_equals($expectedHash, $temporaryHash)) {
                return false;
            }

            if (!@chmod($temporaryPath, 0644)) {
                return false;
            }

            if (is_file($versionedPath)) {
                $existingHash = @hash_file('sha256', $versionedPath);
                if (is_string($existingHash) && hash_equals($expectedHash, $existingHash)) {
                    return true;
                }

                // A prior interrupted migration may have left a partial file
                // at this deterministic path. It is not a valid published asset.
                if (!@unlink($versionedPath)) {
                    return false;
                }
            }

            if (!@rename($temporaryPath, $versionedPath)) {
                // Another publisher may have completed the same immutable copy.
                $publishedHash = is_file($versionedPath)
                    ? @hash_file('sha256', $versionedPath)
                    : false;

                return is_string($publishedHash) && hash_equals($expectedHash, $publishedHash);
            }

            clearstatcache(true, $versionedPath);
            $publishedHash = @hash_file('sha256', $versionedPath);

            return is_string($publishedHash) && hash_equals($expectedHash, $publishedHash);
        } finally {
            if (is_file($temporaryPath)) {
                @unlink($temporaryPath);
            }
        }
    }

    /**
     * Build a file/fingerprint pair while the caller holds the manifest lock.
     *
     * Legacy manifest entries are deliberately rehashed and migrated to a
     * content-addressed filename. Only entries that point to the expected
     * content-addressed file can use the inexpensive size/mtime check.
     *
     * @param array<string, array{sha256: string, size: int, mtime: int, file?: string}> $manifest
     * @param bool $allowMigration True only while holding LOCK_EX.
     * @param bool $requiresExclusive Set when a shared reader must retry with LOCK_EX.
     * @return array{file: string, fingerprint: string}|null
     */
    private static function buildResourceSnapshot(
        string $resourceName,
        array $manifest,
        bool $allowMigration,
        bool &$requiresExclusive,
    ): ?array {
        $requiresExclusive = false;
        $resource = self::getImageResources()[$resourceName];
        $entry = $manifest[$resourceName] ?? null;
        $uploadedPath = self::getUploadedResourcePath($resource, $entry, $resourceName);

        if ($uploadedPath !== null) {
            clearstatcache(true, $uploadedPath);
            $size = @filesize($uploadedPath);
            $mtime = @filemtime($uploadedPath);
            $expectedVersionedFile = is_array($entry)
                ? self::getVersionedResourceFilename($resourceName, $entry['sha256'])
                : null;

            if (
                is_array($entry)
                && is_string($expectedVersionedFile)
                && isset($entry['file'])
                && $entry['file'] === $expectedVersionedFile
                && basename($uploadedPath) === $expectedVersionedFile
                && is_int($size)
                && is_int($mtime)
                && $entry['size'] === $size
                && $entry['mtime'] === $mtime
            ) {
                return [
                    'file' => $uploadedPath,
                    'fingerprint' => $entry['sha256'],
                ];
            }

            if (!$allowMigration) {
                $requiresExclusive = true;

                return null;
            }

            $hash = @hash_file('sha256', $uploadedPath);
            if (!is_string($hash) || !is_int($size) || $size <= 0 || !is_int($mtime) || $mtime < 0) {
                return [
                    'file' => $uploadedPath,
                    'fingerprint' => (string) ((int) $mtime),
                ];
            }

            $versionedFilename = self::getVersionedResourceFilename($resourceName, $hash);
            $versionedPath = self::UPLOADS_DIR . '/' . $versionedFilename;
            if (
                $uploadedPath !== $versionedPath
                && !self::publishLegacyResourceCopy($uploadedPath, $versionedPath, $hash)
            ) {
                // Keep serving the intact legacy source when staging or publishing
                // the immutable copy is temporarily unavailable.
                return [
                    'file' => $uploadedPath,
                    'fingerprint' => $hash,
                ];
            }

            clearstatcache(true, $versionedPath);
            $publishedSize = @filesize($versionedPath);
            $publishedMtime = @filemtime($versionedPath);
            if (
                !is_int($publishedSize)
                || $publishedSize <= 0
                || !is_int($publishedMtime)
                || @hash_file('sha256', $versionedPath) !== $hash
            ) {
                throw new \RuntimeException('Unable to verify the immutable branding asset.');
            }

            $manifest[$resourceName] = [
                'sha256' => $hash,
                'size' => $publishedSize,
                'mtime' => $publishedMtime,
                'file' => $versionedFilename,
            ];

            try {
                self::writeResourceFingerprintManifest($manifest);
            } catch (\Throwable $exception) {
                error_log(sprintf(
                    'UI Branding: unable to persist legacy resource fingerprint: %s',
                    $exception->getMessage(),
                ));
            }

            return [
                'file' => $versionedPath,
                'fingerprint' => $hash,
            ];
        }

        $defaultPath = $resource['default'];
        if (
            is_file($defaultPath)
            && is_readable($defaultPath)
            && self::hasMinimumImageDimensions($resourceName, $defaultPath)
        ) {
            $version = defined('PLUGIN_MOD_VERSION') ? PLUGIN_MOD_VERSION : '0';

            return [
                'file' => $defaultPath,
                'fingerprint' => hash(
                    'sha256',
                    'ui-branding-default:' . $version . ':' . basename($defaultPath),
                ),
            ];
        }

        return null;
    }

    /**
     * Resolve an asset without creating a lock file or mutating persistent data.
     * This keeps public assets available on installations whose data directory
     * is readable but temporarily not writable. Legacy assets are hashed in place
     * and migration is deferred until a later request can obtain LOCK_EX.
     *
     * @return array{file: string, fingerprint: string}|null
     */
    private static function getReadOnlyResourceSnapshot(string $resourceName): ?array
    {
        $manifestPath = is_file(self::RESOURCE_FINGERPRINTS_FILE)
            ? self::RESOURCE_FINGERPRINTS_FILE
            : self::RESOURCE_FINGERPRINTS_BACKUP_FILE;
        $manifest = self::readResourceFingerprintManifest($manifestPath);
        if ($manifest === []) {
            $manifest = self::readResourceFingerprintManifest(self::RESOURCE_FINGERPRINTS_BACKUP_FILE);
        }
        if ($manifest === []) {
            $manifest = self::readResourceFingerprintManifest(self::RESOURCE_FINGERPRINTS_PREVIOUS_FILE);
        }

        $resource = self::getImageResources()[$resourceName];
        $entry = $manifest[$resourceName] ?? null;

        if (is_array($entry) && isset($entry['file'])) {
            $publishedPath = self::UPLOADS_DIR . '/' . $entry['file'];
            if (
                is_file($publishedPath)
                && is_readable($publishedPath)
                && self::hasMinimumImageDimensions($resourceName, $publishedPath)
            ) {
                clearstatcache(true, $publishedPath);
                $size = @filesize($publishedPath);
                $mtime = @filemtime($publishedPath);
                $isContentAddressed = $entry['file'] === self::getVersionedResourceFilename(
                    $resourceName,
                    $entry['sha256'],
                );

                if (
                    $isContentAddressed
                    && is_int($size)
                    && is_int($mtime)
                    && $entry['size'] === $size
                    && $entry['mtime'] === $mtime
                ) {
                    return [
                        'file' => $publishedPath,
                        'fingerprint' => $entry['sha256'],
                    ];
                }

                $actualHash = @hash_file('sha256', $publishedPath);
                if (
                    is_string($actualHash)
                    && (!$isContentAddressed || hash_equals($entry['sha256'], $actualHash))
                ) {
                    return [
                        'file' => $publishedPath,
                        'fingerprint' => $actualHash,
                    ];
                }
            }
        }

        $legacyPath = $resource['current'];
        if (
            (!is_array($entry) || !isset($entry['file']))
            && is_file($legacyPath)
            && is_readable($legacyPath)
            && self::hasMinimumImageDimensions($resourceName, $legacyPath)
        ) {
            $legacyHash = @hash_file('sha256', $legacyPath);
            if (is_string($legacyHash)) {
                return [
                    'file' => $legacyPath,
                    'fingerprint' => $legacyHash,
                ];
            }
        }

        $defaultPath = $resource['default'];
        if (
            is_file($defaultPath)
            && is_readable($defaultPath)
            && self::hasMinimumImageDimensions($resourceName, $defaultPath)
        ) {
            $version = defined('PLUGIN_MOD_VERSION') ? PLUGIN_MOD_VERSION : '0';

            return [
                'file' => $defaultPath,
                'fingerprint' => hash(
                    'sha256',
                    'ui-branding-default:' . $version . ':' . basename($defaultPath),
                ),
            ];
        }

        return null;
    }

    /**
     * Return the selected file and its matching fingerprint from one manifest
     * generation. The returned file is immutable once it is published.
     *
     * @return array{file: string, fingerprint: string}|null
     */
    public static function getResourceSnapshot(string $resourceName): ?array
    {
        if (!self::isValidResourceKey($resourceName)) {
            return null;
        }

        if (array_key_exists($resourceName, self::$resourceSnapshotCache)) {
            return self::$resourceSnapshotCache[$resourceName];
        }

        $requiresExclusive = false;
        try {
            $lock = self::acquireResourceFingerprintLock(LOCK_SH);
        } catch (\RuntimeException) {
            $snapshot = self::getReadOnlyResourceSnapshot($resourceName);
            self::$resourceSnapshotCache[$resourceName] = $snapshot;

            return $snapshot;
        }

        try {
            if (
                !is_file(self::RESOURCE_FINGERPRINTS_FILE)
                && is_file(self::RESOURCE_FINGERPRINTS_BACKUP_FILE)
            ) {
                $requiresExclusive = true;
            } else {
                $manifest = self::readResourceFingerprintManifest();
                $snapshot = self::buildResourceSnapshot(
                    $resourceName,
                    $manifest,
                    false,
                    $requiresExclusive,
                );

                if (!$requiresExclusive) {
                    self::$resourceSnapshotCache[$resourceName] = $snapshot;

                    return $snapshot;
                }
            }
        } finally {
            self::releaseResourceFingerprintLock($lock);
        }

        try {
            $lock = self::acquireResourceFingerprintLock(LOCK_EX);
        } catch (\RuntimeException) {
            $snapshot = self::getReadOnlyResourceSnapshot($resourceName);
            self::$resourceSnapshotCache[$resourceName] = $snapshot;

            return $snapshot;
        }

        try {
            self::recoverResourceFingerprintManifest();
            $manifest = self::readResourceFingerprintManifest();
            $requiresExclusive = false;
            $snapshot = self::buildResourceSnapshot(
                $resourceName,
                $manifest,
                true,
                $requiresExclusive,
            );

            self::$resourceSnapshotCache[$resourceName] = $snapshot;

            return $snapshot;
        } finally {
            self::releaseResourceFingerprintLock($lock);
        }
    }

    /**
     * Return the stable fingerprint associated with the selected resource file.
     */
    public static function getResourceFingerprint(string $resourceName): string
    {
        $snapshot = self::getResourceSnapshot($resourceName);

        return $snapshot['fingerprint'] ?? '0';
    }

    /**
     * Publish a staged upload under its SHA-256-derived filename without
     * replacing an asset that may still be serving an in-flight response.
     *
     * @return array{sha256: string, size: int, mtime: int, file: string}
     */
    private static function publishStagedResource(
        string $resourceName,
        string $stagedPath,
        string $sha256,
    ): array {
        $filename = self::getVersionedResourceFilename($resourceName, $sha256);
        $destination = self::UPLOADS_DIR . '/' . $filename;

        if (is_file($destination)) {
            if (@hash_file('sha256', $destination) !== $sha256) {
                throw new \RuntimeException('A content-addressed branding asset does not match its filename.');
            }

            @unlink($stagedPath);
        } else {
            if (!rename($stagedPath, $destination)) {
                throw new \RuntimeException(sprintf('Unable to publish uploaded resource "%s".', $resourceName));
            }

            if (@hash_file('sha256', $destination) !== $sha256) {
                throw new \RuntimeException(sprintf('Published resource "%s" failed its SHA-256 verification.', $resourceName));
            }
        }

        clearstatcache(true, $destination);
        $size = @filesize($destination);
        $mtime = @filemtime($destination);
        if (!is_int($size) || $size <= 0 || !is_int($mtime) || $mtime < 0) {
            throw new \RuntimeException(sprintf('Unable to inspect published resource "%s".', $resourceName));
        }

        return [
            'sha256' => $sha256,
            'size' => $size,
            'mtime' => $mtime,
            'file' => $filename,
        ];
    }

    /**
     * Return a stable fingerprint for the generated branding stylesheet.
     *
     * The fingerprint changes only when the plugin version, CSS-affecting
     * configuration, or resources referenced by the stylesheet change.
     */
    public static function getBrandingCssFingerprint(): string
    {
        $config = self::readConfigFile();

        $payload = [
            'plugin' => defined('PLUGIN_MOD_VERSION') ? PLUGIN_MOD_VERSION : '0',
            'login' => $config['login'],
            'show_logos' => $config['show_logos'],
            'theme_logos' => $config['theme_logos'],
            'resources' => [],
        ];

        if ($config['show_logos'] === '1') {
            $resourceNames = $config['theme_logos'] === '1'
                ? [
                    'logo_s_black', 'logo_s_white',
                    'logo_m_black', 'logo_m_white',
                    'logo_l_black', 'logo_l_white',
                ]
                : ['logo_s', 'logo_m', 'logo_l'];

            foreach ($resourceNames as $resourceName) {
                $payload['resources'][$resourceName] = self::getResourceFingerprint($resourceName);
            }
        }

        if ($config['login'] === '1') {
            $payload['resources']['background'] = self::getResourceFingerprint('background');
        }

        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded)) {
            return '0';
        }

        return substr(hash('sha256', $encoded), 0, 16);
    }

    private static function ensureDir(string $dir): void
    {
        if (is_dir($dir)) {
            return;
        }

        if (!mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException(sprintf('Unable to create directory: %s', $dir));
        }
    }

    /**
     * @param array<string, mixed> $values
     * @return array{title: string, login: string, theme_logos: string, show_logos: string, favicon: string}
     */
    private static function normalizeConfig(array $values): array
    {
        return [
            'title'       => self::sanitizeTitle($values['title'] ?? self::DEFAULT_CONFIG['title']),
            'login'       => self::toFlag($values['login'] ?? '0'),
            'theme_logos' => self::toFlag($values['theme_logos'] ?? '0'),
            'show_logos'  => self::toFlag($values['show_logos'] ?? '0'),
            'favicon'     => self::toFlag($values['favicon'] ?? '0'),
        ];
    }

    private static function sanitizeTitle(mixed $title): string
    {
        $title = trim(strip_tags((string) $title));
        $title = preg_replace('/[\x00-\x1F\x7F]/u', '', $title) ?? '';

        return mb_substr($title, 0, 255);
    }

    private static function toFlag(mixed $value): string
    {
        return (string) $value === '1' ? '1' : '0';
    }

    /**
     * @return array{title: string, login: string, theme_logos: string, show_logos: string, favicon: string}
     */
    private static function readConfigFile(): array
    {
        if (self::$configCache !== null) {
            return self::$configCache;
        }

        if (!is_file(self::CONFIG_FILE)) {
            return self::DEFAULT_CONFIG;
        }

        $values = @parse_ini_file(self::CONFIG_FILE, false, INI_SCANNER_RAW);
        if (!is_array($values)) {
            return self::DEFAULT_CONFIG;
        }

        // INI_SCANNER_RAW keeps the backslashes added by writeConfigFile().
        if (isset($values['title'])) {
            $values['title'] = stripslashes((string) $values['title']);
        }

        return self::$configCache = self::normalizeConfig($values);
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function writeConfigFile(array $values): void
    {
        self::ensureDir(self::FILES_DIR);
        $values = self::normalizeConfig($values);

        $content = sprintf(
            "title=\"%s\"\nlogin=\"%s\"\ntheme_logos=\"%s\"\nshow_logos=\"%s\"\nfavicon=\"%s\"\n",
            str_replace(['\\', '"'], ['\\\\', '\\"'], $values['title']),
            $values['login'],
            $values['theme_logos'],
            $values['show_logos'],
            $values['favicon'],
        );

        $tempFile = tempnam(self::FILES_DIR, 'mod_');
        if ($tempFile === false) {
            throw new \RuntimeException('Unable to create temporary configuration file.');
        }

        $backupFile = self::CONFIG_FILE . '.backup-' . bin2hex(random_bytes(6));
        $hadPreviousFile = is_file(self::CONFIG_FILE);

        try {
            if (file_put_contents($tempFile, $content, LOCK_EX) === false) {
                throw new \RuntimeException('Unable to write plugin configuration.');
            }
            if (!@chmod($tempFile, 0644)) {
                throw new \RuntimeException('Unable to set plugin configuration permissions.');
            }

            // Windows does not consistently allow rename() to overwrite an
            // existing file. Move the old config aside on the same filesystem.
            if ($hadPreviousFile && !rename(self::CONFIG_FILE, $backupFile)) {
                throw new \RuntimeException('Unable to back up existing plugin configuration.');
            }

            if (!rename($tempFile, self::CONFIG_FILE)) {
                if ($hadPreviousFile && is_file($backupFile)) {
                    @rename($backupFile, self::CONFIG_FILE);
                }
                throw new \RuntimeException('Unable to replace plugin configuration.');
            }

            if ($hadPreviousFile && is_file($backupFile)) {
                @unlink($backupFile);
            }
            self::resetCache();
        } finally {
            if (is_file($tempFile)) {
                @unlink($tempFile);
            }
            if (is_file($backupFile) && !is_file(self::CONFIG_FILE)) {
                @rename($backupFile, self::CONFIG_FILE);
            }
        }
    }

    /**
     * @return array{title: string, login: string, theme_logos: string, show_logos: string, favicon: string}
     */
    public static function getConfiguration(): array
    {
        return self::readConfigFile();
    }

    public static function getCurrentTitle(): string
    {
        return self::readConfigFile()['title'];
    }

    public static function isLoginPageModified(): bool
    {
        return self::readConfigFile()['login'] === '1';
    }

    public static function isThemeLogosEnabled(): bool
    {
        return self::readConfigFile()['theme_logos'] === '1';
    }

    public static function isAnyLogoModified(): bool
    {
        return self::readConfigFile()['show_logos'] === '1';
    }

    public static function isFaviconEnabled(): bool
    {
        return self::readConfigFile()['favicon'] === '1';
    }

    /**
     * Preserve uploads made by the previous UI Branding builds.
     *
     * Earlier builds stored administrator images in the same persistent
     * uploads directory but used GLPI-derived filenames. Copy them to the
     * current neutral resource names without deleting the originals or
     * overwriting files already uploaded using the new names.
     *
     * This method is idempotent and runs from the GLPI install/update hook.
     */
    private static function migrateLegacyUploadedResources(): void
    {
        if (is_file(self::LEGACY_UPLOAD_MIGRATION_MARKER)) {
            return;
        }

        foreach (self::LEGACY_UPLOAD_FILENAMES as $legacyName => $currentName) {
            $legacyPath = self::UPLOADS_DIR . '/' . $legacyName;
            $currentPath = self::UPLOADS_DIR . '/' . $currentName;

            if (!is_file($legacyPath) || is_file($currentPath)) {
                continue;
            }

            if (!is_readable($legacyPath) || !@copy($legacyPath, $currentPath)) {
                throw new \RuntimeException(
                    sprintf('Unable to preserve legacy branding upload "%s".', $legacyName),
                );
            }
        }

        // Write the marker only after all copy operations complete. If one
        // copy fails, the next install/update attempt can safely retry.
        $temporaryMarker = tempnam(self::FILES_DIR, '.migration-');
        if ($temporaryMarker === false) {
            throw new \RuntimeException('Unable to create the branding migration marker.');
        }

        try {
            if (file_put_contents($temporaryMarker, "legacy-upload-names-v1\n", LOCK_EX) === false) {
                throw new \RuntimeException('Unable to write the branding migration marker.');
            }

            if (!@rename($temporaryMarker, self::LEGACY_UPLOAD_MIGRATION_MARKER)
                && !is_file(self::LEGACY_UPLOAD_MIGRATION_MARKER)
            ) {
                throw new \RuntimeException('Unable to finalize the branding migration marker.');
            }
        } finally {
            if (is_file($temporaryMarker)) {
                @unlink($temporaryMarker);
            }
        }
    }

    public function install(): void
    {
        self::ensureDir(self::FILES_DIR);
        self::ensureDir(self::UPLOADS_DIR);
        self::migrateLegacyUploadedResources();

        // Never rewrite an existing settings.ini during an install/update.
        if (!is_file(self::CONFIG_FILE)) {
            $values = self::DEFAULT_CONFIG;

            $defaultConfig = self::getResourceRootDir() . '/modifiers.ini';
            if (is_file($defaultConfig)) {
                $defaults = @parse_ini_file($defaultConfig, false, INI_SCANNER_RAW);
                if (is_array($defaults)) {
                    $values = array_merge($values, $defaults);
                }
            }

            self::writeConfigFile($values);
        }
    }

    public function uninstall(): void
    {
        // The plugin does not alter GLPI core files. Uninstall only removes
        // plugin-owned persistent data.
        if (is_dir(self::FILES_DIR)) {
            Toolbox::deleteDir(self::FILES_DIR);
        }
    }


    /**
     * Save settings and any uploaded resources as one recoverable operation.
     *
     * All files are validated and staged before existing resources are moved.
     * If replacement or settings persistence fails, previous files are restored.
     *
     * @param array<string, mixed> $values
     * @param array<string, UploadedFile> $uploads
     */
    public function saveConfiguration(array $values, array $uploads = []): void
    {
        self::ensureDir(self::FILES_DIR);
        self::ensureDir(self::UPLOADS_DIR);

        $stagingDir = self::UPLOADS_DIR . '/.staging-' . bin2hex(random_bytes(8));
        if (!mkdir($stagingDir, 0700)) {
            throw new \RuntimeException('Unable to create temporary upload directory.');
        }

        $staged = [];
        $stagedFingerprints = [];
        $previousFingerprintManifest = [];
        $fingerprintManifestUpdated = false;
        $rollbackFailed = false;
        $lock = null;
        $normalized = self::DEFAULT_CONFIG;

        try {
            // Validate every upload before publishing any resource or changing settings.
            foreach ($uploads as $resourceName => $file) {
                if (!is_string($resourceName) || !self::isValidResourceKey($resourceName)) {
                    throw new \InvalidArgumentException('Invalid branding resource.');
                }
                if (!$file instanceof UploadedFile) {
                    throw new \InvalidArgumentException('Invalid uploaded file.');
                }

                self::validateUploadedResource($resourceName, $file);
                $filename = self::RESOURCE_DEFINITIONS[$resourceName]['filename'];
                $stagedPath = $stagingDir . '/' . $filename;
                $file->move($stagingDir, $filename);
                $staged[$resourceName] = $stagedPath;

                $stagedSize = @filesize($stagedPath);
                $stagedHash = @hash_file('sha256', $stagedPath);
                if (!is_int($stagedSize) || $stagedSize <= 0 || !is_string($stagedHash)) {
                    throw new \RuntimeException(sprintf('Unable to fingerprint uploaded resource "%s".', $resourceName));
                }

                $stagedFingerprints[$resourceName] = [
                    'sha256' => $stagedHash,
                ];
            }

            // Serialize the complete publish/configuration transaction. The
            // manifest is re-read only after this exclusive lock is acquired.
            $lock = self::acquireResourceFingerprintLock(LOCK_EX);
            self::recoverResourceFingerprintManifest();
            $previousFingerprintManifest = self::readResourceFingerprintManifest();
            $manifest = $previousFingerprintManifest;

            // Read settings while holding the same lock so concurrent saves do
            // not publish stale manifest snapshots or overwrite each other's values.
            // The in-process cache may predate another worker's committed settings.
            // Reload disk state while holding the transaction lock before merging.
            self::$configCache = null;
            $normalized = self::normalizeConfig(array_merge(self::readConfigFile(), $values));

            foreach ($stagedFingerprints as $resourceName => $fingerprint) {
                $manifest[$resourceName] = self::publishStagedResource(
                    $resourceName,
                    $staged[$resourceName],
                    $fingerprint['sha256'],
                );
            }

            if ($stagedFingerprints !== []) {
                // This atomic manifest switch is the sole publication point:
                // file path and SHA-256 become visible together.
                self::writeResourceFingerprintManifest($manifest);
                $fingerprintManifestUpdated = true;
            }

            self::writeConfigFile($normalized);
        } catch (\Throwable $exception) {
            if ($fingerprintManifestUpdated) {
                try {
                    // New content-addressed files are intentionally retained:
                    // a request may already have opened one before rollback.
                    self::writeResourceFingerprintManifest($previousFingerprintManifest);
                } catch (\Throwable $manifestException) {
                    $rollbackFailed = true;
                    error_log(sprintf(
                        'UI Branding: unable to restore resource fingerprint metadata: %s',
                        $manifestException->getMessage(),
                    ));
                }
            }

            throw $exception;
        } finally {
            if (is_resource($lock)) {
                self::releaseResourceFingerprintLock($lock);
            }

            self::resetCache();
            if (is_dir($stagingDir)) {
                if ($rollbackFailed) {
                    error_log(sprintf('UI Branding: transaction recovery files were left in "%s".', $stagingDir));
                } else {
                    Toolbox::deleteDir($stagingDir);
                }
            }
        }

        global $CFG_GLPI;
        $title = $normalized['title'];
        $CFG_GLPI['app_name'] = $title !== '' ? $title : 'GLPI';
    }

    private static function validateUploadedResource(string $resourceName, UploadedFile $file): void
    {
        if (!$file->isValid()) {
            throw new \RuntimeException(sprintf('The upload for "%s" failed.', $resourceName));
        }

        $definition = self::RESOURCE_DEFINITIONS[$resourceName];
        $extension = strtolower((string) pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION));
        if (!in_array($extension, $definition['extensions'], true)) {
            throw new \RuntimeException(sprintf('Invalid file extension for "%s".', $resourceName));
        }

        $size = $file->getSize();
        if (!is_int($size) || $size <= 0 || $size > $definition['max_size']) {
            throw new \RuntimeException(sprintf('The uploaded "%s" file is empty or exceeds the size limit.', $resourceName));
        }

        $path = $file->getPathname();
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException(sprintf('Unable to read uploaded resource "%s".', $resourceName));
        }

        if ($resourceName === 'favicon') {
            self::validateIcoFile($path);
            return;
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!is_string($mime) || $mime !== $definition['mime']) {
            throw new \RuntimeException(sprintf('The uploaded "%s" content does not match its file type.', $resourceName));
        }

        $imageInfo = @getimagesize($path);
        $expectedType = $extension === 'png' ? IMAGETYPE_PNG : IMAGETYPE_JPEG;
        if (!is_array($imageInfo) || $imageInfo[2] !== $expectedType) {
            throw new \RuntimeException(sprintf('The uploaded "%s" is not a valid supported image.', $resourceName));
        }

        $width = (int) $imageInfo[0];
        $height = (int) $imageInfo[1];
        if (
            $width < 1
            || $height < 1
            || $width > 8192
            || $height > 8192
            || ($width * $height) > 40000000
        ) {
            throw new \RuntimeException(sprintf('The uploaded "%s" dimensions are outside the allowed limits.', $resourceName));
        }

        $minimum = $definition['min_dimensions'];
        if ($minimum !== null && ($width < $minimum[0] || $height < $minimum[1])) {
            throw new \RuntimeException(sprintf(
                'The "%1$s" image must be at least %2$dx%3$d pixels.',
                $resourceName,
                $minimum[0],
                $minimum[1],
            ));
        }
    }

    /**
     * Validate an ICO directory and its embedded image payloads.
     */
    private static function validateIcoFile(string $path): void
    {
        $data = file_get_contents($path);
        if (!is_string($data) || strlen($data) < 22) {
            throw new \RuntimeException('The favicon is not a valid ICO file.');
        }

        $header = unpack('vreserved/vtype/vcount', substr($data, 0, 6));
        if (
            !is_array($header)
            || $header['reserved'] !== 0
            || $header['type'] !== 1
            || $header['count'] < 1
            || $header['count'] > 64
        ) {
            throw new \RuntimeException('The favicon is not a valid ICO directory.');
        }

        $directoryEnd = 6 + (16 * $header['count']);
        if (strlen($data) < $directoryEnd) {
            throw new \RuntimeException('The favicon ICO directory is truncated.');
        }

        for ($index = 0; $index < $header['count']; $index++) {
            $entryData = substr($data, 6 + (16 * $index), 16);
            $entry = unpack('Cwidth/Cheight/Ccolors/Creserved/vplanes/vbits/Vbytes/Voffset', $entryData);
            if (!is_array($entry)) {
                continue;
            }

            $width = $entry['width'] === 0 ? 256 : $entry['width'];
            $height = $entry['height'] === 0 ? 256 : $entry['height'];
            $offset = $entry['offset'];
            $bytes = $entry['bytes'];

            if (
                $width < 16
                || $height < 16
                || $width > 256
                || $height > 256
                || $bytes < 8
                || $offset < $directoryEnd
                || ($offset + $bytes) > strlen($data)
            ) {
                continue;
            }

            $payload = substr($data, $offset, $bytes);
            $isPng = str_starts_with($payload, "\x89PNG\r\n\x1a\n");
            $dibHeader = unpack('Vsize', substr($payload, 0, 4));
            $isDib = is_array($dibHeader) && in_array($dibHeader['size'], [40, 108, 124], true);

            if ($isPng || $isDib) {
                return;
            }
        }

        throw new \RuntimeException('The favicon does not contain a valid embedded image.');
    }


}
