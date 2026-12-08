<?php

declare(strict_types=1);

/**
 * Return source-level CSP violations in one runtime file.
 *
 * @return list<string>
 */
function findCspViolations(string $content, string $relative, bool $markupSource): array
{
    $violations = [];

    if ($markupSource) {
        preg_match_all('/<script\b([^>]*)>/i', $content, $scripts);
        foreach ($scripts[1] as $attributes) {
            if (preg_match('/\bnonce\s*=\s*(["\'])\s*\{\{\s*csp_nonce\(\)\s*\}\}\s*\1/i', $attributes) !== 1) {
                $violations[] = sprintf('%s contains a script tag without GLPI csp_nonce().', $relative);
            }
        }

        if (preg_match('/(?<![\w:-])on[a-z]+\s*=/i', $content) === 1) {
            $violations[] = sprintf('%s contains an inline HTML event handler.', $relative);
        }

        if (preg_match('/\b(?:href|action)\s*=\s*(["\'])\s*javascript:/i', $content) === 1) {
            $violations[] = sprintf('%s contains a javascript: URL.', $relative);
        }
    }

    if (preg_match('/(?:\$|jQuery)\s*\.\s*globalEval\s*\(/i', $content) === 1) {
        $violations[] = sprintf('%s uses globalEval(), which GLPI CSP does not permit.', $relative);
    }

    // PHP option keys may be bare, single-quoted, or double-quoted.
    $deprecatedOption = '/(?<![A-Za-z0-9_])(?:[\'"])?(?:on_change|confirmaction|onclick)(?:[\'"])?\s*=>/i';
    if (
        preg_match('/\b(?:addConfirmationOnAction|getConfirmationOnActionScript|showHideDiv|toogle)\s*\(/', $content) === 1
        || preg_match('/\bHtml::link\s*\(/', $content) === 1
        || preg_match($deprecatedOption, $content) === 1
    ) {
        $violations[] = sprintf('%s uses a deprecated GLPI inline-handler API or option.', $relative);
    }

    return $violations;
}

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
    $errors = array_merge($errors, findCspViolations($content, $relative, $markupSource));
}

// GLPI 12.0.0 does not provide Twig's csp_nonce() function. Keep scripts out
// of this template and load configuration behavior through ADD_JAVASCRIPT.
// GLPI adds the response nonce to scripts registered through this hook.
$template = file_get_contents($root . '/templates/uibranding.html.twig');
$brandingHooks = file_get_contents($root . '/src/BrandingHooks.php');

if (!is_string($template) || preg_match('/<script\b/i', $template) === 1) {
    $errors[] = 'The configuration Twig template must not embed scripts; use the external hook-loaded script for GLPI 12.0.0 compatibility.';
}
if (
    !is_string($brandingHooks)
    || !str_contains($brandingHooks, 'Hooks::ADD_JAVASCRIPT')
    || !str_contains($brandingHooks, "\$javascript[] = 'uibranding.js';")
    || !is_file($root . '/public/uibranding.js')
) {
    $errors[] = 'Configuration JavaScript must be registered through GLPI Hooks::ADD_JAVASCRIPT.';
}

// Regression fixtures verify quoted and unquoted PHP option syntax.
$invalidOptionFixtures = [
    'quoted on_change option' => "<?php \$options = ['on_change' => 'reloadTab()'];",
    'double-quoted confirmaction option' => "<?php \$options = [\"confirmaction\" => 'confirm()'];",
    'Html::getCheckbox quoted onclick option' => "<?php echo Html::getCheckbox(['onclick' => 'alert(1)']);",
    'unquoted onclick option' => "<?php \$options = [onclick => 'alert(1)'];",
];
foreach ($invalidOptionFixtures as $fixtureName => $fixture) {
    $fixtureViolations = findCspViolations($fixture, $fixtureName, true);
    if (!array_filter($fixtureViolations, static fn (string $violation): bool => str_contains($violation, 'deprecated GLPI inline-handler'))) {
        $errors[] = sprintf('CSP regression fixture was not rejected: %s.', $fixtureName);
    }
}

$validNonceFixture = '<script nonce="{{ csp_nonce() }}">window.example = true;</script>';
if (findCspViolations($validNonceFixture, 'valid nonce fixture', true) !== []) {
    $errors[] = 'The CSP scanner must continue to accept a valid GLPI Twig nonce script.';
}
$validArrayFixture = "<?php echo Html::getCheckbox(['label' => 'Active']);";
if (findCspViolations($validArrayFixture, 'valid PHP array fixture', true) !== []) {
    $errors[] = 'The CSP scanner must not reject ordinary PHP array options.';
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
    "GLPI CSP compatibility checks passed for %d runtime files and all regression fixtures.\n",
    count($checkedFiles),
));
