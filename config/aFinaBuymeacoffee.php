<?php

/**
 * aFinaBuymeacoffee configuration, merged under `cms.settings.aFinaBuymeacoffee`.
 *
 * Override any key from `core/custom/config/cms/settings/aFinaBuymeacoffee.php`.
 * The signing secret never belongs here: it is stored encrypted with the connection.
 */
return [
    // false: registers nothing in the kernel or the CMS (no connector, webhook or button snippet).
    'enabled' => (bool) env('AFINABUYMEACOFFEE_ENABLED', true),
    // Days without any event, while subscriptions are active, before health warns that the webhook may be disabled.
    'silent_days' => (int) env('AFINABUYMEACOFFEE_SILENT_DAYS', 35),
    // Page button: the Buy Me a Coffee page name, label (empty = default) and colour. Snippet parameters override these.
    'button' => [
        'slug' => (string) env('AFINABUYMEACOFFEE_BUTTON_SLUG', ''),
        'text' => (string) env('AFINABUYMEACOFFEE_BUTTON_TEXT', ''),
        'color' => (string) env('AFINABUYMEACOFFEE_BUTTON_COLOR', '#FFDD00'),
    ],
];
