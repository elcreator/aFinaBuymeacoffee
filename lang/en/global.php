<?php

/**
 * English source messages. The only locale edited by hand; other locales are
 * produced from it by a translator.
 */
return [
    'module_name' => 'aFinaBuymeacoffee',
    'connector_buymeacoffee' => 'Buy Me a Coffee',

    'field_label' => 'Display name',
    'field_signing_secret' => 'Signing secret',
    'field_account_help' => 'A short name for this connection, such as main: letters, digits, dots, dashes or underscores. It cannot be changed later.',
    'field_signing_secret_help' => 'From your Buy Me a Coffee webhook page. You get it once you have entered the webhook address of this connection there.',

    'webhook_url_help' => 'Paste this address into your Buy Me a Coffee dashboard under Integrations, Webhooks.',

    'health_ok' => 'The connection is ready to receive notifications.',
    'health_secret' => 'Signing secret',
    'health_secret_missing' => 'The signing secret is not set. Copy it from the webhook page of your Buy Me a Coffee dashboard.',
    'health_status' => 'Connection status',
    'health_silent' => 'Webhook activity',
    'health_silent_message' => 'Subscriptions are active but no Buy Me a Coffee event has arrived for a long time. The webhook may have been disabled by Buy Me a Coffee after repeated failed deliveries; check it in your dashboard.',
    'health_kernel' => 'aFina version',
    'health_kernel_too_old' => 'aFina is too old for this package: Buy Me a Coffee notifications are refused until aFina is updated to a version with the payment event contract and the fact queries. Buy Me a Coffee retries refused notifications for a few hours.',
    'health_test_mode' => 'Test connection: notifications sent with the test button are accepted, live ones are not.',

    'button_text' => 'Buy me a coffee',

    'error_settings_invalid' => 'The connection settings are invalid.',
    'error_secret_invalid' => 'The signing secret is empty, too long or contains spaces.',
];
