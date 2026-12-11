<?php

/** Flattens a config array into dot keys. */
function bmcFlatKeys(array $config, string $prefix = ''): array
{
    $keys = [];
    foreach ($config as $key => $value) {
        $path = $prefix . $key;
        if (is_array($value) && $value !== []) {
            array_push($keys, ...bmcFlatKeys($value, $path . '.'));
        } else {
            $keys[] = $path;
        }
    }

    return $keys;
}

function bmcConfigDoc(): string
{
    $file = bmcPath('docs/configuration.md');

    return is_file($file) ? (string) file_get_contents($file) : '';
}

it('lists every config key in docs/configuration.md', function () {
    $doc = bmcConfigDoc();
    $keys = bmcFlatKeys(require bmcPath('config/aFinaBuymeacoffee.php'));

    expect($doc)->not->toBe('')->and($keys)->not->toBeEmpty();
    foreach ($keys as $key) {
        expect($doc)->toContain('`' . $key . '`');
    }
});

it('lists every environment variable of the package in docs/configuration.md', function () {
    $doc = bmcConfigDoc();
    $names = [];
    foreach ([bmcPath('config/aFinaBuymeacoffee.php'), ...glob(bmcPath('src') . '/{,*/}*.php', GLOB_BRACE)] as $file) {
        preg_match_all('/(?:env|getenv)\(\s*[\'"]([A-Z0-9_]+)[\'"]/', (string) file_get_contents($file), $m);
        array_push($names, ...$m[1]);
    }
    $names = array_unique($names);

    expect($doc)->not->toBe('')->and($names)->not->toBeEmpty();
    foreach ($names as $name) {
        expect($doc)->toContain('`' . $name . '`');
    }
});

it('is linked from the README', function () {
    expect(file_get_contents(bmcPath('README.md')))->toContain('docs/configuration.md');
});
