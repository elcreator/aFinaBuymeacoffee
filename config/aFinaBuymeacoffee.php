<?php

/**
 * aFinaBuymeacoffee configuration, merged under `cms.settings.aFinaBuymeacoffee`.
 *
 * Override any key from `core/custom/config/cms/settings/aFinaBuymeacoffee.php`.
 * The signing secret never belongs here: it is stored encrypted with the connection.
 */
return [
    'enable' => (bool) env('AFINABUYMEACOFFEE_ENABLE', true),
    // Days without any event, while subscriptions are active, before health warns that the webhook may be disabled.
    'silent_days' => (int) env('AFINABUYMEACOFFEE_SILENT_DAYS', 35),
];
