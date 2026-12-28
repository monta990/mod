<?php

declare(strict_types=1);

namespace GlpiPlugin\Mod;

/**
 * Test-only override: simulate a filesystem that refuses to delete settings.ini.
 *
 * Other unlink operations retain their normal behavior.
 */
function unlink(string $filename): bool
{
    if (basename($filename) === 'settings.ini') {
        return false;
    }

    return \unlink($filename);
}
