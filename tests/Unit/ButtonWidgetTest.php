<?php

use Elcreator\aFinaBuymeacoffee\aFinaBuymeacoffeeServiceProvider;
use Elcreator\aFinaBuymeacoffee\Widget\ButtonRenderer;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

function bmcButton(array $options = ['slug' => 'demo-creator']): string
{
    return ButtonRenderer::render($options);
}

/** The inline loader script body of rendered HTML. */
function bmcLoaderScript(string $html): string
{
    preg_match('#<script[^>]*>(.*)</script>#s', $html, $m);

    return $m[1] ?? '';
}

it('renders only a plain link to the page before any click', function () {
    $html = bmcButton(['slug' => 'demo-creator', 'text' => 'Support me', 'color' => '#ff0000']);
    $markup = preg_replace('#<script\b.*?</script>#s', '', $html);

    expect($markup)->toContain('<a class="bmc-button" href="https://www.buymeacoffee.com/demo-creator"')
        ->and($markup)->toContain('>Support me</a>')
        ->and($markup)->toContain('background:#FF0000')
        ->and(preg_match('#<(img|iframe|link|script|video|audio|source|embed|object)\b#i', $markup))->toBe(0)
        ->and(substr_count($markup, '<a '))->toBe(1);

    // The only buymeacoffee URL outside the script is the link itself.
    preg_match_all('#https?://[^"\'\s<]*buymeacoffee\.com[^"\'\s<]*#i', $markup, $urls);
    expect($urls[0])->toBe(['https://www.buymeacoffee.com/demo-creator']);
});

it('has no external script, frame, image or stylesheet element at all', function () {
    $html = bmcButton();

    expect(preg_match('#<script[^>]*\bsrc\s*=#i', $html))->toBe(0)
        ->and(preg_match('#<(iframe|img|link)\b#i', $html))->toBe(0)
        ->and(strtolower($html))->not->toContain('set-cookie')
        ->and($html)->not->toContain('document.cookie');
});

it('references the widget URL only inside the click and consent loader', function () {
    $html = bmcButton();
    $script = bmcLoaderScript($html);

    expect(substr_count($html, ButtonRenderer::WIDGET_URL))->toBe(1)
        ->and($script)->toContain(ButtonRenderer::WIDGET_URL);

    $url = strpos($script, ButtonRenderer::WIDGET_URL);
    $loadStart = strpos($script, 'function load(');
    $firstListener = strpos($script, 'addEventListener');

    expect($loadStart)->not->toBeFalse()
        ->and($url)->toBeGreaterThan($loadStart)
        ->and($url)->toBeLessThan($firstListener)
        ->and($script)->toContain("addEventListener('click'")
        ->and($script)->toContain("addEventListener('bmc:consent'")
        // Nothing runs the loader at parse time: load() is called only from the two handlers.
        ->and(substr_count($script, 'load('))->toBe(3);
});

it('stops intercepting clicks once the widget is loaded, so the link opens the page again', function () {
    $script = bmcLoaderScript(bmcButton());

    expect($script)->toContain("closest('a.bmc-button');if(a&&!window.bmcLoaded){e.preventDefault();load(a);}")
        ->and($script)->not->toContain('if(a){e.preventDefault()')
        ->and(substr_count($script, 'preventDefault'))->toBe(1);
});

it('accepts only valid slugs and escapes the rest away', function (mixed $slug) {
    expect(ButtonRenderer::slug($slug))->toBeNull()
        ->and(bmcButton(['slug' => $slug]))->toBe('');
})->with([
    'empty' => '',
    'quote injection' => 'x"><script>alert(1)</script>',
    'attribute' => 'x" onclick="alert(1)',
    'path' => '../admin',
    'slash' => 'a/b',
    'space' => 'a b',
    'scheme' => 'javascript:alert(1)',
    'too long' => str_repeat('a', 65),
    'newline' => "a\nb",
    'array' => [['a']],
]);

it('accepts normal slugs', function () {
    expect(ButtonRenderer::slug(' my_Page-1 '))->toBe('my_Page-1');
});

it('escapes the label and rejects bad colours and nonces', function () {
    $html = bmcButton(['slug' => 'demo', 'text' => '<b>"x"</b> & <img src=x onerror=1>', 'color' => 'red;}</style><script>1</script>', 'nonce' => 'a"b']);

    expect($html)->not->toContain('<img')
        ->and($html)->not->toContain('onerror=1>')
        ->and($html)->toContain('background:' . ButtonRenderer::DEFAULT_COLOR)
        ->and($html)->not->toContain('nonce=')
        ->and($html)->toContain('&quot;x&quot; &amp;')
        ->and(bmcButton(['slug' => 'demo', 'nonce' => 'abcdEFGH12345==']))->toContain('<script nonce="abcdEFGH12345==">');
});

it('registers the snippet and renders without any aFina connection configured', function () {
    $app = bmcBoot();
    $app->instance('translator', new Translator(new FileLoader(new Filesystem(), bmcPath('lang')), 'en'));
    $app->make('config')->set('cms.settings.aFinaBuymeacoffee.button', ['slug' => 'from-config', 'text' => '', 'color' => '#abc']);
    BmcTestCore::$snippets = [];

    $provider = new aFinaBuymeacoffeeServiceProvider($app);
    $provider->register();
    $provider->boot();

    expect(BmcTestCore::$snippets)->toHaveKey('bmcButton')
        ->and($app->make('db')->table('afina_connections')->count())->toBe(0);

    $html = (BmcTestCore::$snippets['bmcButton'])([]);

    expect($html)->toContain('href="https://www.buymeacoffee.com/from-config"')
        ->and($html)->toContain('background:#ABC')
        ->and($html)->toContain('>Buy me a coffee</a>');

    $override = (BmcTestCore::$snippets['bmcButton'])(['slug' => 'other', 'text' => 'Tip']);

    expect($override)->toContain('buymeacoffee.com/other')->and($override)->toContain('>Tip</a>');
});

it('keeps the button label in the English locale', function () {
    expect((require bmcPath('lang/en/global.php')))->toHaveKey('button_text');
});
