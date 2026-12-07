<?php

namespace Elcreator\aFinaBuymeacoffee\Widget;

/**
 * Renders the Buy Me a Coffee button as a plain link that works without
 * JavaScript. The BMC widget script is requested only after a visitor click
 * or an explicit consent event, so the page itself contacts no BMC host and
 * sets no cookie.
 */
final class ButtonRenderer
{
    public const PAGE_URL = 'https://www.buymeacoffee.com/';
    public const WIDGET_URL = 'https://cdnjs.buymeacoffee.com/1.0.0/widget.prod.min.js';
    public const DEFAULT_COLOR = '#FFDD00';

    private const SLUG_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';
    private const COLOR_PATTERN = '/^#(?:[0-9A-Fa-f]{3}|[0-9A-Fa-f]{6})$/';
    private const NONCE_PATTERN = '/^[A-Za-z0-9+\/=_-]{8,128}$/';
    private const MAX_TEXT = 60;

    /** The slug, or null when it is empty or not a valid page name. */
    public static function slug(mixed $slug): ?string
    {
        $slug = trim((string) (is_scalar($slug) ? $slug : ''));

        return preg_match(self::SLUG_PATTERN, $slug) === 1 ? $slug : null;
    }

    public static function color(mixed $color): string
    {
        $color = trim((string) (is_scalar($color) ? $color : ''));

        return preg_match(self::COLOR_PATTERN, $color) === 1 ? strtoupper($color) : self::DEFAULT_COLOR;
    }

    /**
     * @param array{slug?: mixed, text?: mixed, color?: mixed, nonce?: mixed} $options
     * @return string HTML, or an empty string when the slug is missing or invalid
     */
    public static function render(array $options, string $defaultText = 'Buy me a coffee'): string
    {
        $slug = self::slug($options['slug'] ?? '');

        if ($slug === null) {
            return '';
        }

        $text = trim(strip_tags((string) (is_scalar($options['text'] ?? null) ? $options['text'] : '')));
        $text = mb_substr($text === '' ? $defaultText : $text, 0, self::MAX_TEXT);
        $color = self::color($options['color'] ?? '');
        $nonce = is_scalar($options['nonce'] ?? null) && preg_match(self::NONCE_PATTERN, (string) $options['nonce']) === 1
            ? ' nonce="' . $options['nonce'] . '"'
            : '';

        $link = sprintf(
            '<a class="bmc-button" href="%s%s" target="_blank" rel="noopener noreferrer" data-bmc-slug="%s" data-bmc-color="%s" data-bmc-text="%s" style="display:inline-block;padding:10px 18px;border-radius:6px;background:%s;color:#000;text-decoration:none;font-weight:600">%s</a>',
            self::PAGE_URL,
            $slug,
            $slug,
            $color,
            self::e($text),
            $color,
            self::e($text)
        );

        return $link . '<script' . $nonce . '>' . self::loader() . '</script>';
    }

    /** Small inline loader; no third-party code is bundled. */
    public static function loader(): string
    {
        return "(function(){if(window.bmcLoader){return;}window.bmcLoader=1;"
            . "function load(a){if(window.bmcLoaded){return;}window.bmcLoaded=1;"
            . "var s=document.createElement('script');s.src='" . self::WIDGET_URL . "';s.async=true;"
            . "s.setAttribute('data-name','BMC-Widget');s.setAttribute('data-cfasync','false');"
            . "s.setAttribute('data-id',a.getAttribute('data-bmc-slug'));"
            . "s.setAttribute('data-message',a.getAttribute('data-bmc-text'));"
            . "s.setAttribute('data-color',a.getAttribute('data-bmc-color'));"
            . "s.setAttribute('data-position','Right');s.setAttribute('data-x_margin','18');s.setAttribute('data-y_margin','18');"
            . "s.onload=function(){window.dispatchEvent(new Event('DOMContentLoaded'));};"
            . "s.onerror=function(){window.bmcLoaded=0;window.open(a.href,'_blank','noopener');};"
            . "document.head.appendChild(s);}"
            . "document.addEventListener('click',function(e){var a=e.target.closest&&e.target.closest('a.bmc-button');"
            // Once the widget is loaded the link is left alone, so it still opens the page.
            . "if(a&&!window.bmcLoaded){e.preventDefault();load(a);}});"
            . "document.addEventListener('bmc:consent',function(){var a=document.querySelector('a.bmc-button');if(a){load(a);}});"
            . "})();";
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
