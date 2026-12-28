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
    public const UPLOAD_RETENTION_SECONDS = 372 * 24 * 60 * 60;
    private const UPLOAD_CLEANUP_INTERVAL_SECONDS = 24 * 60 * 60;
    private const UPLOAD_CLEANUP_MARKER = self::FILES_DIR . '/uploads-cleanup.last-run';
    private const RESOURCE_FINGERPRINTS_LOCK_FILE = self::FILES_DIR . '/resource-fingerprints.lock';
    private const LEGACY_MANAGED_UPLOAD_FILENAMES = [
        'logo-GLPI-100.png',
        'logo-G-100.png',
        'favicon.ico',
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

    /** @var array<string, array{sha256: string, size: int, mtime: int, file: string}>|null */
    private static ?array $resourceManifestCache = null;

    /** Avoid checking the daily maintenance marker more than once per request. */
    private static bool $uploadCleanupChecked = false;

    private static function resetCache(): void
    {
        self::$configCache = null;
        self::$resourceSnapshotCache = [];
        self::$resourceManifestCache = null;
    }

    public static function getResourceDir(): string
    {
        $pluginDir = \Plugin::getPhpDir('mod');
        if (!is_string($pluginDir) || $pluginDir === '') {
            throw new \RuntimeException('Unable to resolve the UI Branding plugin directory.');
        }

        return rtrim($pluginDir, '/') . '/resources/images';
    }

    /**
     * @return array<string, array{default: string, accept: list<string>}>
     */
    public static function getImageResources(): array
    {
        $resources = [];

        $resourceDir = self::getResourceDir();
        foreach (self::RESOURCE_DEFINITIONS as $name => $definition) {
            $resources[$name] = [
                'default' => $resourceDir . '/' . $definition['default'],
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
        return $filename === self::getVersionedResourceFilename($resourceName, $sha256);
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
     * Read the persisted fingerprints. Callers must hold a shared or exclusive
     * resource-fingerprint lock for the whole read/use operation.
     *
     * @return array<string, array{sha256: string, size: int, mtime: int, file: string}>
     */
    private static function readResourceFingerprintManifest(): array
    {
        $manifest = [];
        foreach (ConfigurationStorage::loadResourceManifest() as $resourceName => $entry) {
            if (
                !is_string($resourceName)
                || !self::isValidResourceKey($resourceName)
                || !isset($entry['sha256'], $entry['file'])
                || !is_string($entry['sha256'])
                || preg_match('/^[a-f0-9]{64}$/D', $entry['sha256']) !== 1
                || !is_string($entry['file'])
                || !self::isValidManifestFilename($resourceName, $entry['file'], $entry['sha256'])
            ) {
                continue;
            }

            $manifest[$resourceName] = $entry;
        }

        return $manifest;
    }

    /**
     * Return one SQL manifest snapshot per PHP request. Publishing code must
     * continue using readResourceFingerprintManifest() directly while holding
     * LOCK_EX, then invalidate this cache after publication.
     *
     * @return array<string, array{sha256: string, size: int, mtime: int, file: string}>
     */
    private static function getCachedResourceFingerprintManifest(): array
    {
        return self::$resourceManifestCache ??= self::readResourceFingerprintManifest();
    }

    /**
     * Check whether a filename belongs to a known UI Branding image resource.
     * Arbitrary user files in uploads/ are deliberately outside the cleanup scope.
     */
    private static function isManagedUploadFilename(string $filename): bool
    {
        if (in_array($filename, self::LEGACY_MANAGED_UPLOAD_FILENAMES, true)) {
            return true;
        }

        foreach (self::RESOURCE_DEFINITIONS as $definition) {
            $legacyFilename = $definition['filename'];
            if ($filename === $legacyFilename) {
                return true;
            }

            $basename = preg_quote(pathinfo($legacyFilename, PATHINFO_FILENAME), '/');
            $extension = preg_quote(pathinfo($legacyFilename, PATHINFO_EXTENSION), '/');
            if (preg_match('/^' . $basename . '\\.[a-f0-9]{64}\\.' . $extension . '$/D', $filename) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Record a replaced resource when the SQL selector switches to a different
     * immutable filename. The cache-retention period starts at retirement time.
     *
     * @param array<string, array{sha256: string, size: int, mtime: int, file: string}> $previous
     * @param array<string, array{sha256: string, size: int, mtime: int, file: string}> $current
     */
    private static function recordReplacedUploads(array $previous, array $current): void
    {
        $active = [];
        foreach ($current as $entry) {
            if (isset($entry['file']) && is_string($entry['file'])) {
                $active[$entry['file']] = true;
            }
        }

        $retired = ConfigurationStorage::loadRetiredUploads();
        $now = time();
        $changed = false;
        foreach ($previous as $entry) {
            $filename = $entry['file'] ?? null;
            if (
                !is_string($filename)
                || isset($active[$filename])
                || !self::isManagedUploadFilename($filename)
            ) {
                continue;
            }

            $path = self::UPLOADS_DIR . '/' . $filename;
            if (!is_file($path) || is_link($path) || isset($retired[$filename])) {
                continue;
            }

            $retired[$filename] = $now;
            $changed = true;
        }

        if ($changed) {
            ConfigurationStorage::saveRetiredUploads($retired);
        }
    }

    /**
     * Queue unselected plugin images and delete files whose immutable cache
     * retention window has expired. Active SQL selectors are checked under LOCK_EX.
     *
     * @param int|null $now Optional clock value for deterministic regression tests.
     */
    public static function cleanupRetiredUploads(?int $now = null): int
    {
        return self::runRetiredUploadCleanup($now, false);
    }

    /**
     * Run cleanup opportunistically from the normal GLPI request lifecycle.
     * The marker is checked again under LOCK_EX so concurrent requests do not
     * repeat the daily scan. A failure is logged and retried on a later request.
     */
    public static function maybeCleanupRetiredUploads(): void
    {
        if (self::$uploadCleanupChecked) {
            return;
        }
        self::$uploadCleanupChecked = true;

        try {
            self::runRetiredUploadCleanup(null, true);
        } catch (\Throwable $exception) {
            error_log(
                'UI Branding: opportunistic upload cleanup was skipped and will be retried: '
                . $exception->getMessage(),
            );
        }
    }

    private static function runRetiredUploadCleanup(?int $now, bool $onlyIfDue): int
    {
        $now ??= time();
        if (!is_dir(self::UPLOADS_DIR) || !is_readable(self::UPLOADS_DIR)) {
            return 0;
        }
        if ($onlyIfDue && !self::isUploadCleanupDue($now)) {
            return 0;
        }

        $lock = self::acquireResourceFingerprintLock(LOCK_EX);

        $deleted = 0;
        $cleanupFailed = false;
        try {
            if ($onlyIfDue && !self::isUploadCleanupDue($now)) {
                return 0;
            }

            $active = [];
            foreach (self::readResourceFingerprintManifest() as $entry) {
                $active[$entry['file']] = true;
            }

            $retired = ConfigurationStorage::loadRetiredUploads();
            $changed = false;
            $entries = @scandir(self::UPLOADS_DIR);
            if (!is_array($entries)) {
                throw new \RuntimeException('Unable to scan uploads directory during retired image cleanup.');
            }

            foreach ($entries as $filename) {
                if (
                    $filename === '.'
                    || $filename === '..'
                    || !self::isManagedUploadFilename($filename)
                ) {
                    continue;
                }

                $path = self::UPLOADS_DIR . '/' . $filename;
                if (is_link($path) || !is_file($path)) {
                    continue;
                }

                if (isset($active[$filename])) {
                    if (isset($retired[$filename])) {
                        unset($retired[$filename]);
                        $changed = true;
                    }
                    continue;
                }

                if (!isset($retired[$filename])) {
                    $retired[$filename] = $now;
                    $changed = true;
                    continue;
                }

                if ($retired[$filename] > $now - self::UPLOAD_RETENTION_SECONDS) {
                    continue;
                }

                if (@unlink($path)) {
                    unset($retired[$filename]);
                    $changed = true;
                    $deleted++;
                } else {
                    error_log(sprintf('UI Branding: retired upload "%s" could not be deleted; cleanup will retry.', $filename));
                    $cleanupFailed = true;
                }
            }

            foreach ($retired as $filename => $_retiredAt) {
                $path = self::UPLOADS_DIR . '/' . $filename;
                if (isset($active[$filename]) || !self::isManagedUploadFilename($filename) || !is_file($path) || is_link($path)) {
                    unset($retired[$filename]);
                    $changed = true;
                }
            }

            if ($changed) {
                ConfigurationStorage::saveRetiredUploads($retired);
            }
            if ($cleanupFailed) {
                throw new \RuntimeException('One or more retired UI Branding images could not be deleted.');
            }
            if ($onlyIfDue) {
                self::markUploadCleanupRun($now);
            }
        } finally {
            self::releaseResourceFingerprintLock($lock);
            self::resetCache();
        }

        return $deleted;
    }

    /**
     * Check the daily marker while the caller holds the exclusive resource lock.
     */
    private static function isUploadCleanupDue(int $now): bool
    {
        clearstatcache(true, self::UPLOAD_CLEANUP_MARKER);
        $lastRun = @filemtime(self::UPLOAD_CLEANUP_MARKER);

        return !is_int($lastRun) || $lastRun <= ($now - self::UPLOAD_CLEANUP_INTERVAL_SECONDS);
    }

    /**
     * Persist the successful cleanup timestamp atomically.
     */
    private static function markUploadCleanupRun(int $now): void
    {
        $temporaryMarker = self::UPLOAD_CLEANUP_MARKER . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (
            @file_put_contents($temporaryMarker, '', LOCK_EX) === false
            || !@touch($temporaryMarker, $now)
            || !@rename($temporaryMarker, self::UPLOAD_CLEANUP_MARKER)
        ) {
            @unlink($temporaryMarker);
            throw new \RuntimeException('Unable to persist the opportunistic upload cleanup timestamp.');
        }
    }

    /**
     * Persist the manifest using a same-directory temporary file and a recoverable
     * backup rename for Windows. Caller must hold LOCK_EX.
     *
     * @param array<string, array{sha256: string, size: int, mtime: int, file: string}> $manifest
     */
    private static function writeResourceFingerprintManifest(array $manifest): void
    {
        $normalized = [];
        foreach ($manifest as $resourceName => $entry) {
            if (
                !is_string($resourceName)
                || !self::isValidResourceKey($resourceName)
                || !is_array($entry)
                || !isset($entry['sha256'], $entry['size'], $entry['mtime'], $entry['file'])
                || !is_string($entry['sha256'])
                || preg_match('/^[a-f0-9]{64}$/D', $entry['sha256']) !== 1
                || !is_int($entry['size'])
                || $entry['size'] <= 0
                || !is_int($entry['mtime'])
                || $entry['mtime'] < 0
                || !is_string($entry['file'])
                || !self::isValidManifestFilename($resourceName, $entry['file'], $entry['sha256'])
            ) {
                continue;
            }

            $normalized[$resourceName] = [
                'sha256' => $entry['sha256'],
                'size' => $entry['size'],
                'mtime' => $entry['mtime'],
                'file' => $entry['file'],
            ];
        }

        ConfigurationStorage::saveResourceManifest($normalized);
    }

    /**
     * Resolve only resources explicitly selected in SQL. Legacy JSON manifests
     * and unversioned upload filenames are deliberately never consulted.
     *
     * @param array<string, array{sha256: string, size: int, mtime: int, file: string}> $manifest
     * @return array{file: string, fingerprint: string}|null
     */
    private static function buildResourceSnapshot(string $resourceName, array $manifest): ?array
    {
        $resource = self::getImageResources()[$resourceName];
        $entry = $manifest[$resourceName] ?? null;

        if ($entry !== null) {
            $uploadedPath = self::UPLOADS_DIR . '/' . $entry['file'];
            if (
                is_file($uploadedPath)
                && is_readable($uploadedPath)
                && self::hasMinimumImageDimensions($resourceName, $uploadedPath)
            ) {
                clearstatcache(true, $uploadedPath);
                $size = @filesize($uploadedPath);
                $mtime = @filemtime($uploadedPath);
                $isContentAddressed = $entry['file'] === self::getVersionedResourceFilename(
                    $resourceName,
                    $entry['sha256'],
                );

                if (
                    $isContentAddressed
                    && is_int($size)
                    && $size > 0
                    && is_int($mtime)
                    && $mtime >= 0
                    && $entry['size'] === $size
                    && $entry['mtime'] === $mtime
                ) {
                    return ['file' => $uploadedPath, 'fingerprint' => $entry['sha256']];
                }

                $actualHash = @hash_file('sha256', $uploadedPath);
                if (
                    is_string($actualHash)
                    && hash_equals($entry['sha256'], $actualHash)
                    && is_int($size)
                    && $size > 0
                ) {
                    return ['file' => $uploadedPath, 'fingerprint' => $actualHash];
                }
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
     * Resolve a SQL-selected asset without creating a lock file or mutating
     * persistent data. This path never recovers or imports legacy metadata.
     *
     * @return array{file: string, fingerprint: string}|null
     */
    private static function getReadOnlyResourceSnapshot(string $resourceName): ?array
    {
        return self::buildResourceSnapshot(
            $resourceName,
            self::getCachedResourceFingerprintManifest(),
        );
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

        try {
            $lock = self::acquireResourceFingerprintLock(LOCK_SH);
        } catch (\RuntimeException) {
            $snapshot = self::getReadOnlyResourceSnapshot($resourceName);
            self::$resourceSnapshotCache[$resourceName] = $snapshot;

            return $snapshot;
        }

        try {
            $snapshot = self::buildResourceSnapshot(
                $resourceName,
                self::getCachedResourceFingerprintManifest(),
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
            'title'       => self::sanitizeTitle($values['title'] ?? ConfigurationStorage::DEFAULT_SETTINGS['title']),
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

        return self::$configCache = self::normalizeConfig(
            ConfigurationStorage::load(),
        );
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function writeConfigFile(array $values): void
    {
        ConfigurationStorage::save(self::normalizeConfig($values));
        self::resetCache();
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
     * Retire the former INI file without making activation depend on filesystem
     * cleanup. This release never reads the file, so a failed deletion is safe.
     */
    private static function removeLegacySettingsFile(): void
    {
        $legacyPath = self::FILES_DIR . '/settings.ini';
        if (is_file($legacyPath) && !@unlink($legacyPath)) {
            error_log(
                'UI Branding: obsolete settings.ini could not be removed; it is ignored by this release.',
            );
        }
    }
    /**
     * Retire JSON selector metadata without reading it. Cleanup is best effort
     * for installations with restrictive filesystem ACLs.
     */
    private static function removeLegacyResourceMetadataFiles(): void
    {
        foreach ([
            'resource-fingerprints.json',
            'resource-fingerprints.json.backup',
            'resource-fingerprints.json.previous',
            '.legacy-upload-names-migrated',
        ] as $filename) {
            $path = self::FILES_DIR . '/' . $filename;
            if (is_file($path) && !@unlink($path)) {
                error_log(sprintf(
                    'UI Branding: obsolete metadata file "%s" could not be removed; it is ignored by this release.',
                    $filename,
                ));
            }
        }
    }

    public function install(): void
    {
        self::ensureDir(self::FILES_DIR);
        self::ensureDir(self::UPLOADS_DIR);

        // Serialize the reset with upload readers/writers. Preferences and
        // selectors start clean; existing uploaded bytes are left untouched.
        $lock = self::acquireResourceFingerprintLock(LOCK_EX);
        try {
            ConfigurationStorage::resetSettingsForBreakingRelease();
            self::removeLegacySettingsFile();
            self::removeLegacyResourceMetadataFiles();
        } finally {
            self::releaseResourceFingerprintLock($lock);
        }

        self::resetCache();
        // The first normal GLPI request performs the initial orphan scan.
        // No scheduler or background task is required.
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
        $normalized = ConfigurationStorage::DEFAULT_SETTINGS;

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
            if ($stagedFingerprints !== []) {
                try {
                    self::recordReplacedUploads($previousFingerprintManifest, $manifest);
                } catch (\Throwable $retirementException) {
                    // The next opportunistic cleanup pass can safely discover this orphan later.
                    error_log('UI Branding: unable to queue replaced uploads for cleanup: ' . $retirementException->getMessage());
                }
            }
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
