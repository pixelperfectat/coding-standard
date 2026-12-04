#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * A module family has one core module. A feature gets its own module only when its code needs a
 * package or Magento module that a shop may not have installed or enabled.
 *
 * - Luma output, the Luma checkout and Hyvä theme templates belong in the core. They need nothing a
 *   shop could be missing, so a "-luma", "-hyva" or "-hyva-theme" module is never allowed.
 * - Code that uses an optional package (Hyvä Checkout, GraphQL, MSI, a third-party module) must
 *   declare that package in `require` or `suggest`. A class extending a missing parent breaks
 *   setup:di:compile, so an undeclared reference is a defect even when CI happens to have it.
 * - A companion, named "<core>-<target>", must declare the optional package that justifies it.
 *
 * Exit 1 on violation. Run from a module root.
 */

$root = rtrim($argv[1] ?? (string)getcwd(), '/');
$composerPath = $root . '/composer.json';
if (!is_file($composerPath)) {
    fwrite(STDERR, "no composer.json at $root\n");
    exit(2);
}
$composer = json_decode((string)file_get_contents($composerPath), true, 512, JSON_THROW_ON_ERROR);
$name = (string)($composer['name'] ?? '');
$declared = array_merge(array_keys($composer['require'] ?? []), array_keys($composer['suggest'] ?? []));

/**
 * Optional packages: a reference pattern (PHP namespace or Magento module name) and the composer
 * packages that satisfy it. Magento's own framework is always present; only the parts a shop can
 * disable are listed.
 */
$optional = [
    'Hyvä Checkout' => [
        'refs' => '#\b(?:Hyva\\\\{1,2}Checkout\\\\|Magewirephp\\\\|Hyva_Checkout\b|Magewirephp_)#',
        'packages' => '#^(?:hyva-themes/magento2-hyva-checkout|magewirephp/magewire)$#',
    ],
    'Hyvä theme module (PHP)' => [
        'refs' => '#\bHyva\\\\{1,2}Theme\\\\#',
        // Hyvä Checkout runs on the Hyvä theme, so declaring it brings the theme module along.
        'packages' => '#^hyva-themes/magento2-(?:theme-module|hyva-checkout)$#',
    ],
    'GraphQL' => [
        'refs' => '#\b(?:Magento\\\\{1,2}(?!Framework\\\\)\w*GraphQl\\\\|Magento_\w*GraphQl\b)#',
        'packages' => '#^magento/module-[a-z0-9-]*graph-ql$#',
    ],
    'MSI' => [
        'refs' => '#\b(?:Magento\\\\{1,2}Inventory\w*\\\\|Magento_Inventory\w*)#',
        'packages' => '#^magento/module-inventory[a-z0-9-]*$#',
    ],
    'Elasticsuite' => [
        'refs' => '#\b(?:Smile\\\\{1,2}Elasticsuite\w*\\\\|Smile_Elasticsuite\w*)#',
        'packages' => '#^smile/elasticsuite#',
    ],
    'Amasty' => [
        'refs' => '#\b(?:Amasty\\\\|Amasty_\w+)#',
        'packages' => '#^amasty/#',
    ],
    'Mageplaza' => [
        'refs' => '#\b(?:Mageplaza\\\\|Mageplaza_\w+)#',
        'packages' => '#^mageplaza/#',
    ],
];

$satisfied = static function (string $packagePattern) use ($declared): bool {
    foreach ($declared as $package) {
        if (preg_match($packagePattern, $package)) {
            return true;
        }
    }
    return false;
};

$violations = [];

// 1. No theme companions.
$repo = preg_replace('#^.*/#', '', $name);
if (preg_match('#-(?:luma|hyva|hyva-theme)$#', (string)$repo)) {
    $violations[] = sprintf(
        'composer.json  "%s" is a theme companion. Luma and Hyvä theme support belong in the core module.',
        $name
    );
}

// 2. Every optional reference has its package declared.
$files = [];
foreach (new RecursiveIteratorIterator(
    new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        static function (SplFileInfo $f): bool {
            $n = $f->getFilename();
            if ($f->isDir()) {
                // Stubs stand in for a package that is not installed; they are not the module's code.
                return !in_array($n, ['vendor', '.git', 'generated', 'Test', 'node_modules', '.phpunit.cache'], true)
                    && !str_contains($n, 'stubs');
            }
            return (bool)preg_match('/\.(php|xml|graphqls)$/', $n);
        }
    )
) as $file) {
    $files[] = $file->getPathname();
}
sort($files);

foreach ($files as $path) {
    $rel = ltrim(substr($path, strlen($root)), '/');
    if (str_ends_with($rel, '.graphqls')) {
        if (!$satisfied($optional['GraphQL']['packages'])) {
            $violations[] = sprintf('%s  GraphQL schema without a magento/module-*-graph-ql package declared', $rel);
        }
        continue;
    }
    // A hyva_ layout handle is only applied in a Hyvä theme, so its view models may come from Hyvä.
    $hyvaLayout = (bool)preg_match('#(^|/)layout/hyva_[^/]*\.xml$#', $rel);
    foreach (file($path) as $i => $line) {
        foreach ($optional as $label => $spec) {
            if ($hyvaLayout && $label === 'Hyvä theme module (PHP)') {
                continue;
            }
            if (preg_match($spec['refs'], $line, $m) && !$satisfied($spec['packages'])) {
                $violations[] = sprintf('%s:%d  uses %s ("%s") without declaring its package', $rel, $i + 1, $label, $m[0]);
            }
        }
    }
}

// 3. A companion declares the optional package that justifies it.
$parents = array_filter(
    array_keys($composer['require'] ?? []),
    static fn(string $p): bool => str_starts_with($p, 'pixelperfectat/') && str_starts_with($name, $p . '-')
);
if ($parents !== []) {
    $justified = false;
    foreach ($optional as $label => $spec) {
        if ($label !== 'Hyvä theme module (PHP)' && $satisfied($spec['packages'])) {
            $justified = true;
        }
    }
    foreach ($declared as $package) {
        // Any other third-party vendor is optional by definition.
        if (!preg_match('#^(?:php|ext-[a-z0-9_-]+|lib-[a-z0-9_-]+|magento/|pixelperfectat/|hyva-themes/magento2-(?:theme-module|default-theme))#', $package)) {
            $justified = true;
        }
    }
    if (!$justified) {
        $violations[] = sprintf(
            'composer.json  "%s" is a companion of "%s" but declares no optional package. Fold it into the core.',
            $name,
            implode('", "', $parents)
        );
    }
}

if ($violations === []) {
    echo "module-packaging: OK — core and companion split follows the packaging rule\n";
    exit(0);
}

fwrite(STDERR, "module-packaging: FAILED\n\n");
fwrite(STDERR, "A feature gets its own module only when its code needs a package or Magento module\n");
fwrite(STDERR, "that a shop may not have installed or enabled. Luma and Hyvä theme support go in the core.\n\n");
foreach (array_unique($violations) as $v) {
    fwrite(STDERR, "  $v\n");
}
fwrite(STDERR, "\nDeclare the optional package in composer.json (require or suggest), move the code into the\n");
fwrite(STDERR, "companion named for that package, or fold the module into its core.\n");
exit(1);
