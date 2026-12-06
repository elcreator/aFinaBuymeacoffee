<?php

/**
 * aFinaBuymeacoffee configuration, merged under `cms.settings.aFinaBuymeacoffee`.
 *
 * Override any key from `core/custom/config/cms/settings/aFinaBuymeacoffee.php`.
 * The signing secret never belongs here: it is stored encrypted with the connection.
 */
return [
    'enable' => (bool) env('AFINABUYMEACOFFEE_ENABLE', true),
];
