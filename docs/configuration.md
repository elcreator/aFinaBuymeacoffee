# Configuration reference

This page lists every option of aFinaBuymeacoffee. For the options of the aFina kernel (queues, webhook limits, retention and so on) see
[aFina configuration](https://github.com/elcreator/aFina/blob/main/docs/configuration.md).

The package has two places to set things:

- **Files and environment**: the config file and environment variables. Not editable in the manager.
- **Manager**: the connection form in Modules > aFina > Connections.

## Config file options

The defaults live in `config/aFinaBuymeacoffee.php` and are merged under `cms.settings.aFinaBuymeacoffee`. Each option
can be set by an environment variable, or by a file in your site that overrides the key. The file is merged by
top-level key only: returning a `button` section replaces the whole default section, including the defaults read from
environment variables, so copy the whole section and change the keys you need.

| Key | Environment variable | Type | Default | Meaning |
| --- | --- | --- | --- | --- |
| `enabled` | `AFINABUYMEACOFFEE_ENABLED` | bool | `true` | `false` turns the package off: it registers no connector, webhook or button snippet. Migrations, config and translations stay. |
| `silent_days` | `AFINABUYMEACOFFEE_SILENT_DAYS` | int | `35` | Days without any event, while subscriptions are active, before the connection health warns that the webhook may be disabled. `0` turns the warning off. |
| `button.slug` | `AFINABUYMEACOFFEE_BUTTON_SLUG` | string | empty | Default Buy Me a Coffee page name for the button snippet. |
| `button.text` | `AFINABUYMEACOFFEE_BUTTON_TEXT` | string | empty | Default button label. Empty uses the translated default label. |
| `button.color` | `AFINABUYMEACOFFEE_BUTTON_COLOR` | string | `#FFDD00` | Default button colour. |

Precedence, from lowest to highest:

1. The default in `config/aFinaBuymeacoffee.php` (or the environment variable it reads).
2. An override file at `core/custom/config/cms/settings/aFinaBuymeacoffee.php`, which returns an array with the keys to change.

Snippet parameters beat the `button.*` options for that one call (see below).

`silent_days` is read when the connector is created. After changing the environment or the override file, clear the
config cache (`php artisan config:clear`, or `config:cache` again) and restart queue workers and PHP-FPM so they pick up the value.

## Button snippet parameters

Set in the page or template where the snippet is called, for example
`[[bmcButton? &slug=`name` &text=`Support me` &color=`#FFDD00`]]`. An empty or missing parameter falls back to the
`button.*` option above. Details: [Button and CSP](button.md).

| Parameter | Falls back to | Meaning |
| --- | --- | --- |
| `slug` | `button.slug` | Buy Me a Coffee page name. |
| `text` | `button.text` | Button label. |
| `color` | `button.color` | Button colour. |

## Connection fields (manager)

Set in Modules > aFina > Connections, when you add or edit a Buy Me a Coffee connection. Nothing here is read from files or the environment.

| Field | Kind | Meaning |
| --- | --- | --- |
| `label` | public setting, string, up to 100 characters | Display name of the connection. |
| `signing_secret` | secret setting, string, required, up to 256 characters, no whitespace | Signing secret from the Buy Me a Coffee webhook page. It is stored encrypted with the connection and is write-only. Never put it in the config file. |
| Environment | `live` or `test` | A `live` connection takes real events and refuses the dashboard's test button. A `test` connection accepts only that button. |

Changes in the manager apply at once; no restart is needed. See the [README](../README.md) quick start.

## Not configurable

The package registers no EVO system settings, manager module tabs, permissions or plugin parameters of its own.
