<?php

/**
 * Autoloading for the Pest bootstrap.
 *
 * After `composer install` the package's own `vendor/autoload.php` is used, with the aFina kernel
 * from `vendor/elcreator/afina`. Without a vendor directory the suite borrows an Evolution CMS
 * core's autoloader (Illuminate, Pest) from `EVO_CORE_PATH_TEST` and loads the aFina kernel from
 * source, from `AFINA_PATH_TEST` or the sibling `aFina/` checkout.
 */

/**
 * @return array{autoload: string, afina: string, standalone: bool}
 */
function bmcTestPaths(string $package, string|false $coreEnv, string|false $afinaEnv): array
{
    $normalize = static fn (string $path): string => rtrim(str_replace('\\', '/', $path), '/');
    $package = $normalize($package);
    $standalone = is_file($package . '/vendor/autoload.php');
    $core = $normalize($coreEnv ?: dirname($package) . '/evolution/core');

    if (is_dir($package . '/vendor/elcreator/afina/src')) {
        $afina = $package . '/vendor/elcreator/afina';
    } else {
        $afina = $normalize($afinaEnv ?: $package . '/../aFina');
    }

    return [
        'autoload' => $standalone ? $package . '/vendor/autoload.php' : $core . '/vendor/autoload.php',
        'afina' => $afina,
        'standalone' => $standalone,
    ];
}

$paths = bmcTestPaths(dirname(__DIR__), getenv('EVO_CORE_PATH_TEST'), getenv('AFINA_PATH_TEST'));

if (!is_file($paths['autoload'])) {
    fwrite(STDERR, "aFinaBuymeacoffee tests need `composer install` or an Evolution CMS core to borrow an autoloader from.\n"
        . "Looked in: {$paths['autoload']}\n"
        . "Set EVO_CORE_PATH_TEST to point at one.\n");
    exit(1);
}

if (!is_dir($paths['afina'] . '/src')) {
    fwrite(STDERR, "aFinaBuymeacoffee tests need the aFina kernel source.\nLooked in: {$paths['afina']}\nSet AFINA_PATH_TEST to point at it.\n");
    exit(1);
}

define('AFINABMC_AFINA_PATH', $paths['afina']);

require $paths['autoload'];

// Prepended, so the kernel whose migrations the suite runs and this checkout's own sources win over
// any copy the borrowed autoloader might also know.
foreach (['Elcreator\\aFina\\' => $paths['afina'] . '/src/', 'Elcreator\\aFinaBuymeacoffee\\' => dirname(__DIR__) . '/src/'] as $prefix => $base) {
    spl_autoload_register(static function (string $class) use ($prefix, $base): void {
        if (!str_starts_with($class, $prefix)) {
            return;
        }

        $path = $base . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

        if (is_file($path)) {
            require $path;
        }
    }, true, true);
}

unset($paths);
