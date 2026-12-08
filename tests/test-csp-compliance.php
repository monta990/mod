<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$errors = [];
$checkedFiles = [];

$runtimeRoots = [
    $root . '/setup.php',
    $root . '/hook.php',
    $root . '/src',
    $root . '/templates',
    $root . '/public',
];

$collect = static function (string $path) use (&$checkedFiles): void {
    if (is_file($path)) {
        $checkedFiles[] = $path;
        return;
    }
    if (!is_dir($path)) {
        throw new RuntimeException(sprintf('Runtime source path is missing: %s', $path));
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $file) {
        if ($file->isFile() && preg_match('/\.(?:php|twig|js)$/i', $file->getFilename()) === 1) {
            $checkedFiles[] = $file->getPathname();
        }
    }
};

foreach ($runtimeRoots as $runtimeRoot) {
    $collect($runtimeRoot);
}

foreach ($checkedFiles as $path) {
    $content = file_get_contents($path);
    if (!is_string($content)) {
        $errors[] = sprintf('Unable to read runtime source: %s', $path);
        continue;
    }

    $relative = substr($path, strlen($root) + 1);
    $markupSource = str_ends_with($path, '.twig') || str_ends_with($path, '.php');

    if ($markupSource) {
        preg_match_all('/<script\b([^>]*)>/i', $content, $scripts);
        foreach ($scripts[1] as $attributes) {
            if (preg_match('/\bnonce\s*=\s*(["\'])\s*\{\{\s*csp_nonce\(\)\s*\}\}\s*\1/i', $attributes) !== 1) {
                $errors[] = sprintf('%s contains a script tag without GLPI csp_nonce().', $relative);
            }
        }

        if (preg_match('/(?<![\w:-])on[a-z]+\s*=/i', $content) === 1) {
            $errors[] = sprintf('%s contains an inline HTML event handler.', $relative);
        }

        if (preg_match('/\b(?:href|action)\s*=\s*(["\'])\s*javascript:/i', $content) === 1) {
            $errors[] = sprintf('%s contains a javascript: URL.', $relative);
        }
    }

    if (preg_match('/(?:\$|jQuery)\s*\.\s*globalEval\s*\(/i', $content) === 1) {
        $errors[] = sprintf('%s uses globalEval(), which GLPI CSP does not permit.', $relative);
    }

    if (preg_match('/\b(?:addConfirmationOnAction|getConfirmationOnActionScript|showHideDiv|toogle)\s*\(/', $content) === 1
        || preg_match('/\bHtml::link\s*\(/', $content) === 1
        || preg_match('/\bon_change\s*(?:=>|:)/', $content) === 1
        || preg_match('/\bconfirmaction\s*=>/', $content) === 1
        || preg_match('/\bonclick\s*=>/', $content) === 1
    ) {
        $errors[] = sprintf('%s uses a deprecated GLPI inline-handler API.', $relative);
    }
}

require_once $root . '/setup.php';
$versionData = plugin_version_mod();
if (($versionData['csp_compliant'] ?? null) !== true) {
    $errors[] = 'plugin_version_mod() must declare csp_compliant as the boolean true.';
}

if ($errors !== []) {
    fwrite(STDERR, "GLPI CSP compatibility checks failed:\n - " . implode("\n - ", $errors) . "\n");
    exit(1);
}

fwrite(STDOUT, sprintf(
    "GLPI CSP compatibility checks passed for %d runtime files.\n",
    count($checkedFiles),
));
