<?php

/** A fake checkout under the test root: `$files` are created empty, `$dirs` as directories. */
function bmcFakeTree(string $name, array $files = [], array $dirs = []): string
{
    $root = BMC_TEST_ROOT . '/autoload/' . $name;

    foreach ([...$dirs, ...array_map('dirname', $files)] as $dir) {
        is_dir($root . '/' . $dir) || mkdir($root . '/' . $dir, 0775, true);
    }

    foreach ($files as $file) {
        touch($root . '/' . $file);
    }

    return $root;
}

it('uses the package vendor autoloader and the vendored kernel after composer install', function () {
    $root = bmcFakeTree('standalone', ['pkg/vendor/autoload.php'], ['pkg/vendor/elcreator/afina/src']);

    expect(bmcTestPaths($root . '/pkg', '/elsewhere/core', '/elsewhere/aFina'))->toBe([
        'autoload' => $root . '/pkg/vendor/autoload.php',
        'afina' => $root . '/pkg/vendor/elcreator/afina',
        'standalone' => true,
    ]);
});

it('falls back to the borrowed core and the kernel from the environment', function () {
    $root = bmcFakeTree('borrowed', [], ['pkg/src']);

    expect(bmcTestPaths($root . '/pkg', 'C:\\cores\\evo\\core\\', '/src/aFina/'))->toBe([
        'autoload' => 'C:/cores/evo/core/vendor/autoload.php',
        'afina' => '/src/aFina',
        'standalone' => false,
    ]);
});

it('falls back to the sibling evolution core and aFina checkout without environment', function () {
    $root = bmcFakeTree('siblings', [], ['pkg/src']);

    expect(bmcTestPaths($root . '/pkg', false, false))->toBe([
        'autoload' => $root . '/evolution/core/vendor/autoload.php',
        'afina' => $root . '/pkg/../aFina',
        'standalone' => false,
    ]);
});

it('mixes a package vendor without the kernel with the kernel fallbacks', function () {
    $root = bmcFakeTree('partial', ['pkg/vendor/autoload.php']);

    expect(bmcTestPaths($root . '/pkg', false, '/src/aFina'))->toBe([
        'autoload' => $root . '/pkg/vendor/autoload.php',
        'afina' => '/src/aFina',
        'standalone' => true,
    ]);
});
